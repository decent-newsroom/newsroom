<?php

declare(strict_types=1);

namespace App\Controller\Media;

use App\Entity\Event;
use App\Entity\User;
use App\Enum\KindsEnum;
use App\Repository\EventRepository;
use App\Service\Cache\RedisCacheService;
use App\Service\MutedPubkeysService;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;

use Psr\Log\LoggerInterface;
use App\Service\Nostr\NostrNip19Service;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Cache\CacheInterface;

class MediaDiscoveryController extends AbstractController
{
    private const CACHE_TTL = 10800; // 3 hours in seconds
    private const MAX_DISPLAY_EVENTS = 42;

    #[Route('/multimedia', name: 'media-discovery')]
    public function discover(RedisCacheService $metadata): Response
    {
        $isLoggedIn = $this->getUser() !== null;

        return $metadata->withLocalMetadataOnly(fn (): Response => $this->render('pages/media-discovery.html.twig', [
            'isLoggedIn' => $isLoggedIn,
        ]));
    }

    #[Route('/multimedia/tab/{tab}', name: 'media_discovery_tab', requirements: ['tab' => 'latest|follows|interests|collections'])]
    public function tab(
        string $tab,
        CacheInterface $cache,
        ParameterBagInterface $params,
        EventRepository $eventRepository,
        MutedPubkeysService $mutedPubkeysService,
        LoggerInterface $logger,
    ): Response {
        return match ($tab) {
            'latest' => $this->latestTab($cache, $params, $eventRepository, $mutedPubkeysService, $logger),
            'follows' => $this->followsTab($eventRepository, $mutedPubkeysService, $logger),
            'interests' => $this->interestsTab($eventRepository, $mutedPubkeysService, $logger),
            'collections' => $this->collectionsTab($eventRepository, $mutedPubkeysService, $logger),
        };
    }

    private function latestTab(
        CacheInterface $cache,
        ParameterBagInterface $params,
        EventRepository $eventRepository,
        MutedPubkeysService $mutedPubkeysService,
        LoggerInterface $logger,
    ): Response {
        try {
            $env = $params->get('kernel.environment');
            $cacheKey = 'media_discovery_events_all_' . $env;

            $allCachedEvents = $cache->get($cacheKey, function () use ($eventRepository, $mutedPubkeysService, $logger) {
                $logger->info('Media discovery cache miss - querying from database');

                $excludedPubkeys = $mutedPubkeysService->getMutedPubkeys();
                $events = $eventRepository->findNonNSFWMediaEvents(
                    [20, 21, 22, 34235, 34236],
                    $excludedPubkeys,
                    500
                );

                $mediaEvents = [];
                $nip19 = new NostrNip19Service();

                foreach ($events as $event) {
                    $obj = new \stdClass();
                    $obj->id = $event->getId();
                    $obj->pubkey = $event->getPubkey();
                    $obj->created_at = $event->getCreatedAt();
                    $obj->kind = $event->getKind();
                    $obj->tags = $event->getTags();
                    $obj->content = $event->getContent();
                    $obj->sig = $event->getSig();
                    $obj->noteId = $nip19->encodeNote($event->getId());

                    $mediaEvents[] = $obj;
                }

                $logger->info('Media discovery queried from database', [
                    'event_count' => count($mediaEvents)
                ]);

                return $mediaEvents;
            });

            $mediaEvents = $allCachedEvents;
            if (count($mediaEvents) > self::MAX_DISPLAY_EVENTS) {
                shuffle($mediaEvents);
                $mediaEvents = array_slice($mediaEvents, 0, self::MAX_DISPLAY_EVENTS);
            }

            return $this->render('media/tabs/_latest.html.twig', [
                'mediaEvents' => $mediaEvents,
            ]);

        } catch (\Exception $e) {
            $logger->error('Error loading media latest tab', [
                'error' => $e->getMessage(),
            ]);

            return $this->render('media/tabs/_latest.html.twig', [
                'mediaEvents' => [],
                'error' => 'Unable to load media at this time. Please try again later.',
            ]);
        }
    }

    private function followsTab(
        EventRepository $eventRepository,
        MutedPubkeysService $mutedPubkeysService,
        LoggerInterface $logger,
    ): Response {
        /** @var User|null $user */
        $user = $this->getUser();
        if (!$user) {
            return $this->render('media/tabs/_follows.html.twig', [
                'mediaEvents' => [],
                'isLoggedIn' => false,
            ]);
        }

        try {
            $pubkeyHex = (static function (string $npub): string { $npub = strtolower(trim($npub)); if (str_starts_with($npub, 'nostr:')) { $npub = substr($npub, 6); } return PublicKey::fromBech32($npub)?->toHex() ?? throw new \InvalidArgumentException('Not a valid npub'); })((string) ($user->getUserIdentifier()));
        } catch (\Throwable $e) {
            $logger->error('Failed to convert npub to hex for media follows tab', ['error' => $e->getMessage()]);
            return $this->render('media/tabs/_follows.html.twig', [
                'mediaEvents' => [],
                'isLoggedIn' => true,
                'errorKey' => 'media.local.credentials_unavailable',
            ]);
        }

        try {
            $mediaFollows = $eventRepository->findLatestByPubkeyAndKind($pubkeyHex, KindsEnum::MEDIA_FOLLOWS->value);
            $followedPubkeys = $this->extractTagValues($mediaFollows?->getTags() ?? [], 'p');
            $isMediaFollows = !empty($followedPubkeys);
            if (!$isMediaFollows) {
                $follows = $eventRepository->findLatestByPubkeyAndKind($pubkeyHex, KindsEnum::FOLLOWS->value);
                if ($follows === null) {
                    return $this->render('media/tabs/_follows.html.twig', [
                        'mediaEvents' => [],
                        'isLoggedIn' => true,
                        'errorKey' => 'media.follows.local_unavailable',
                    ]);
                }
                $followedPubkeys = $this->extractTagValues($follows->getTags(), 'p');
            }

            $mediaEvents = [];
            if (!empty($followedPubkeys)) {
                $excludedPubkeys = $mutedPubkeysService->getMutedPubkeys();
                $filteredPubkeys = array_values(array_diff($followedPubkeys, $excludedPubkeys));
                $events = $eventRepository->findNonNSFWMediaEventsByPubkeys($filteredPubkeys, [20, 21, 22, 34235, 34236], self::MAX_DISPLAY_EVENTS);
                $mediaEvents = $this->normalizeMediaEvents($events);
            }

            return $this->render('media/tabs/_follows.html.twig', [
                'mediaEvents' => $mediaEvents,
                'isLoggedIn' => true,
                'followCount' => count($followedPubkeys),
                'isMediaFollows' => $isMediaFollows,
            ]);
        } catch (\Throwable $e) {
            $logger->error('Failed to load local media follows', ['error' => $e->getMessage()]);
            return $this->render('media/tabs/_follows.html.twig', [
                'mediaEvents' => [],
                'isLoggedIn' => true,
                'errorKey' => 'media.follows.local_load_failed',
            ]);
        }
    }

    private function interestsTab(
        EventRepository $eventRepository,
        MutedPubkeysService $mutedPubkeysService,
        LoggerInterface $logger,
    ): Response {
        /** @var User|null $user */
        $user = $this->getUser();
        if (!$user) {
            return $this->render('media/tabs/_interests.html.twig', [
                'mediaEvents' => [],
                'isLoggedIn' => false,
            ]);
        }

        try {
            $pubkey = (static function (string $npub): string { $npub = strtolower(trim($npub)); if (str_starts_with($npub, 'nostr:')) { $npub = substr($npub, 6); } return PublicKey::fromBech32($npub)?->toHex() ?? throw new \InvalidArgumentException('Not a valid npub'); })((string) ($user->getUserIdentifier()));
            $interests = $eventRepository->findLatestByPubkeyAndKind($pubkey, KindsEnum::INTERESTS->value);
            if ($interests === null) {
                return $this->render('media/tabs/_interests.html.twig', [
                    'mediaEvents' => [],
                    'isLoggedIn' => true,
                    'errorKey' => 'media.interests.local_unavailable',
                ]);
            }
            $interestTags = [];
            foreach ($this->extractTagValues($interests->getTags(), 't') as $tag) {
                $tag = trim(ltrim(strtolower(trim($tag)), '#'));
                if ($tag !== '') {
                    $interestTags[] = $tag;
                }
            }

            $mediaEvents = [];
            if (!empty($interestTags)) {
                $excludedPubkeys = $mutedPubkeysService->getMutedPubkeys();
                $events = $eventRepository->findMediaEventsByHashtags($interestTags, [20, 21, 22, 34235, 34236], $excludedPubkeys, 500);
                $events = array_filter($events, fn (Event $event) => !$event->isNSFW());
                $mediaEvents = $this->normalizeMediaEvents(array_slice($events, 0, self::MAX_DISPLAY_EVENTS));
            }

            return $this->render('media/tabs/_interests.html.twig', [
                'mediaEvents' => $mediaEvents,
                'isLoggedIn' => true,
                'interestTags' => $interestTags,
            ]);
        } catch (\Throwable $e) {
            $logger->error('Failed to load local media interests', ['error' => $e->getMessage()]);
            return $this->render('media/tabs/_interests.html.twig', [
                'mediaEvents' => [],
                'isLoggedIn' => true,
                'errorKey' => 'media.interests.local_load_failed',
            ]);
        }
    }

    private function extractTagValues(array $tags, string $name): array
    {
        $values = [];
        foreach ($tags as $tag) {
            if ($tag instanceof \stdClass) {
                $tag = (array) $tag;
            }
            if (is_array($tag) && ($tag[0] ?? '') === $name && isset($tag[1]) && is_string($tag[1])
                && ($name !== 'p' || preg_match('/\A[0-9a-fA-F]{64}\z/', $tag[1]) === 1)) {
                $values[] = $tag[1];
            }
        }

        return $values;
    }

    private function normalizeMediaEvents(array $events): array
    {
        $nip19 = new NostrNip19Service();
        $mediaEvents = [];
        foreach ($events as $event) {
            $obj = new \stdClass();
            $obj->id = $event->getId();
            $obj->pubkey = $event->getPubkey();
            $obj->created_at = $event->getCreatedAt();
            $obj->kind = $event->getKind();
            $obj->tags = $event->getTags();
            $obj->content = $event->getContent();
            $obj->sig = $event->getSig();
            $obj->noteId = $nip19->encodeNote($event->getId());
            $mediaEvents[] = $obj;
        }

        return $mediaEvents;
    }

    private function collectionsTab(
        EventRepository $eventRepository,
        MutedPubkeysService $mutedPubkeysService,
        LoggerInterface $logger,
    ): Response {
        try {
            $excludedPubkeys = $mutedPubkeysService->getMutedPubkeys();
            $events = $eventRepository->findLatestCurationCollections(
                [KindsEnum::CURATION_PICTURES->value],
                // Note: CURATION_VIDEOS (30005) temporarily excluded — loading issues
                $excludedPubkeys,
                self::MAX_DISPLAY_EVENTS,
            );

            $collections = array_map(
                fn (Event $event) => $this->normalizeCollection($event),
                $events,
            );

            return $this->render('media/tabs/_collections.html.twig', [
                'collections' => $collections,
            ]);
        } catch (\Throwable $e) {
            $logger->error('Error loading media collections tab', [
                'error' => $e->getMessage(),
            ]);

            return $this->render('media/tabs/_collections.html.twig', [
                'collections' => [],
                'error' => 'Unable to load collections at this time. Please try again later.',
            ]);
        }
    }

    /**
     * @return array<string, int|string|null>
     */
    private function normalizeCollection(Event $event): array
    {
        $kind = $event->getKind();

        return [
            'id' => $event->getId(),
            'title' => $event->getTitle() ?: $event->getSlug() ?: '(untitled)',
            'summary' => $event->getSummary(),
            'slug' => (string) $event->getSlug(),
            'pubkey' => $event->getPubkey(),
            'createdAt' => $event->getCreatedAt(),
            'kind' => $kind,
            'itemCount' => $this->countCollectionItems($event),
            'typeKey' => match ($kind) {
                KindsEnum::CURATION_VIDEOS->value => 'media.collections.videos',
                KindsEnum::CURATION_PICTURES->value => 'media.collections.pictures',
                default => 'media.collections.heading',
            },
        ];
    }

    private function countCollectionItems(Event $event): int
    {
        $count = 0;

        foreach ($event->getTags() as $tag) {
            if (!is_array($tag) || !isset($tag[0], $tag[1])) {
                continue;
            }

            if ($tag[0] === 'a' || $tag[0] === 'e') {
                $count++;
            }
        }

        return $count;
    }
}
