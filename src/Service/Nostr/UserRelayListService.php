<?php

declare(strict_types=1);

namespace App\Service\Nostr;

use App\Entity\UserRelayList;
use App\Enum\KindsEnum;
use App\Enum\RelayPurpose;
use App\Repository\UserRelayListRepository;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;

use App\Util\RelayUrlNormalizer;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;

/**
 * Stale-while-revalidate relay list resolution with DB write-through.
 *
 * Resolution order:
 *   1. Redis/PSR-6 cache (hot, < TTL)
 *   2. Database (Event table, kind 10002) — durable stale copy
 *   3. Network fetch from profile relays (NIP-65)
 *   4. Fallback relays from RelayRegistry
 *
 * On successful network fetch the kind 10002 event is persisted to the
 * Event table (only if `created_at` is newer). This guarantees that relay
 * lists — notoriously unreliable to find on the network — survive cache
 * evictions, Redis restarts, and cold starts.
 *
 * Replaces both AuthorRelayService and the fragmented relay resolution
 * scattered across NostrClient (getNpubRelays, getRelaysFromDatabase,
 * getRelaysFromAuthorService, getTopReputableRelaysForAuthor).
 */
class UserRelayListService
{
    private const CACHE_TTL = 3600;       // 1 hour hot cache
    private const CACHE_PREFIX = 'user_relay_list_';

    public function __construct(
        private readonly NostrRelayPool $relayPool,
        private readonly RelayRegistry $relayRegistry,
        private readonly UserRelayListRepository $relayListRepository,
        private readonly EntityManagerInterface $em,
        private readonly CacheItemPoolInterface $cache,
        private readonly LoggerInterface $logger,
        private readonly ?FollowsRelayPoolService $followsRelayPoolService = null,
    ) {}

    // ------------------------------------------------------------------
    // Public API
    // ------------------------------------------------------------------

    /**
     * Get the structured relay list for a pubkey.
     *
     * The returned URLs have the project relay (wss://relay.decentnewsroom.com)
     * remapped to the local strfry URL (ws://strfry:7777) so that server-side
     * code never tries to reach the public alias from inside the Docker network.
     *
     * @return array{read: string[], write: string[], all: string[], created_at: ?int}
     */
    public function getRelayList(string $pubkeyOrNpub): array
    {
        $hex = $this->toHex($pubkeyOrNpub);

        // 1. Hot cache
        $cached = $this->fromCache($hex);
        if ($cached !== null) {
            return $this->remapProjectRelayToLocal($cached);
        }

        // 2. Database (durable stale copy)
        $dbResult = $this->fromDatabase($hex);
        if ($dbResult !== null) {
            // Warm cache from DB, then trigger async revalidation (best-effort)
            $this->writeCache($hex, $dbResult);
            return $this->remapProjectRelayToLocal($dbResult);
        }

        // 3. Network fetch (blocking)
        $networkResult = $this->fromNetwork($hex);
        if ($networkResult !== null) {
            return $this->remapProjectRelayToLocal($networkResult);
        }

        // 4. Fallback
        $fallbacks = $this->relayRegistry->getFallbackRelays();
        return [
            'read' => $fallbacks,
            'write' => $fallbacks,
            'all' => $fallbacks,
            'created_at' => null,
        ];
    }

    /**
     * Get the structured relay list for a pubkey WITHOUT remapping the project
     * relay to the internal Docker hostname.
     *
     * Use this whenever the relay list is shown to the user or stored in a context
     * that is accessible to frontend code (e.g. the User entity's `relays` field
     * rendered in the editor panel). The internal ws://strfry:7777 address is not
     * reachable from a browser and must never appear in the UI.
     *
     * @return array{read: string[], write: string[], all: string[], created_at: ?int}
     */
    public function getRelayListForDisplay(string $pubkeyOrNpub): array
    {
        $hex = $this->toHex($pubkeyOrNpub);

        $cached = $this->fromCache($hex);
        if ($cached !== null) {
            return $cached;
        }

        $dbResult = $this->fromDatabase($hex);
        if ($dbResult !== null) {
            $this->writeCache($hex, $dbResult);
            return $dbResult;
        }

        $networkResult = $this->fromNetwork($hex);
        if ($networkResult !== null) {
            return $networkResult;
        }

        // Fallback: use the public project URL, not the internal local relay
        $fallbacks = $this->relayRegistry->getFallbackRelays();
        // Replace any internal local relay in fallbacks with the public project URL
        $publicUrl = $this->relayRegistry->getProjectRelay();
        if ($publicUrl !== null) {
            $fallbacks = array_map(
                fn(string $url) => $this->relayRegistry->isProjectRelay($url) || $url === $this->relayRegistry->getLocalRelay()
                    ? $publicUrl
                    : $url,
                $fallbacks
            );
            $fallbacks = array_values(array_unique($fallbacks));
        }

        return [
            'read' => $fallbacks,
            'write' => $fallbacks,
            'all' => $fallbacks,
            'created_at' => null,
        ];
    }

    /**
     * Read recorded relay preferences for frontend use.
     *
     * @return array{read: string[], write: string[], all: string[], created_at: ?int}|null
     */
    public function getStoredRelayListForDisplay(string $pubkeyOrNpub): ?array
    {
        $hex = $this->toHex($pubkeyOrNpub);
        $data = $this->fromCache($hex) ?? $this->fromDatabase($hex);

        return $data === null ? null : $this->normalizeRelayListForDisplay($data);
    }

    /**
     * Normalize a relay list for UI/frontend use by replacing internal local relay
     * URLs with the public project relay URL.
     *
     * @param array{read?: mixed, write?: mixed, all?: mixed, created_at?: mixed} $relayList
     * @return array{read: string[], write: string[], all: string[], created_at: ?int}
     */
    public function normalizeRelayListForDisplay(array $relayList): array
    {
        $projectRelay = $this->relayRegistry->getProjectRelay();
        $localRelay = $this->relayRegistry->getLocalRelay();

        $normalize = function (mixed $urls) use ($projectRelay, $localRelay): array {
            if (!is_array($urls)) {
                return [];
            }

            $result = [];
            foreach ($urls as $url) {
                if (!is_string($url) || $url === '') {
                    continue;
                }

                $mapped = $url;
                if ($projectRelay !== null && $localRelay !== null && RelayUrlNormalizer::equals($url, $localRelay)) {
                    $mapped = $projectRelay;
                }

                if (!in_array($mapped, $result, true)) {
                    $result[] = $mapped;
                }
            }

            return $result;
        };

        $createdAt = $relayList['created_at'] ?? null;

        return [
            'read' => $normalize($relayList['read'] ?? []),
            'write' => $normalize($relayList['write'] ?? []),
            'all' => $normalize($relayList['all'] ?? []),
            'created_at' => is_int($createdAt) ? $createdAt : null,
        ];
    }

    /**
     * Get a flat array of relay URLs for a pubkey (backward-compatible).
     *
     * @return string[]
     */
    public function getRelays(string $pubkeyOrNpub): array
    {
        $list = $this->getRelayList($pubkeyOrNpub);
        return array_values(array_unique(array_merge(
            $list['read'] ?? [],
            $list['write'] ?? [],
            $list['all'] ?? [],
        )));
    }

    /**
     * Get relays for a specific purpose, merging user relays with registry defaults.
     *
     * Priority order (no truncation — all available relays are returned):
     *   1. Local relay (ingests from multiple upstreams)
     *   2. User's own relays (from their NIP-65 relay list)
     *   3. Follows relay pool — deduplicated write relays of all followed
     *      authors (CONTENT purpose only, from FollowsRelayPoolService)
     *   4. Registry defaults for the requested purpose
     *
     * @return string[]
     */
    public function getRelaysForUser(string $pubkeyOrNpub, RelayPurpose $purpose): array
    {
        $hex = $this->toHex($pubkeyOrNpub);
        $userList = $this->getRelayList($hex);

        $relays = [];

        // Start with local relay
        $local = $this->relayRegistry->getLocalRelay();
        if ($local) {
            $relays[] = $local;
        }

        // Add user relays based on purpose
        // Skip the project relay if the local relay is already in the list —
        // LOCAL and PROJECT are the same physical strfry instance, so querying
        // both wastes a slot and produces duplicate results.
        $hasLocal = $local !== null;
        $userRelays = match ($purpose) {
            RelayPurpose::CONTENT => $userList['read'] ?? $userList['all'] ?? [],
            RelayPurpose::PROFILE => $userList['all'] ?? [],
            default => $userList['all'] ?? [],
        };
        foreach ($userRelays as $relay) {
            if ($hasLocal && $this->relayRegistry->isProjectRelay($relay)) {
                continue;
            }
            if (!in_array($relay, $relays, true) && $this->isValidRelay($relay)) {
                $relays[] = $relay;
            }
        }

        // Add follows relay pool (CONTENT only) — these are the write relays
        // declared by all authors the user follows. The pool is cached in Redis
        // (30-day TTL, keyed to the kind 3 event ID) and only rebuilds when
        // the follows list actually changes. For non-content purposes (PROFILE,
        // publishing) or anonymous users this is a no-op.
        if ($purpose === RelayPurpose::CONTENT && $this->followsRelayPoolService !== null) {
            try {
                $followsPool = $this->followsRelayPoolService->getPoolForUser($hex);
                foreach ($followsPool as $relay) {
                    if ($hasLocal && $this->relayRegistry->isProjectRelay($relay)) {
                        continue;
                    }
                    if (!in_array($relay, $relays, true)) {
                        $relays[] = $relay;
                    }
                }
            } catch (\Throwable $e) {
                $this->logger->debug('UserRelayListService: follows relay pool lookup failed', [
                    'pubkey' => substr($hex, 0, 8),
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Fill with registry defaults for this purpose
        foreach ($this->relayRegistry->getForPurpose($purpose) as $relay) {
            if (!in_array($relay, $relays, true)) {
                $relays[] = $relay;
            }
        }

        return $relays;
    }

    /**
     * Get relays suitable for fetching content by this author.
     * Shortcut for getRelaysForUser() with CONTENT purpose.
     *
     * @return string[]
     */
    public function getRelaysForFetching(string $pubkeyOrNpub): array
    {
        return $this->getRelaysForUser($pubkeyOrNpub, RelayPurpose::CONTENT);
    }

    /**
     * Get known author relays for an interactive event lookup without network I/O.
     *
     * This intentionally checks only the hot cache and durable DB copy. It is used
     * while rendering request/response pages where a kind 10002 network lookup can
     * consume the whole HTTP timeout before the actual event-id query starts.
     *
     * @return string[]
     */
    public function getRelaysForEventLookupCacheOrDb(string $pubkeyOrNpub, int $maxRelays = 8): array
    {
        $hex = $this->toHex($pubkeyOrNpub);
        $userList = $this->fromCache($hex) ?? $this->fromDatabase($hex);
        if ($userList === null) {
            return [];
        }

        $relays = [];
        $local = $this->relayRegistry->getLocalRelay();
        $hasLocal = $local !== null;

        foreach (array_merge(
            $userList['write'] ?? [],
            $userList['read'] ?? [],
            $userList['all'] ?? [],
        ) as $relay) {
            if (count($relays) >= $maxRelays) {
                break;
            }
            if ($hasLocal && $this->relayRegistry->isProjectRelay($relay)) {
                continue;
            }
            if (!in_array($relay, $relays, true) && $this->isValidRelay($relay)) {
                $relays[] = $relay;
            }
        }

        return $relays;
    }

    /**
     * Get the relay set to use when fetching *content authored by* this pubkey
     * (longform, media, highlights, etc. — i.e. anything we expect to find on
     * the relays where the author publishes).
     *
     * Differs from {@see getRelaysForFetching()} on three points:
     *
     *   - Uses the author's `write` relays (NIP-65 outbox), not their `read` relays.
     *     The author publishes to write relays; that's where their kind:30023 lives.
     *   - Does NOT include the viewer's follows-pool. That pool is the union of
     *     write relays of everyone the *viewer* follows — totally orthogonal to
     *     the author whose content we're fetching, and the dominant source of
     *     fan-out blow-up in author-profile pages.
     *   - Caps the result at $maxRelays (default 20) so each REQ is bounded.
     *
     * Priority order:
     *   1. Local relay (always)
     *   2. Author's write relays (from cached NIP-65 list)
     *   3. Registry CONTENT relays as a fallback (only if needed to reach the cap)
     *
     * @return string[]
     */
    public function getRelaysForAuthorContent(string $pubkeyOrNpub, int $maxRelays = 20): array
    {
        $hex = $this->toHex($pubkeyOrNpub);
        $userList = $this->getRelayList($hex);

        $relays = [];

        $local = $this->relayRegistry->getLocalRelay();
        if ($local) {
            $relays[] = $local;
        }
        $hasLocal = $local !== null;

        // Author's write relays — that's where the author actually publishes.
        $writeRelays = $userList['write'] ?? $userList['all'] ?? [];
        foreach ($writeRelays as $relay) {
            if (count($relays) >= $maxRelays) {
                break;
            }
            if ($hasLocal && $this->relayRegistry->isProjectRelay($relay)) {
                continue;
            }
            if (!in_array($relay, $relays, true) && $this->isValidRelay($relay)) {
                $relays[] = $relay;
            }
        }

        // Top up with registry CONTENT relays only if we still have room.
        // This guards against authors with no/empty NIP-65 lists.
        if (count($relays) < $maxRelays) {
            foreach ($this->relayRegistry->getForPurpose(RelayPurpose::CONTENT) as $relay) {
                if (count($relays) >= $maxRelays) {
                    break;
                }
                if (!in_array($relay, $relays, true)) {
                    $relays[] = $relay;
                }
            }
        }

        return $relays;
    }

    /**
     * Get relays suitable for publishing on behalf of this author.
     * Non-blocking: resolves from cache first, then the persisted relay list,
     * without making a network request.
     *
     * Priority order (no truncation — all available relays are returned):
     *   1. Local relay (ingests from multiple upstreams)
     *   2. User's write relays (from cached NIP-65 relay list)
     *   3. Fallback relays (local or project)
     *
     * @return string[]
     */
    public function getRelaysForPublishing(string $pubkeyOrNpub): array
    {
        $hex = $this->toHex($pubkeyOrNpub);

        $relayList = $this->fromCache($hex);
        if ($relayList === null) {
            $relayList = $this->fromDatabase($hex);
            if ($relayList !== null) {
                $this->writeCache($hex, $relayList);
            }
        }

        $writeRelays = $relayList['write'] ?? $relayList['all'] ?? null;

        $relays = [];

        $local = $this->relayRegistry->getLocalRelay();
        if ($local) {
            $relays[] = $local;
        }

        $hasLocal = $local !== null;
        if ($writeRelays) {
            foreach ($writeRelays as $relay) {
                if ($hasLocal && $this->relayRegistry->isProjectRelay($relay)) {
                    continue;
                }
                if (!in_array($relay, $relays, true) && $this->isValidRelay($relay)) {
                    $relays[] = $relay;
                }
            }
        }

        // Fill with fallback relays (getFallbackRelays already deduplicates LOCAL/PROJECT)
        foreach ($this->relayRegistry->getFallbackRelays() as $relay) {
            if (!in_array($relay, $relays, true)) {
                $relays[] = $relay;
            }
        }

        return $relays;
    }

    /**
     * Resolve write relays using cache first, DB second.
     * No network fetch, no registry fallback — returns null when nothing is stored.
     *
     * Intended for non-interactive publishing paths (e.g. media event publish)
     * where we want the user's own relays but must not block on network I/O.
     *
     * @return string[]|null  Null means no stored relay list was found at all.
     */
    public function getWriteRelaysCacheOrDb(string $pubkeyOrNpub): ?array
    {
        $hex = $this->toHex($pubkeyOrNpub);

        $data = $this->fromCache($hex) ?? $this->fromDatabase($hex);
        if ($data === null) {
            return null;
        }

        $writeRelays = $data['write'] ?? $data['all'] ?? [];
        $local       = $this->relayRegistry->getLocalRelay();
        $hasLocal    = $local !== null;

        $relays = [];
        if ($local) {
            $relays[] = $local;
        }

        foreach ($writeRelays as $relay) {
            if ($hasLocal && $this->relayRegistry->isProjectRelay($relay)) {
                continue; // skip project-relay alias when local is already present
            }
            if (!in_array($relay, $relays, true) && $this->isValidRelay($relay)) {
                $relays[] = $relay;
            }
        }

        return $relays ?: null;
    }

    /**
     * Get the "top reputable" relays for an author — relays that are both
     * in the user's declared list AND in the registry's content relays.
     * Falls back to content relays if no overlap or no relay list found.
     *
     * Drop-in replacement for NostrClient::getTopReputableRelaysForAuthor().
     *
     * @return string[]
     */
    public function getTopRelaysForAuthor(string $pubkeyOrNpub, int $limit = 3): array
    {
        $allRelays = $this->getRelays($pubkeyOrNpub);
        $contentRelays = $this->relayRegistry->getContentRelays();

        if (empty($allRelays)) {
            return array_slice($contentRelays, 0, $limit);
        }

        // Prefer relays that are in both the author's list and content relays
        $overlap = [];
        foreach ($contentRelays as $relay) {
            if (in_array($relay, $allRelays, true) && count($overlap) < $limit) {
                $overlap[] = $relay;
            }
        }

        if (!empty($overlap)) {
            return $overlap;
        }

        // No overlap — return the author's relays filtered to valid wss:// only
        $filtered = array_filter($allRelays, fn(string $r) => $this->isValidRelay($r));
        return array_slice(array_values($filtered), 0, $limit);
    }

    /**
     * Get fallback relays (local + project). Convenience alias for RelayRegistry.
     * @return string[]
     */
    public function getFallbackRelays(): array
    {
        return $this->relayRegistry->getFallbackRelays();
    }

    /**
     * Get the structured relay list for a pubkey.
     * Backward-compatible alias for getRelayList() — matches the old
     * AuthorRelayService::getAuthorRelays() signature.
     *
     * @return array{read: string[], write: string[], all: string[], created_at: ?int}
     */
    public function getAuthorRelays(string $pubkey, bool $forceRefresh = false): array
    {
        if ($forceRefresh) {
            $this->revalidate($pubkey);
        }
        return $this->getRelayList($pubkey);
    }

    /**
     * Force a network revalidation and persist the result.
     * Called by the async UpdateRelayListMessage handler on login.
     */
    public function revalidate(string $pubkeyOrNpub): void
    {
        $hex = $this->toHex($pubkeyOrNpub);
        $this->fromNetwork($hex);
    }

    /**
     * Invalidate all caches for a pubkey.
     */
    public function invalidate(string $pubkeyOrNpub): void
    {
        $hex = $this->toHex($pubkeyOrNpub);
        try {
            $this->cache->deleteItem(self::CACHE_PREFIX . $hex);
        } catch (\Exception $e) {
            $this->logger->warning('UserRelayListService: cache invalidation failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Seed relay-list cache + DB immediately from a freshly signed kind 10002 event.
     *
     * @param array{id?: mixed, pubkey?: mixed, created_at?: mixed, kind?: mixed, tags?: mixed} $signedEvent
     * @return array{read: string[], write: string[], all: string[], created_at: ?int}|null
     */
    public function seedFromPublishedRelayListEvent(array $signedEvent): ?array
    {
        if ((int) ($signedEvent['kind'] ?? -1) !== KindsEnum::RELAY_LIST->value) {
            return null;
        }

        $pubkey = (string) ($signedEvent['pubkey'] ?? '');
        if ($pubkey === '') {
            return null;
        }

        $createdAt = (int) ($signedEvent['created_at'] ?? time());
        $tags = is_array($signedEvent['tags'] ?? null) ? $signedEvent['tags'] : [];

        $relayList = [
            'read' => [],
            'write' => [],
            'all' => [],
            'created_at' => $createdAt,
        ];

        foreach ($tags as $tag) {
            if (!is_array($tag) || ($tag[0] ?? '') !== 'r') {
                continue;
            }

            $relayUrl = $tag[1] ?? null;
            if (!is_string($relayUrl) || !$this->isValidRelay($relayUrl)) {
                continue;
            }

            $marker = $tag[2] ?? null;
            if ($marker === 'read') {
                $relayList['read'][] = $relayUrl;
            } elseif ($marker === 'write') {
                $relayList['write'][] = $relayUrl;
            } else {
                // No marker means both read + write.
                $relayList['read'][] = $relayUrl;
                $relayList['write'][] = $relayUrl;
            }
            $relayList['all'][] = $relayUrl;
        }

        $relayList['read'] = array_values(array_unique($relayList['read']));
        $relayList['write'] = array_values(array_unique($relayList['write']));
        $relayList['all'] = array_values(array_unique($relayList['all']));

        if (empty($relayList['all'])) {
            return null;
        }

        $hex = $this->toHex($pubkey);
        $this->persistToDatabase($hex, $relayList);
        $this->writeCache($hex, $relayList);

        $this->logger->info('UserRelayListService: seeded relay list from freshly published event', [
            'pubkey' => substr($hex, 0, 8),
            'relay_count' => count($relayList['all']),
        ]);

        return $relayList;
    }

    // ------------------------------------------------------------------
    // Resolution layers
    // ------------------------------------------------------------------

    private function fromCache(string $hex): ?array
    {
        try {
            $item = $this->cache->getItem(self::CACHE_PREFIX . $hex);
            if ($item->isHit()) {
                $this->logger->debug('UserRelayListService: cache hit', ['pubkey' => substr($hex, 0, 8)]);
                return $item->get();
            }
        } catch (\Exception $e) {
            $this->logger->warning('UserRelayListService: cache read error', ['error' => $e->getMessage()]);
        }
        return null;
    }

    private function fromDatabase(string $hex): ?array
    {
        try {
            $relayList = $this->relayListRepository->findByPubkey($hex);
            if (!$relayList) {
                return null;
            }

            $read = $relayList->getReadRelays();
            $write = $relayList->getWriteRelays();
            $all = $relayList->getAllRelays();

            if (empty($all)) {
                return null;
            }

            $result = [
                'read' => $read,
                'write' => $write,
                'all' => $all,
                'created_at' => $relayList->getCreatedAt(),
            ];

            $this->logger->debug('UserRelayListService: DB hit', [
                'pubkey' => substr($hex, 0, 8),
                'relay_count' => count($all),
                'age_hours' => round((time() - $relayList->getCreatedAt()) / 3600, 1),
            ]);

            return $result;
        } catch (\Exception $e) {
            $this->logger->warning('UserRelayListService: DB read error', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Fetch kind 10002 relay list from profile relays, persist to DB, warm cache.
     */
    private function fromNetwork(string $hex): ?array
    {
        $this->logger->info('UserRelayListService: fetching NIP-65 relay list from network', [
            'pubkey' => substr($hex, 0, 8),
        ]);

        try {
            $profileRelays = $this->relayRegistry->getProfileRelays();
            $request = new RelayQueryRequest(
                new RelaySet(array_map(
                    static fn (string $url): RelayEndpoint => new RelayEndpoint($url),
                    $profileRelays,
                )),
                [[
                    'kinds' => [KindsEnum::RELAY_LIST->value],
                    'authors' => [$hex],
                    'limit' => 1,
                ]],
            );
            $responses = $this->relayPool->executeRequest($request);

            // Collect events from all relay responses
            $events = [];
            foreach ($responses as $response) {
                foreach ($response->events as $event) {
                    $events[] = (object) $event->toArray();
                }
            }

            if (empty($events)) {
                $this->logger->debug('UserRelayListService: no NIP-65 relay list found on network', [
                    'pubkey' => substr($hex, 0, 8),
                ]);
                return null;
            }

            // Take the newest event
            usort($events, fn($a, $b) => ($b->created_at ?? 0) <=> ($a->created_at ?? 0));
            $latestEvent = $events[0];

            // Parse relay list from tags
            $result = ['read' => [], 'write' => [], 'all' => [], 'created_at' => $latestEvent->created_at ?? time()];

            foreach ($latestEvent->tags ?? [] as $tag) {
                if (!is_array($tag) || ($tag[0] ?? '') !== 'r') {
                    continue;
                }
                $relayUrl = $tag[1] ?? null;
                if (!$relayUrl || !$this->isValidRelay($relayUrl)) {
                    continue;
                }

                $marker = $tag[2] ?? null;
                if ($marker === 'read') {
                    $result['read'][] = $relayUrl;
                } elseif ($marker === 'write') {
                    $result['write'][] = $relayUrl;
                } else {
                    // No marker means both read and write
                    $result['read'][] = $relayUrl;
                    $result['write'][] = $relayUrl;
                }
                $result['all'][] = $relayUrl;
            }

            $result['read'] = array_values(array_unique($result['read']));
            $result['write'] = array_values(array_unique($result['write']));
            $result['all'] = array_values(array_unique($result['all']));

            if (empty($result['all'])) {
                return null;
            }

            // Write-through: persist to DB if newer
            $this->persistToDatabase($hex, $result);

            // Warm cache
            $this->writeCache($hex, $result);

            $this->logger->info('UserRelayListService: network fetch successful', [
                'pubkey' => substr($hex, 0, 8),
                'relay_count' => count($result['all']),
                'read_count' => count($result['read']),
                'write_count' => count($result['write']),
            ]);

            return $result;
        } catch (\Exception $e) {
            $this->logger->warning('UserRelayListService: network fetch failed', [
                'pubkey' => substr($hex, 0, 8),
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    // ------------------------------------------------------------------
    // Persistence
    // ------------------------------------------------------------------

    /**
     * Persist relay list to the user_relay_list table via a native upsert.
     *
     * Uses INSERT … ON CONFLICT (pubkey) DO UPDATE so that a stale PSR-6
     * cache hit, a desynchronised Postgres sequence (common after db
     * restores / bulk imports), or a concurrent write from an async worker
     * cannot produce a duplicate-key error.  The "only update if newer"
     * guard is enforced in the WHERE clause of the upsert itself.
     */
    private function persistToDatabase(string $hex, array $relayList): void
    {
        try {
            $newCreatedAt = $relayList['created_at'] ?? time();
            $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');

            $readJson  = json_encode($relayList['read']  ?? [], JSON_UNESCAPED_SLASHES);
            $writeJson = json_encode($relayList['write'] ?? [], JSON_UNESCAPED_SLASHES);

            // Native upsert: insert a new row or update an existing one for
            // this pubkey — but ONLY when the incoming event is newer.
            // This bypasses both the Doctrine identity map and the sequence
            // altogether, making sequence desync a non-issue.
            $conn = $this->em->getConnection();
            $affected = $conn->executeStatement(
                'INSERT INTO user_relay_list (pubkey, read_relays, write_relays, created_at, updated_at)
                 VALUES (:pubkey, :read, :write, :created_at, :updated_at)
                 ON CONFLICT (pubkey) DO UPDATE
                   SET read_relays  = EXCLUDED.read_relays,
                       write_relays = EXCLUDED.write_relays,
                       created_at   = EXCLUDED.created_at,
                       updated_at   = EXCLUDED.updated_at
                 WHERE user_relay_list.created_at < EXCLUDED.created_at',
                [
                    'pubkey'     => $hex,
                    'read'       => $readJson,
                    'write'      => $writeJson,
                    'created_at' => $newCreatedAt,
                    'updated_at' => $now,
                ],
            );

            if ($affected > 0) {
                $this->logger->debug('UserRelayListService: upserted relay list in DB', [
                    'pubkey'      => substr($hex, 0, 8),
                    'relay_count' => count($relayList['all'] ?? []),
                ]);
            } else {
                $this->logger->debug('UserRelayListService: DB already has newer relay list, skipped', [
                    'pubkey'      => substr($hex, 0, 8),
                    'new_created_at' => $newCreatedAt,
                ]);
            }

        } catch (\Exception $e) {
            $this->logger->warning('UserRelayListService: DB write failed', [
                'pubkey' => substr($hex, 0, 8),
                'error'  => $e->getMessage(),
            ]);
        }
    }

    private function writeCache(string $hex, array $data): void
    {
        try {
            $item = $this->cache->getItem(self::CACHE_PREFIX . $hex);
            $item->set($data);
            $item->expiresAfter(self::CACHE_TTL);
            $this->cache->save($item);
        } catch (\Exception $e) {
            $this->logger->warning('UserRelayListService: cache write error', ['error' => $e->getMessage()]);
        }
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------


    private function toHex(string $pubkeyOrNpub): string
    {
        return str_starts_with($pubkeyOrNpub, 'npub1')
            ? (static function (string $npub): string { $npub = strtolower(trim($npub)); if (str_starts_with($npub, 'nostr:')) { $npub = substr($npub, 6); } return PublicKey::fromBech32($npub)?->toHex() ?? throw new \InvalidArgumentException('Not a valid npub'); })((string) ($pubkeyOrNpub))
            : $pubkeyOrNpub;
    }

    /**
     * Validate that a URL is a valid external (user-facing) relay.
     *
     * Accepts only wss:// URLs (user relays must be public/TLS). The local
     * relay (ws://strfry:7777) is handled separately — it is always prepended
     * by the calling method and never comes from user relay lists.
     *
     * Uses filter_var for structural validation and checks the parsed hostname
     * to reject localhost (not just a naive str_contains, which would
     * incorrectly reject e.g. wss://relay.localhost.com).
     */
    private function isValidRelay(string $url): bool
    {
        $normalized = RelayUrlNormalizer::normalize($url);

        if (!str_starts_with($normalized, 'wss://')) {
            return false;
        }

        if (filter_var($normalized, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $host = parse_url($normalized, PHP_URL_HOST);

        return $host !== null && $host !== 'localhost' && $host !== '127.0.0.1';
    }

    /**
     * Replace the project relay's public hostname (wss://relay.decentnewsroom.com)
     * with the local strfry URL (ws://strfry:7777) in all relay list arrays.
     *
     * LOCAL and PROJECT are the same physical relay. Server-side code must always
     * reach strfry via the internal Docker hostname because the public alias is
     * not resolvable from inside the container network. The original event data
     * in the database is left untouched — remapping happens only at read time.
     *
     * @param array{read: string[], write: string[], all: string[], created_at: ?int} $relayList
     * @return array{read: string[], write: string[], all: string[], created_at: ?int}
     */
    private function remapProjectRelayToLocal(array $relayList): array
    {
        $localRelay = $this->relayRegistry->getLocalRelay();
        if ($localRelay === null) {
            return $relayList;
        }

        $remap = function (array $urls) use ($localRelay): array {
            $result = [];
            foreach ($urls as $url) {
                if ($this->relayRegistry->isProjectRelay($url)) {
                    // Replace with local relay, avoid duplicates
                    if (!in_array($localRelay, $result, true)) {
                        $result[] = $localRelay;
                    }
                } else {
                    $result[] = $url;
                }
            }
            return array_values($result);
        };

        return [
            'read' => $remap($relayList['read'] ?? []),
            'write' => $remap($relayList['write'] ?? []),
            'all' => $remap($relayList['all'] ?? []),
            'created_at' => $relayList['created_at'] ?? null,
        ];
    }
}
