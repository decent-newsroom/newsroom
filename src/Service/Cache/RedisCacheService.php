<?php
declare(strict_types=1);

namespace App\Service\Cache;

use App\Dto\UserMetadata;
use App\Entity\User;
use App\Entity\Event;
use App\Enum\KindsEnum;
use App\Repository\UserEntityRepository;
use App\Service\Nostr\NostrClient;
use App\Service\ProfileUpdateDispatcher;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Cache\InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Cache\ItemInterface;

class RedisCacheService
{
    private ?RedisViewStore $viewStore = null;
    private int $localMetadataOnlyDepth = 0;

    public function __construct(
        private readonly NostrClient            $nostrClient,
        private readonly CacheItemPoolInterface $npubCache,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface        $logger,
        private readonly ProfileUpdateDispatcher $profileUpdateDispatcher,
        private readonly UserEntityRepository   $userRepository
    ) {}

    /**
     * Inject RedisViewStore (using setter to avoid circular dependency)
     */
    public function setViewStore(RedisViewStore $viewStore): void
    {
        $this->viewStore = $viewStore;
    }

    /**
     * Run a read without scheduling metadata refreshes, including nested reads.
     */
    public function withLocalMetadataOnly(callable $read): mixed
    {
        ++$this->localMetadataOnlyDepth;
        try {
            return $read();
        } finally {
            --$this->localMetadataOnlyDepth;
        }
    }

    /**
     * We treat either display_name or a non-fallback name as usable profile metadata.
     */
    private function hasUsableUserMetadata(User $user): bool
    {
        if (!empty($user->getDisplayName())) {
            return true;
        }

        $name = $user->getName();
        $npub = $user->getNpub();

        return !empty($name) && $name !== $npub;
    }

    /**
     * Generate the cache key for user metadata (hex pubkey only).
     */
    private function getUserCacheKey(string $pubkey): string
    {
        return '0_' . $pubkey;
    }

    /**
     * @param string $pubkey Hex-encoded public key
     * @param bool $refreshOnMiss Schedule a profile refresh when local metadata is unavailable
     * @return UserMetadata
     * @throws InvalidArgumentException
     */
    public function getMetadata(string $pubkey, bool $refreshOnMiss = true): UserMetadata
    {
        if (PublicKey::fromHex(strtolower(trim((string) ($pubkey)))) === null) {
            throw new \InvalidArgumentException('getMetadata expects hex pubkey');
        }
        $cacheKey = $this->getUserCacheKey($pubkey);

        // Check if we have cached data
        try {
            $item = $this->npubCache->getItem($cacheKey);
            if ($item->isHit()) {
                $cached = $item->get();

                // Handle legacy stdClass format
                if ($cached instanceof \stdClass) {
                    $cached = UserMetadata::fromStdClass($cached);
                }

                // A cached placeholder must not hide a subsequently populated user.
                if ($cached instanceof UserMetadata && !$cached->isFallback($pubkey)) {
                    return $cached;
                }
            }
        } catch (\Throwable $e) {
            $this->logger->error('Error checking cache for user metadata.', ['exception' => $e]);
        }

        // Cache miss: Try to get metadata from database first
        try {
            $npub = (static function (string $pubkey): string { return PublicKey::fromHex(strtolower(trim($pubkey)))?->toBech32() ?? throw new \InvalidArgumentException('Not a valid hex pubkey'); })((string) ($pubkey));
            $user = $this->userRepository->findOneBy(['npub' => $npub]);

            if ($user && $this->hasUsableUserMetadata($user)) {
                // User exists in database with metadata
                $this->logger->debug('Retrieved metadata from database', ['pubkey' => substr($pubkey, 0, 8)]);
                return UserMetadata::fromUserEntity($user);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Error fetching user from database.', ['exception' => $e, 'pubkey' => substr($pubkey, 0, 8)]);
        }

        if ($refreshOnMiss && $this->localMetadataOnlyDepth === 0) {
            // No data in cache or database: dispatch async fetch (throttled)
            try {
                $this->profileUpdateDispatcher->dispatch($pubkey);
                $this->logger->debug('Dispatched async profile fetch for cache miss', ['pubkey' => substr($pubkey, 0, 8)]);
            } catch (\Throwable $e) {
                $this->logger->error('Error dispatching async profile fetch.', ['exception' => $e]);
            }
        }

        // Return default metadata immediately (non-blocking)
        return UserMetadata::createDefault($pubkey);
    }

    /**
     * Fetch metadata for multiple pubkeys at once using Redis getItems.
     * Returns local data immediately and optionally dispatches a batch fetch for misses.
     *
     * @param string[] $pubkeys Array of hex pubkeys
     * @param bool $refreshOnMiss Schedule a profile refresh when local metadata is unavailable
     * @return array<string, UserMetadata> Map of pubkey => metadata
     * @throws InvalidArgumentException
     */
    public function getMultipleMetadata(array $pubkeys, bool $refreshOnMiss = true): array
    {
        foreach ($pubkeys as $pubkey) {
            if (PublicKey::fromHex(strtolower(trim((string) ($pubkey)))) === null) {
                throw new \InvalidArgumentException('getMultipleMetadata expects all hex pubkeys');
            }
        }
        $result = [];
        $cacheKeys = array_map(fn($pubkey) => $this->getUserCacheKey($pubkey), $pubkeys);
        $pubkeyMap = array_combine($cacheKeys, $pubkeys);

        // Get all cached items — Redis may be unreachable
        $missedPubkeys = [];
        try {
            $items = $this->npubCache->getItems($cacheKeys);

            foreach ($items as $cacheKey => $item) {
                $pubkey = $pubkeyMap[$cacheKey];
                if ($item->isHit()) {
                    $cached = $item->get();

                    // Handle legacy stdClass format
                    if ($cached instanceof \stdClass) {
                        $result[$pubkey] = UserMetadata::fromStdClass($cached);
                    } elseif ($cached instanceof UserMetadata) {
                        $result[$pubkey] = $cached;
                    } else {
                        // Invalid cached data
                        $missedPubkeys[] = $pubkey;
                    }
                } else {
                    // Track cache misses
                    $missedPubkeys[] = $pubkey;
                }
            }
        } catch (\Throwable $e) {
            $this->logger->error('Redis unavailable in getMultipleMetadata, falling back to database', ['error' => $e->getMessage()]);
            // Treat all pubkeys as cache misses
            $missedPubkeys = $pubkeys;
        }

        // Try to fetch missed pubkeys from database
        if (!empty($missedPubkeys)) {
            try {
                $npubs = array_map(fn($pk) => (static function (string $pubkey): string { return PublicKey::fromHex(strtolower(trim($pubkey)))?->toBech32() ?? throw new \InvalidArgumentException('Not a valid hex pubkey'); })((string) ($pk)), $missedPubkeys);
                $users = $this->userRepository->findByNpubs($npubs);

                $foundPubkeys = [];
                foreach ($users as $user) {
                    if ($this->hasUsableUserMetadata($user)) {
                        $pubkey = (static function (string $npub): string { $npub = strtolower(trim($npub)); if (str_starts_with($npub, 'nostr:')) { $npub = substr($npub, 6); } return PublicKey::fromBech32($npub)?->toHex() ?? throw new \InvalidArgumentException('Not a valid npub'); })((string) ($user->getNpub()));
                        $result[$pubkey] = UserMetadata::fromUserEntity($user);
                        $foundPubkeys[] = $pubkey;
                    }
                }

                // Remove found pubkeys from missed list
                $missedPubkeys = array_diff($missedPubkeys, $foundPubkeys);

                if (!empty($foundPubkeys)) {
                    $this->logger->debug('Retrieved metadata from database for batch', [
                        'count' => count($foundPubkeys)
                    ]);
                }
            } catch (\Throwable $e) {
                $this->logger->error('Error fetching users from database in batch.', [
                    'exception' => $e->getMessage()
                ]);
            }
        }

        // Set defaults for any remaining misses
        foreach ($missedPubkeys as $pubkey) {
            $result[$pubkey] = UserMetadata::createDefault($pubkey);
        }

        // Dispatch batch async fetch for all misses (throttled, non-blocking)
        if ($refreshOnMiss && $this->localMetadataOnlyDepth === 0 && !empty($missedPubkeys)) {
            try {
                $queued = $this->profileUpdateDispatcher->dispatchBatch($missedPubkeys);
                $this->logger->debug('Dispatched batch async profile fetch', [
                    'requested' => count($missedPubkeys),
                    'queued' => $queued,
                    'sample' => substr($missedPubkeys[0] ?? '', 0, 8)
                ]);
            } catch (\Throwable $e) {
                $this->logger->error('Error dispatching batch profile fetch.', [
                    'error' => $e->getMessage(),
                    'count' => count($missedPubkeys)
                ]);
            }
        }

        return $result;
    }

    /**
     * Get relays for a user from cache only (non-blocking).
     * Returns empty array on cache miss - relay data should be populated asynchronously.
     *
     * @param string $npub The user's npub
     * @return array The cached relay list or empty array
     */
    public function getRelays($npub): array
    {
        $cacheKey = '10002_' . $npub;

        try {
            $item = $this->npubCache->getItem($cacheKey);
            if ($item->isHit()) {
                return $item->get() ?? [];
            }
            // Cache miss: return empty array immediately (non-blocking)
            // Relay data should be populated asynchronously via UpdateProfileProjectionHandler
            $this->logger->debug('Relay cache miss, returning empty array', ['npub' => substr($npub, 0, 12)]);
            return [];
        } catch (InvalidArgumentException $e) {
            $this->logger->error('Error getting user relays from cache.', ['exception' => $e]);
            return [];
        }
    }

    /**
     * Get a magazine index object by key.
     * @param string $slug
     * @return object|null
     * @throws InvalidArgumentException
     */
    public function getMagazineIndex(string $slug): ?Event
    {
        // redis cache lookup of magazine index by slug
        $key = 'magazine-index-' . $slug;
        $index = $this->npubCache->get($key, function (ItemInterface $item) use ($slug) {
            $item->expiresAfter(3600); // 1 hour
            return $this->findMagazineIndex($slug);
        });

        return $index instanceof Event ? $index : null;
    }

    /**
     * Read an existing index without populating the shared cache on a miss.
     * Invalid legacy cached values are ignored and retried against the database.
     */
    public function getMagazineIndexLocally(string $slug): ?Event
    {
        try {
            $item = $this->npubCache->getItem('magazine-index-' . $slug);
            $cached = $item->isHit() ? $item->get() : null;
            if ($cached instanceof Event && $cached->getKind() === KindsEnum::PUBLICATION_INDEX->value
                && $cached->getSlug() === $slug) {
                return $cached;
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Magazine cache read failed.', ['exception' => $e]);
        }

        return $this->findMagazineIndex($slug);
    }

    private function findMagazineIndex(string $slug): ?Event
    {
        $indices = $this->entityManager->getRepository(Event::class)->findBy(['kind' => KindsEnum::PUBLICATION_INDEX]);
        $indices = array_filter($indices, static fn (Event $index): bool => $index->getSlug() === $slug);
        usort($indices, static fn (Event $a, Event $b): int => $b->getCreatedAt() <=> $a->getCreatedAt());

        return $indices[0] ?? null;
    }

    /**
     * Update a magazine index by inserting a new article tag at the top.
     * @param string $key
     * @param array $articleTag The tag array, e.g. ['a', 'article:slug', ...]
     * @return bool
     */
    public function addArticleToIndex(string $key, array $articleTag): bool
    {
        $index = $this->getMagazineIndex($key);
        if (!$index || !isset($index->tags) || !is_array($index->tags)) {
            $this->logger->error('Invalid index object or missing tags array.');
            return false;
        }
        // Insert the new article tag at the top
        array_unshift($index->tags, $articleTag);
        try {
            $item = $this->npubCache->getItem($key);
            $item->set($index);
            $this->npubCache->save($item);
            return true;
        } catch (\Exception $e) {
            $this->logger->error('Error updating magazine index.', ['exception' => $e]);
            return false;
        }
    }

    /**
     * Get media events (pictures and videos) for a given npub with caching
     *
     * @param string $npub The author's npub
     * @param int $limit Maximum number of events to fetch
     * @return array Array of media events
     */
    public function getMediaEvents(string $npub, int $limit = 30): array
    {
        $cacheKey = 'media_' . $npub . '_' . $limit;
        try {
            return $this->npubCache->get($cacheKey, function (ItemInterface $item) use ($npub, $limit) {
                $item->expiresAfter(600); // 10 minutes cache for media events

                try {
                    // Use the optimized single-request method
                    $mediaEvents = $this->nostrClient->getAllMediaEventsForPubkey($npub, $limit);

                    // Deduplicate by event ID
                    $uniqueEvents = [];
                    foreach ($mediaEvents as $event) {
                        if (!isset($uniqueEvents[$event->id])) {
                            $uniqueEvents[$event->id] = $event;
                        }
                    }

                    // Convert back to indexed array and sort by date (newest first)
                    $mediaEvents = array_values($uniqueEvents);
                    usort($mediaEvents, function ($a, $b) {
                        return $b->created_at <=> $a->created_at;
                    });

                    return $mediaEvents;
                } catch (\Exception $e) {
                    $this->logger->error('Error getting media events.', ['exception' => $e, 'npub' => $npub]);
                    return [];
                }
            });
        } catch (InvalidArgumentException $e) {
            $this->logger->error('Cache error getting media events.', ['exception' => $e]);
            return [];
        }
    }

    /**
     * Get all media events for pagination (fetches large batch, caches, returns paginated)
     *
     * @param string $pubkey The author's pubkey
     * @param int $page Page number (1-based)
     * @param int $pageSize Number of items per page
     * @param bool $memoize Store a database result in the shared media cache; page reads pass false
     * @return array ['events' => array, 'hasMore' => bool, 'total' => int]
     */
    public function getMediaEventsPaginated(string $pubkey, int $page = 1, int $pageSize = 60, bool $memoize = true): array
    {
        // Cache key for all media events (not page-specific)
        $cacheKey = 'media_all_' . $pubkey;

        try {
            if ($memoize) {
                $allMediaEvents = $this->npubCache->get($cacheKey, function (ItemInterface $item) use ($pubkey) {
                    $item->expiresAfter(600); // 10 minutes cache

                    return $this->loadMediaEventsFromDatabase($pubkey);
                });
            } else {
                $item = $this->npubCache->getItem($cacheKey);
                $cached = $item->isHit() ? $item->get() : null;
                $allMediaEvents = is_array($cached) ? $cached : $this->loadMediaEventsFromDatabase($pubkey);
            }

            // Perform pagination on cached results
            $total = count($allMediaEvents);
            $offset = ($page - 1) * $pageSize;

            // Get the page slice
            $pageEvents = array_slice($allMediaEvents, $offset, $pageSize);

            // Check if there are more pages
            $hasMore = ($offset + $pageSize) < $total;

            return [
                'events' => $pageEvents,
                'hasMore' => $hasMore,
                'total' => $total,
                'page' => $page,
                'pageSize' => $pageSize,
            ];

        } catch (InvalidArgumentException $e) {
            $this->logger->error('Cache error getting paginated media events.', ['exception' => $e]);
            return [
                'events' => [],
                'hasMore' => false,
                'total' => 0,
                'page' => $page,
                'pageSize' => $pageSize,
            ];
        }
    }

    /**
     * @return list<\stdClass>
     */
    private function loadMediaEventsFromDatabase(string $pubkey): array
    {
        try {
            // Fetch from database instead of Nostr relays for better reliability
            $eventRepo = $this->entityManager->getRepository(Event::class);
            $dbEvents = $eventRepo->findMediaEventsByPubkey($pubkey, [20, 21, 22, 34235, 34236], 200);

            // Convert Event entities to stdClass objects (same format as Nostr events)
            $mediaEvents = [];
            foreach ($dbEvents as $event) {
                $obj = new \stdClass();
                $obj->id = $event->getId();
                $obj->pubkey = $event->getPubkey();
                $obj->created_at = $event->getCreatedAt();
                $obj->kind = $event->getKind();
                $obj->tags = $event->getTags();
                $obj->content = $event->getContent();
                $obj->sig = $event->getSig();
                $mediaEvents[] = $obj;
            }

            // Already sorted by created_at DESC from the query
            return $mediaEvents;
        } catch (\Exception $e) {
            $this->logger->error('Error getting media events from database.', [
                'exception' => $e,
                'pubkey' => $pubkey
            ]);
            return [];
        }
    }

    /**
     * Get a single event by ID with caching
     *
     * @param string $eventId The event ID
     * @param array|null $relays Optional relays to query
     * @return object|null The event object or null if not found
     */
    public function getEvent(string $eventId, ?array $relays = null): ?object
    {
        $cacheKey = 'event_' . $eventId . ($relays ? '_' . md5(json_encode($relays)) : '');

        try {
            return $this->npubCache->get($cacheKey, function (ItemInterface $item) use ($eventId, $relays) {
                $item->expiresAfter(1800); // 30 minutes cache for events

                try {
                    $event = $this->nostrClient->getEventById($eventId, $relays);
                    return $event;
                } catch (\Exception $e) {
                    $this->logger->error('Error getting event.', ['exception' => $e, 'eventId' => $eventId]);
                    return null;
                }
            });
        } catch (InvalidArgumentException $e) {
            $this->logger->error('Cache error getting event.', ['exception' => $e, 'eventId' => $eventId]);
            return null;
        }
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function setMetadata(string $pubkey, array $metadata): void
    {
        $cacheKey = $this->getUserCacheKey($pubkey);
        try {
            $item = $this->npubCache->getItem($cacheKey);
            $item->set($metadata);
            $item->expiresAfter(3600); // 1 hour
            $this->npubCache->save($item);
        } catch (\Exception $e) {
            $this->logger->error('Error setting user metadata.', ['exception' => $e]);
        }
    }

    private function commentsKey(string $coordinate): string
    {
        // Sanitize coordinate for cache key (replace : with _ to avoid reserved character issues)
        return 'comments_' . str_replace(':', '_', $coordinate);
    }

    /** Return cached comments payload or null */
    public function getCommentsPayload(string $coordinate): ?array
    {
        $key = $this->commentsKey($coordinate);
        try {
            $item = $this->npubCache->getItem($key);
            if ($item->isHit()) {
                $val = $item->get();
                return is_array($val) ? $val : null;
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Comments cache get failed', ['e' => $e->getMessage(), 'coord' => $coordinate]);
        }
        return null;
    }

    /** Save payload with TTL (seconds) */
    public function setCommentsPayload(string $coordinate, array $payload, int $ttl): void
    {
        $key = $this->commentsKey($coordinate);
        try {
            $item = $this->npubCache->getItem($key);
            $item->set($payload);
            $item->expiresAfter($ttl);
            $this->npubCache->save($item);
        } catch (\Throwable $e) {
            $this->logger->warning('Comments cache set failed', ['e' => $e->getMessage(), 'coord' => $coordinate]);
        }
    }

    /** Remove a cached comments payload after a locally published event is stored. */
    public function invalidateCommentsPayload(string $coordinate): void
    {
        try {
            $this->npubCache->deleteItem($this->commentsKey($coordinate));
        } catch (\Throwable $e) {
            $this->logger->warning('Comments cache invalidation failed', ['e' => $e->getMessage(), 'coord' => $coordinate]);
        }
    }

    /**
     * Invalidate Redis views that contain this profile
     * Called when profile metadata (kind 0) is updated
     *
     * @param string $pubkey Hex pubkey whose profile was updated
     */
    public function invalidateProfileViews(string $pubkey): void
    {
        if ($this->viewStore === null) {
            return; // ViewStore not injected, skip invalidation
        }

        try {
            // Invalidate user's articles view
            $this->viewStore->invalidateUserArticles($pubkey);

            // For now, we invalidate all latest views since we don't track which profiles are in them
            // In future, this could be more selective
            $this->viewStore->invalidateAll();

            $this->logger->debug('Invalidated Redis views for profile update', [
                'pubkey' => $pubkey,
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Failed to invalidate Redis views', [
                'pubkey' => $pubkey,
                'error' => $e->getMessage(),
            ]);
        }
    }

}
