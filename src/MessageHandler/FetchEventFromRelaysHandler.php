<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Enum\KindsEnum;
use App\Message\FetchEventFromRelaysMessage;
use App\Repository\EventRepository;
use App\Service\ArticleEventProjector;
use App\Service\BooksChapterLookup;
use App\Service\EventWorkspace\EventWorkspaceScopePolicy;
use App\Service\GenericEventProjector;
use App\Service\Nostr\EventLookupKey;
use App\Service\Nostr\NostrClient;
use App\Service\Nostr\UserRelayListService;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class FetchEventFromRelaysHandler
{
    public function __construct(
        private readonly NostrClient $nostrClient,
        private readonly EventRepository $eventRepository,
        private readonly GenericEventProjector $genericEventProjector,
        private readonly ArticleEventProjector $articleEventProjector,
        private readonly UserRelayListService $userRelayListService,
        private readonly HubInterface $hub,
        private readonly CacheItemPoolInterface $cache,
        private readonly LoggerInterface $logger,
        private readonly BooksChapterLookup $booksChapterLookup,
    ) {}

    public function __invoke(FetchEventFromRelaysMessage $message): void
    {
        // Old PHP-serialized queue entries predate the optional promoted field.
        if (isset($message->workspaceDiscovery) && $message->workspaceDiscovery) {
            $this->fetchWorkspaceAddress($message);
            return;
        }
        $this->logger->info('Async event fetch started', [
            'lookup_key' => $message->lookupKey,
            'type' => $message->type,
        ]);

        // Check if the event has already been fetched (race / another worker)
        $event = match ($message->type) {
            'naddr' => $this->eventRepository->findByNaddr(
                $message->kind,
                $message->pubkey,
                $message->identifier,
            ),
            default => $message->eventId
                ? $this->eventRepository->findById($message->eventId)
                : null,
        };

        if ($event) {
            $this->logger->info('Event already in DB, skipping relay fetch', [
                'lookup_key' => $message->lookupKey,
            ]);
            if (in_array($event->getKind(), [KindsEnum::LONGFORM->value, KindsEnum::LONGFORM_DRAFT->value], true)) {
                try {
                    $this->articleEventProjector->projectArticleFromEvent((object) [
                        'id' => $event->getId(),
                        'kind' => $event->getKind(),
                        'pubkey' => $event->getPubkey(),
                        'content' => $event->getContent(),
                        'created_at' => $event->getCreatedAt(),
                        'tags' => $event->getTags(),
                        'sig' => $event->getSig(),
                    ], 'async-fetch-local');
                } catch (\Throwable $e) {
                    $this->logger->error('Failed to project locally stored article', [
                        'lookup_key' => $message->lookupKey,
                        'event_id' => $event->getId(),
                        'error' => $e->getMessage(),
                    ]);
                    $this->publishResult($message->lookupKey, 'error');
                    return;
                }
            }
            $this->invalidateChapterCaches($message, $event->getId());
            $this->publishResult($message->lookupKey, 'found', $event->getId());
            return;
        }

        if ($message->type === 'naddr'
            && $message->kind === KindsEnum::PUBLICATION_CONTENT->value
            && is_string($message->pubkey)
            && is_string($message->identifier)) {
            $booksEvent = $this->booksChapterLookup->findLocally($message->pubkey, $message->identifier, cacheResult: true);
            if ($booksEvent !== null) {
                $this->publishResult($message->lookupKey, 'found', $booksEvent->getId());
                return;
            }
        }

        // Fetch from relays (this is the slow part — OK in a worker).
        // Enrich with the author's NIP-65 relays whenever the author is known;
        // notes and naddr events are often only available on personal relays.
        $relays = $message->relays;
        if ($message->pubkey) {
            try {
                $authorRelays = $this->userRelayListService->getRelaysForFetching($message->pubkey);
                foreach ($authorRelays as $ar) {
                    if (!in_array($ar, $relays, true)) {
                        $relays[] = $ar;
                    }
                }
                $this->logger->info('Enriched relay list with author relays', [
                    'lookup_key' => $message->lookupKey,
                    'author_relays' => $authorRelays,
                    'total_relays' => count($relays),
                ]);
            } catch (\Throwable $e) {
                $this->logger->warning('Failed to resolve author relays for async fetch', [
                    'lookup_key' => $message->lookupKey,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $rawEvent = null;
        try {
            $rawEvent = match ($message->type) {
                'naddr' => $this->nostrClient->getEventByNaddr([
                    'kind' => $message->kind,
                    'pubkey' => $message->pubkey,
                    'identifier' => $message->identifier,
                    'relays' => $relays,
                ], allowRelayListNetworkFetch: true, gatewayTimeout: 15, directTimeout: 10),
                default => $this->nostrClient->getEventById(
                    $message->eventId,
                    $relays,
                    gatewayTimeout: 15,
                    directTimeout: 10,
                ),
            };
        } catch (\Throwable $e) {
            $this->logger->error('Relay fetch failed', [
                'lookup_key' => $message->lookupKey,
                'error' => $e->getMessage(),
            ]);
            $this->publishResult($message->lookupKey, 'error');
            return;
        }

        if ($rawEvent === null) {
            $this->logger->info('Event not found on relays', [
                'lookup_key' => $message->lookupKey,
            ]);
            $this->publishResult($message->lookupKey, 'not_found');
            return;
        }

        $this->persistAndPublish($message, $rawEvent, $relays[0] ?? 'async-fetch');
    }

    /**
     * Narrow relay-only path; local policy, not worker/SSE results, authorizes
     * the occurrence.
     */
    private function fetchWorkspaceAddress(FetchEventFromRelaysMessage $message): void
    {
        if ($message->type !== 'naddr'
            || !in_array($message->kind, [30023, 30040, 30041], true)
            || !is_string($message->pubkey)
            || preg_match('/^[0-9a-f]{64}$/', $message->pubkey) !== 1
            || !is_string($message->identifier)) {
            return;
        }
        // Article misses were checked against the Article store by the
        // request. A raw Event alone does not establish Article entitlement.
        if ($message->kind !== KindsEnum::LONGFORM->value
            && $this->eventRepository->findByNaddr($message->kind, $message->pubkey, $message->identifier) !== null) {
            return;
        }
        try {
            $relays = array_slice($message->relays, 0, 4);
            if ($relays === []) {
                return;
            }
            $raw = $this->nostrClient->getEventByNaddr([
                'kind' => $message->kind, 'pubkey' => $message->pubkey,
                'identifier' => $message->identifier, 'relays' => $relays,
            ], hintOnly: true, allowRelayListNetworkFetch: false, gatewayTimeout: 10, directTimeout: 5);
            if ($raw === null) {
                return;
            }
            $identifier = null;
            foreach ($raw->tags ?? [] as $tag) {
                if (is_array($tag) && ($tag[0] ?? null) === 'd') {
                    $identifier = is_string($tag[1] ?? null) ? $tag[1] : null;
                    break;
                }
            }
            if (($raw->kind ?? null) !== $message->kind
                || strtolower($raw->pubkey ?? '') !== $message->pubkey
                || $identifier !== $message->identifier
                || !is_array($raw->tags ?? null)
                || EventWorkspaceScopePolicy::isScoped($raw->tags)) {
                return;
            }
            $this->genericEventProjector->projectEventFromNostrEvent($raw, $relays[0]);
            if ($message->kind === KindsEnum::LONGFORM->value) {
                $this->articleEventProjector->projectArticleFromEvent($raw, $relays[0]);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Workspace address discovery failed', ['error' => $e->getMessage()]);
        }
    }

    private function persistAndPublish(FetchEventFromRelaysMessage $message, object $rawEvent, string $source): void
    {
        try {
            $persisted = $this->genericEventProjector->projectEventFromNostrEvent(
                $rawEvent,
                $source,
            );

            // For article events, also project the Article entity so that
            // article routes (/article/d/{slug}, /p/{npub}/d/{slug}) work
            // after the redirect.  GenericEventProjector only creates Event
            // entities; ArticleEventProjector creates the Article row.
            $rawKind = (int) ($rawEvent->kind ?? 0);
            if (in_array($rawKind, [KindsEnum::LONGFORM->value, KindsEnum::LONGFORM_DRAFT->value], true)) {
                try {
                    $this->articleEventProjector->projectArticleFromEvent($rawEvent, $source);
                } catch (\Throwable $e) {
                    $this->logger->warning('Article projection failed (Event entity still saved)', [
                        'lookup_key' => $message->lookupKey,
                        'error' => $e->getMessage(),
                    ]);
                    $this->publishResult($message->lookupKey, 'error');
                    return;
                }
            }

            $this->logger->info('Event fetched and persisted', [
                'lookup_key' => $message->lookupKey,
                'event_id' => $persisted->getId(),
            ]);
            $this->invalidateChapterCaches($message, $persisted->getId());
            $this->publishResult($message->lookupKey, 'found', $persisted->getId());
        } catch (\Throwable $e) {
            $this->logger->error('Failed to persist fetched event', [
                'lookup_key' => $message->lookupKey,
                'event_id' => $rawEvent->id ?? null,
                'kind' => $rawEvent->kind ?? null,
                'error' => $e->getMessage(),
            ]);
            $this->publishResult($message->lookupKey, 'error');
        }
    }

    private function invalidateChapterCaches(FetchEventFromRelaysMessage $message, ?string $eventId): void
    {
        if ($message->kind !== KindsEnum::PUBLICATION_CONTENT->value) {
            return;
        }

        try {
            if (is_string($message->mag) && $message->mag !== '') {
                $this->cache->deleteItem('magazine_chapters_frame_' . $message->mag);
            }
            if (is_string($eventId) && $eventId !== '') {
                $this->cache->deleteItem('chapter_' . $eventId);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Failed to invalidate chapter caches after async fetch', [
                'lookup_key' => $message->lookupKey,
                'mag' => $message->mag,
                'event_id' => $eventId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Publish a Mercure update so the browser reacts instantly.
     */
    private function publishResult(string $lookupKey, string $status, ?string $eventId = null): void
    {
        try {
            $topic = EventLookupKey::topic($lookupKey);
            $update = new Update($topic, json_encode([
                'status' => $status,
                'eventId' => $eventId,
            ]), false);
            $this->hub->publish($update);
        } catch (\Throwable $e) {
            $this->logger->warning('Mercure publish failed for event fetch', [
                'lookup_key' => $lookupKey,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
