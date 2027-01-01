<?php

declare(strict_types=1);

namespace App\Bookshelf;

use App\Entity\Event;
use App\Enum\KindsEnum;
use App\Repository\EventRepository;
use App\Service\GenericEventProjector;
use App\Service\Nostr\NostrEventVerifier;
use App\Service\Nostr\NostrRequestExecutor;
use App\Service\Nostr\RelayPoolInterface;
use App\Service\Nostr\RelaySetFactory;
use App\Service\Nostr\UserRelayListService;
use Psr\Log\LoggerInterface;

/**
 * Finds a shelf revision that exists on the author's relays but not locally,
 * so a write based on incomplete local data cannot replace it.
 */
class BookshelfRemoteRevision
{
    private const BUDGET_SECONDS = 5;
    private const DIRECT_RELAY_SECONDS = 2;

    public function __construct(
        private readonly UserRelayListService $relayLists,
        private readonly RelaySetFactory $relaySets,
        private readonly NostrRequestExecutor $executor,
        private readonly RelayPoolInterface $pool,
        private readonly NostrEventVerifier $verifier,
        private readonly EventRepository $events,
        private readonly GenericEventProjector $projector,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Store a newer remote revision the client has not seen.
     *
     * @return bool Whether the locally current shelf changed
     */
    public function syncNewer(string $pubkey, string $identifier, ?string $previousId): bool
    {
        try {
            $remote = $this->newest($pubkey, $identifier);
        } catch (\Throwable $exception) {
            $this->logger->warning('Bookshelf relay lookup failed.', ['exception' => $exception]);

            return false;
        }
        if ($remote === null || $remote['id'] === $previousId) {
            return false;
        }
        $local = $this->local($pubkey, $identifier);
        if ($local !== null && !self::isNewer($remote, ['id' => $local->getId(), 'created_at' => $local->getCreatedAt()])) {
            return false;
        }

        try {
            $this->projector->projectEventFromNostrEvent((object) $remote, 'bookshelf-lookup');
        } catch (\Throwable $exception) {
            // Ingestion gates may refuse the event.
            $this->logger->warning('Remote bookshelf revision was not stored.', ['exception' => $exception]);
        }

        // Tombstones refuse silently. Only an actual change is a conflict, or
        // the client would reload the same state and fail again indefinitely.
        return $this->local($pubkey, $identifier)?->getId() !== $local?->getId();
    }

    private function local(string $pubkey, string $identifier): ?Event
    {
        return $this->events->findLatestBySignedCoordinate(KindsEnum::DIRECTORY->value, $pubkey, $identifier);
    }

    /** @return array<string, mixed>|null */
    private function newest(string $pubkey, string $identifier): ?array
    {
        $urls = $this->relayLists->getRelaysForPublishing($pubkey);
        if ($urls === []) {
            return null;
        }
        $deadline = microtime(true) + self::BUDGET_SECONDS;
        // The gateway queries relays in parallel; direct queries are sequential
        // and have a timeout per relay, so the shared deadline is checked here.
        $gateway = $this->pool->isGatewayEnabled();
        $newest = null;
        foreach ($gateway ? [$urls] : array_chunk($urls, 1) as $batch) {
            $remaining = (int) ceil($deadline - microtime(true));
            if ($remaining < 1) {
                $this->logger->warning('Bookshelf relay lookup ran out of time.');
                break;
            }
            $direct = $gateway ? 1 : min(self::DIRECT_RELAY_SECONDS, $remaining);
            $request = $this->executor->buildRequest(
                [KindsEnum::DIRECTORY->value],
                ['authors' => [$pubkey], '#d' => [$identifier]],
                $this->relaySets->fromUrls($batch),
            )->setTimeout($direct)->setDirectBudget($direct);
            $response = $this->executor->execute($request, $pubkey, self::BUDGET_SECONDS - 1);
            foreach ($this->executor->process($response, static fn (object $event): object => $event) as $event) {
                $candidate = $this->verified($event, $pubkey, $identifier);
                if ($candidate !== null && ($newest === null || self::isNewer($candidate, $newest))) {
                    $newest = $candidate;
                }
            }
        }

        return $newest;
    }

    /** @return array<string, mixed>|null */
    private function verified(object $raw, string $pubkey, string $identifier): ?array
    {
        try {
            $event = $this->verifier->fromArray(get_object_vars($raw));
            $data = $event->toArray();
            if ($data['kind'] !== KindsEnum::DIRECTORY->value || $data['pubkey'] !== $pubkey) {
                return null;
            }
            foreach ($data['tags'] as $tag) {
                if (($tag[0] ?? null) === 'd') {
                    return ($tag[1] ?? null) === $identifier && $this->verifier->verify($event) ? $data : null;
                }
            }
        } catch (\Throwable $exception) {
            $this->logger->warning('Ignored a malformed remote bookshelf.', ['exception' => $exception]);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $candidate
     * @param array<string, mixed> $current
     */
    private static function isNewer(array $candidate, array $current): bool
    {
        return $candidate['created_at'] > $current['created_at']
            || ($candidate['created_at'] === $current['created_at'] && strcmp($candidate['id'], $current['id']) < 0);
    }
}
