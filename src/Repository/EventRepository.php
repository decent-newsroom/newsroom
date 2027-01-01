<?php

namespace App\Repository;

use App\Entity\Event;
use App\Enum\KindsEnum;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class EventRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Event::class);
    }

    public function getConnection(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    /** @param list<string> $coordinates @return array<string, true> */
    public function findSignedRoomCoordinates(array $coordinates): array
    {
        $coordinates = array_values(array_unique(array_filter($coordinates)));
        if ($coordinates === []) {
            return [];
        }

        $owners = [];
        $dTags = [];
        foreach ($coordinates as $coordinate) {
            if (!preg_match('/\A30402:([0-9a-f]{64}):(.+)\z/D', $coordinate, $matches)) {
                continue;
            }
            $owners[$matches[1]] = true;
            $dTags[$matches[2]] = true;
        }
        if ($owners === [] || $dTags === []) {
            return [];
        }

        $events = $this->createQueryBuilder('event')
            ->andWhere('event.kind = :kind')
            ->andWhere('event.sig <> :emptySig')
            ->andWhere('event.pubkey IN (:owners)')
            ->andWhere('event.dTag IN (:dTags)')
            ->setParameter('kind', 30402)
            ->setParameter('emptySig', '')
            ->setParameter('owners', array_keys($owners))
            ->setParameter('dTags', array_keys($dTags))
            ->getQuery()
            ->getResult();

        $signed = [];
        foreach ($events as $event) {
            if (!$event instanceof Event
                || !preg_match('/\A[0-9a-f]{128}\z/D', $event->getSig())) {
                continue;
            }
            $signed['30402:' . $event->getPubkey() . ':' . $event->getDTag()] = true;
        }
        return $signed;
    }


    /** @return list<Event> Limit article candidates before checking the exact NIP-22 root in PHP. */
    public function findRecentArticleComments(int $since, int $until, int $limit): array
    {
        $connection = $this->getConnection();
        $articleTag = $connection->getDatabasePlatform() instanceof SQLitePlatform
            ? "SELECT 1 FROM json_each(e.tags) AS tag
               WHERE tag.type = 'array' AND json_extract(tag.value, '$[0]') = 'A'
                 AND json_extract(tag.value, '$[1]') LIKE '30023:%'"
            : "SELECT 1 FROM jsonb_array_elements(
                   CASE WHEN jsonb_typeof(e.tags) = 'array' THEN e.tags ELSE '[]'::jsonb END
               ) AS tag
               WHERE tag->>0 = 'A' AND tag->>1 LIKE '30023:%'";
        $rows = $connection->fetchAllAssociative(
            "SELECT e.* FROM event e
             WHERE e.kind = 1111 AND e.created_at BETWEEN :since AND :until
               AND EXISTS ({$articleTag})
             ORDER BY e.created_at DESC, e.id ASC LIMIT :limit",
            ['since' => $since, 'until' => $until, 'limit' => $limit],
        );

        return array_map($this->mapRowToEvent(...), $rows);
    }

    /** @return list<string> Exact revisions, in the same order as the home feed source. */
    public function findRecentPublicationIndexIds(int $limit): array
    {
        return $this->createQueryBuilder('e')
            ->select('e.id')
            // A literal also permits the publication-only index in generic PostgreSQL plans.
            ->where('e.kind = ' . KindsEnum::PUBLICATION_INDEX->value)
            ->orderBy('e.created_at', 'DESC')
            ->addOrderBy('e.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()->getSingleColumnResult();
    }

    /**
     * Read a stored kind-30040 revision using raw tags, including legacy rows
     * whose extracted d_tag is absent. No relay lookup or projection is needed.
     */
    public function findLatestIndexByIdentifier(string $pubkey, string $identifier, bool $excludeMagazineIndexes = false): ?Event
    {
        $events = $this->findBy(['kind' => 30040, 'pubkey' => $pubkey], ['created_at' => 'DESC']);

        foreach ($events as $event) {
            if (!$event instanceof Event) {
                continue;
            }

            $eventIdentifier = null;
            $hasMagazineReferences = false;
            foreach ($event->getTags() as $tag) {
                if (!is_array($tag)) {
                    continue;
                }
                if (($tag[0] ?? null) === 'd') {
                    $eventIdentifier = (string) ($tag[1] ?? '');
                }
                if (($tag[0] ?? null) === 'a' && isset($tag[1]) && str_starts_with((string) $tag[1], '30040:')) {
                    $hasMagazineReferences = true;
                }
            }

            if ($eventIdentifier === $identifier && (!$excludeMagazineIndexes || !$hasMagazineReferences)) {
                return $event;
            }
        }

        return null;
    }

    /**
     * Build a JSON search condition for PostgreSQL
     * Searches for a value in the second element (index 1) of JSON array elements
     *
     * @param string $column The JSON/JSONB column to search (e.g., 'e.tags')
     * @param string $paramPlaceholder The placeholder to use in the query (e.g., ':coordinate')
     * @return string The WHERE clause condition
     */
    private function buildJsonSearchCondition(string $column, string $paramPlaceholder): string
    {
        // PostgreSQL: Check if any array element has the value at position 1
        // The tags column is native jsonb so no cast is needed.
        return "EXISTS (
            SELECT 1 FROM jsonb_array_elements({$column}) AS tag
            WHERE tag->1 = to_jsonb({$paramPlaceholder}::text)
        )";
    }

    /**
     * Build SQL OR predicates using jsonb containment for exact (tag key, value) pairs.
     *
     * @param string $column JSONB column name (e.g. e.tags)
     * @param array<int, array{0:string,1:string}> $pairs
     * @param array<string, mixed> $params Output bind params
     */
    private function buildTagContainmentOrCondition(string $column, array $pairs, array &$params): string
    {
        $orParts = [];

        foreach ($pairs as $i => [$tagName, $tagValue]) {
            $param = 'tag_match_' . $i;
            $orParts[] = "{$column} @> CAST(:{$param} AS jsonb)";
            $params[$param] = json_encode([[$tagName, $tagValue]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return '(' . implode(' OR ', $orParts) . ')';
    }

    /**
     * Map a database row to an Event entity
     */
    private function mapRowToEvent(array $row): Event
    {
        $event = new Event();
        $event->setId($row['id']);
        $event->setKind($row['kind']);
        $event->setPubkey($row['pubkey']);
        $event->setContent($row['content']);
        $event->setCreatedAt($row['created_at']);
        $event->setSig($row['sig'] ?? null);

        // Handle tags - could be JSON string or already decoded
        $tags = $row['tags'];
        if (is_string($tags)) {
            $tags = json_decode($tags, true) ?? [];
        }
        $event->setTags($tags ?? []);
        if (array_key_exists('d_tag', $row) && $row['d_tag'] !== null) {
            $event->setDTag((string) $row['d_tag']);
        } else {
            $event->extractAndSetDTag();
        }

        return $event;
    }

    /**
     * Given a list of event IDs, return a map of the ones that already exist
     * in the database. Used for bulk duplicate-check before insert.
     *
     * @param  string[] $ids
     * @return array<string, true>  Set keyed by event ID
     */
    public function findExistingIds(array $ids): array
    {
        if (empty($ids)) {
            return [];
        }

        $rows = $this->createQueryBuilder('e')
            ->select('e.id')
            ->where('e.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getArrayResult();

        $existing = [];
        foreach ($rows as $row) {
            $existing[$row['id']] = true;
        }

        return $existing;
    }

    /**
     * Get the latest created_at timestamp among events of the given kinds.
     *
     * Used by subscription workers to set a "since" filter so the relay
     * only sends events newer than what is already in the database.
     *
     * @param int[] $kinds Event kinds to check
     * @return int|null Unix timestamp of the newest event, or null if none exist
     */
    public function findLatestCreatedAtByKinds(array $kinds): ?int
    {
        if (empty($kinds)) {
            return null;
        }

        $result = $this->createQueryBuilder('e')
            ->select('MAX(e.created_at)')
            ->where('e.kind IN (:kinds)')
            ->setParameter('kinds', $kinds)
            ->getQuery()
            ->getSingleScalarResult();

        return $result !== null ? (int) $result : null;
    }

    /**
     * Find media events by kinds (20, 21, 22, 34235, 34236) excluding muted pubkeys
     *
     * @param array $kinds Array of event kinds to query
     * @param array $excludedPubkeys Array of hex pubkeys to exclude
     * @param int $limit Maximum number of events to return
     * @return Event[]
     */
    public function findMediaEvents(array $kinds = [20, 21, 22, 34235, 34236], array $excludedPubkeys = [], int $limit = 100): array
    {
        $qb = $this->createQueryBuilder('e');

        $qb->where($qb->expr()->in('e.kind', ':kinds'))
            ->setParameter('kinds', $kinds)
            ->orderBy('e.created_at', \SortDirection::Descending)
            ->setMaxResults($limit);

        if (!empty($excludedPubkeys)) {
            $qb->andWhere($qb->expr()->notIn('e.pubkey', ':excludedPubkeys'))
                ->setParameter('excludedPubkeys', $excludedPubkeys);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Find media events for a specific pubkey
     *
     * @param string $pubkey Hex pubkey
     * @param array $kinds Array of event kinds (default: 20, 21, 22, 34235, 34236)
     * @param int $limit Maximum number of events to return
     * @return Event[]
     */
    public function findMediaEventsByPubkey(string $pubkey, array $kinds = [20, 21, 22, 34235, 34236], int $limit = 100): array
    {
        $qb = $this->createQueryBuilder('e');

        $qb->where($qb->expr()->in('e.kind', ':kinds'))
            ->andWhere('e.pubkey = :pubkey')
            ->setParameter('kinds', $kinds)
            ->setParameter('pubkey', $pubkey)
            ->orderBy('e.created_at', \SortDirection::Descending)
            ->setMaxResults($limit);

        return $qb->getQuery()->getResult();
    }

    /**
     * Find media events for multiple pubkeys (for media follows tab).
     *
     * @param string[] $pubkeys  Hex pubkeys to include
     * @param int[]    $kinds    Event kinds (default: 20, 21, 22, 34235, 34236)
     * @param int      $limit    Maximum results
     * @return Event[]
     */
    public function findMediaEventsByPubkeys(array $pubkeys, array $kinds = [20, 21, 22, 34235, 34236], int $limit = 100): array
    {
        if (empty($pubkeys)) {
            return [];
        }

        $qb = $this->createQueryBuilder('e');

        $qb->where($qb->expr()->in('e.kind', ':kinds'))
            ->andWhere($qb->expr()->in('e.pubkey', ':pubkeys'))
            ->setParameter('kinds', $kinds)
            ->setParameter('pubkeys', $pubkeys)
            ->orderBy('e.created_at', \SortDirection::Descending)
            ->setMaxResults($limit);

        return $qb->getQuery()->getResult();
    }

    /**
     * Find non-NSFW media events for multiple pubkeys (for media follows tab).
     *
     * @param string[] $pubkeys  Hex pubkeys to include
     * @param int[]    $kinds    Event kinds (default: 20, 21, 22, 34235, 34236)
     * @param int      $limit    Maximum results
     * @return Event[]
     */
    public function findNonNSFWMediaEventsByPubkeys(array $pubkeys, array $kinds = [20, 21, 22, 34235, 34236], int $limit = 100): array
    {
        $events = $this->findMediaEventsByPubkeys($pubkeys, $kinds, $limit * 2);

        $filtered = array_filter($events, function (Event $event) {
            return !$event->isNSFW();
        });

        return array_slice($filtered, 0, $limit);
    }

    /**
     * Find media events by hashtags
     *
     * @param array $hashtags Array of hashtags to search for
     * @param array $kinds Array of event kinds (default: 20, 21, 22, 34235, 34236)
     * @param array $excludedPubkeys Array of hex pubkeys to exclude
     * @param int $limit Maximum number of events to return
     * @return Event[]
     */
    public function findMediaEventsByHashtags(array $hashtags, array $kinds = [20, 21, 22, 34235, 34236], array $excludedPubkeys = [], int $limit = 500): array
    {
        if (empty($hashtags)) {
            return $this->findMediaEvents($kinds, $excludedPubkeys, $limit);
        }

        $conn = $this->getEntityManager()->getConnection();
        $params = [];

        // Build kinds placeholders
        $kindsPlaceholders = [];
        foreach ($kinds as $i => $kind) {
            $kindsPlaceholders[] = ':kind_' . $i;
            $params['kind_' . $i] = $kind;
        }

        // Build hashtag conditions
        $hashtagConditions = [];
        foreach ($hashtags as $i => $hashtag) {
            $paramName = ':hashtag_' . $i;
            $hashtagConditions[] = $this->buildJsonSearchCondition('e.tags', $paramName);
            $params['hashtag_' . $i] = strtolower($hashtag);
        }

        $sql = "SELECT * FROM event e
                WHERE e.kind IN (" . implode(', ', $kindsPlaceholders) . ")
                AND (" . implode(' OR ', $hashtagConditions) . ")";

        // Build excluded pubkeys condition
        if (!empty($excludedPubkeys)) {
            $excludePlaceholders = [];
            foreach ($excludedPubkeys as $i => $pubkey) {
                $excludePlaceholders[] = ':exclude_' . $i;
                $params['exclude_' . $i] = $pubkey;
            }
            $sql .= " AND e.pubkey NOT IN (" . implode(', ', $excludePlaceholders) . ")";
        }

        $sql .= " ORDER BY e.created_at DESC LIMIT :limit";
        $params['limit'] = $limit;

        $results = $conn->executeQuery($sql, $params)->fetchAllAssociative();

        return array_map(fn($row) => $this->mapRowToEvent($row), $results);
    }

    /**
     * Find non-NSFW media events
     *
     * @param array $kinds Array of event kinds
     * @param array $excludedPubkeys Array of hex pubkeys to exclude
     * @param int $limit Maximum number of events to return
     * @return Event[]
     */
    public function findNonNSFWMediaEvents(array $kinds = [20, 21, 22, 34235, 34236], array $excludedPubkeys = [], int $limit = 100): array
    {
        $events = $this->findMediaEvents($kinds, $excludedPubkeys, $limit * 2);

        // Filter out NSFW events in PHP (complex JSON logic is easier here than in SQL)
        $filtered = array_filter($events, function(Event $event) {
            return !$event->isNSFW();
        });

        return array_slice($filtered, 0, $limit);
    }

    /**
     * Find the latest DB-backed curation collections for pictures/videos.
     *
     * Returns the newest version per (pubkey, kind, slug) and skips malformed
     * or empty curation events that do not reference any items.
     *
     * @param int[] $kinds
     * @param string[] $excludedPubkeys
     * @return Event[]
     */
    public function findLatestCurationCollections(array $kinds = [30005, 30006], array $excludedPubkeys = [], int $limit = 50): array
    {
        $fetchLimit = max($limit * 5, 100);

        $qb = $this->createQueryBuilder('e')
            ->where('e.kind IN (:kinds)')
            ->setParameter('kinds', $kinds)
            ->orderBy('e.created_at', \SortDirection::Descending)
            ->setMaxResults($fetchLimit);

        if (!empty($excludedPubkeys)) {
            $qb->andWhere('e.pubkey NOT IN (:excludedPubkeys)')
                ->setParameter('excludedPubkeys', $excludedPubkeys);
        }

        $events = $qb->getQuery()->getResult();

        $collections = [];
        $seen = [];

        foreach ($events as $event) {
            if (!$event instanceof Event) {
                continue;
            }

            $slug = $event->getSlug();
            if (!$slug) {
                continue;
            }

            $hasItems = false;
            foreach ($event->getTags() as $tag) {
                if (!is_array($tag) || !isset($tag[0], $tag[1])) {
                    continue;
                }

                if ($tag[0] === 'a' || $tag[0] === 'e') {
                    $hasItems = true;
                    break;
                }
            }

            if (!$hasItems) {
                continue;
            }

            $key = $event->getPubkey() . ':' . $event->getKind() . ':' . $slug;
            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $collections[] = $event;

            if (count($collections) >= $limit) {
                break;
            }
        }

        return $collections;
    }

    /**
     * Find event by ID
     *
     * @param string $id Event ID
     * @return Event|null
     */
    public function findById(string $id): ?Event
    {
        return $this->find($id);
    }

    /**
     * Find multiple events by their IDs in a single query.
     *
     * @param string[] $ids Event IDs
     * @return array<string, Event> Map of id => Event
     */
    public function findByIds(array $ids): array
    {
        if (empty($ids)) {
            return [];
        }

        $events = $this->createQueryBuilder('e')
            ->where('e.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();

        $map = [];
        foreach ($events as $event) {
            $map[$event->getId()] = $event;
        }

        return $map;
    }

    /**
     * Find event by naddr parameters (kind, pubkey, identifier)
     * Used for parameterized replaceable events (kinds 30000-39999)
     *
     * @param int $kind Event kind
     * @param string $pubkey Author pubkey
     * @param string $identifier Event identifier (d tag)
     * @return Event|null
     */
    public function findByNaddr(int $kind, string $pubkey, string $identifier): ?Event
    {
        $conn = $this->getEntityManager()->getConnection();

        // Fast path: use the d_tag column index (added in Phase 0 migration)
        $sql = "SELECT * FROM event e
                WHERE e.kind = :kind
                AND e.pubkey = :pubkey
                AND e.d_tag = :identifier
                ORDER BY e.created_at DESC, e.id ASC
                LIMIT 1";

        $result = $conn->executeQuery($sql, [
            'kind' => $kind,
            'pubkey' => $pubkey,
            'identifier' => $identifier,
        ])->fetchAssociative();

        // Fallback for events predating the d_tag backfill. NIP-01 identity
        // uses the first d, not any matching occurrence. Keep source order and
        // do not let a malformed first value fall through to a later d.
        if ($result === false) {
            $sql = "SELECT * FROM event e
                    WHERE e.kind = :kind
                    AND e.pubkey = :pubkey
                    AND (
                        SELECT CASE WHEN jsonb_typeof(tag->1) = 'string' THEN tag->>1 END
                        FROM jsonb_array_elements(
                            CASE WHEN jsonb_typeof(e.tags) = 'array' THEN e.tags ELSE '[]'::jsonb END
                        ) WITH ORDINALITY AS tags(tag, position)
                        WHERE jsonb_typeof(tag) = 'array' AND tag->>0 = 'd'
                        ORDER BY position
                        LIMIT 1
                    ) = :identifier
                    ORDER BY e.created_at DESC, e.id ASC
                    LIMIT 1";

            $result = $conn->executeQuery($sql, [
                'kind' => $kind,
                'pubkey' => $pubkey,
                'identifier' => $identifier,
            ])->fetchAssociative();
        }

        return $result ? $this->mapRowToEvent($result) : null;
    }

    /**
     * Batch variant of {@see findByNaddr}: resolve many addressable coordinates
     * (`kind:pubkey:d`) to their current (latest) replaceable events in a
     * single query.
     *
     * Returns a map coordinate → Event. Coordinates with no matching event
     * are absent from the map.
     *
     * Used by NIP-GX traversal to prefetch all parent / root / child addresses
     * across a stage's input items in one round-trip instead of N.
     *
     * @param string[] $coordinates Each of the form "kind:pubkey:d". Duplicates allowed; deduplicated internally.
     * @return array<string, Event>
     */
    public function findByCoordinates(array $coordinates): array
    {
        if (empty($coordinates)) {
            return [];
        }

        $conn = $this->getEntityManager()->getConnection();

        // Parse and deduplicate. Invalid coordinates are skipped silently —
        // they simply won't appear in the result map.
        $parsed = [];
        foreach (array_unique($coordinates) as $coord) {
            $parts = explode(':', $coord, 3);
            if (count($parts) !== 3 || !ctype_digit($parts[0])) {
                continue;
            }
            $parsed[$coord] = [(int) $parts[0], $parts[1], $parts[2]];
        }
        if (empty($parsed)) {
            return [];
        }

        // Build an OR of (kind, pubkey, d_tag) triples. PostgreSQL's planner
        // can use the d_tag column index efficiently when each disjunct is
        // equality on the three indexed columns; for very large batches we
        // cap at MAX_CHUNK and chunk the query, to keep parameter count
        // bounded (PG's practical limit is 65535 bind params).
        $map = [];
        foreach (array_chunk($parsed, 500, preserve_keys: true) as $chunk) {
            $whereParts = [];
            $params = [];
            $i = 0;
            foreach ($chunk as $coord => [$kind, $pubkey, $d]) {
                $whereParts[] = "(e.kind = :k{$i} AND e.pubkey = :p{$i} AND e.d_tag = :d{$i})";
                $params["k{$i}"] = $kind;
                $params["p{$i}"] = $pubkey;
                $params["d{$i}"] = $d;
                $i++;
            }

            // created_at DESC so that for replaceable events we keep the latest
            // version per coordinate when we pick the first row seen per coord.
            $sql = 'SELECT * FROM event e WHERE '
                . implode(' OR ', $whereParts)
                . ' ORDER BY e.created_at DESC';

            $rows = $conn->executeQuery($sql, $params)->fetchAllAssociative();

            foreach ($rows as $row) {
                $coord = $row['kind'] . ':' . $row['pubkey'] . ':' . ($row['d_tag'] ?? '');
                if (!isset($map[$coord])) {
                    $map[$coord] = $this->mapRowToEvent($row);
                }
            }
        }

        return $map;
    }

    /**
     * Resolve only local kind-30040 targets for a bounded TOC page.
     *
     * Unpinned coordinates return their current local revision (highest
     * created_at, then the lexicographically lowest event ID). Explicit event
     * IDs are returned exactly and are never substituted with a newer
     * coordinate revision. The query returns at most one row per coordinate
     * plus one row per exact ID.
     *
     * @param list<string> $coordinates Canonical `30040:pubkey:d` identities
     * @param list<string> $eventIds Exact hexadecimal event IDs
     * @return array{coordinates: array<string, Event>, eventIds: array<string, Event>}
     */
    public function findPublicationIndexTargets(array $coordinates, array $eventIds): array
    {
        return $this->findBoundedReferenceTargets($coordinates, $eventIds, [30040]);
    }

    /**
     * DB-only target lookup for one workspace page. Exact IDs may return
     * non-public kinds; callers must authorize before exposing any metadata.
     * Returned Events are detached metadata-only read objects, not complete
     * signed events or persistence inputs.
     *
     * @param list<string> $coordinates
     * @param list<string> $eventIds
     * @return array{coordinates: array<string, Event>, eventIds: array<string, Event>}
     */
    public function findWorkspacePreviewTargets(array $coordinates, array $eventIds): array
    {
        if (count($coordinates) + count($eventIds) > 50) {
            throw new \InvalidArgumentException('Workspace target lookup is limited to one page.');
        }

        $kinds = [];
        foreach ($coordinates as $coordinate) {
            $kind = explode(':', $coordinate, 2)[0];
            if (ctype_digit($kind) && (int) $kind <= 65535) {
                $kinds[] = (int) $kind;
            }
        }

        return $this->findBoundedReferenceTargets($coordinates, $eventIds, array_unique($kinds), metadataOnly: true);
    }

    /**
     * Metadata-only Article candidates for the separately entitled,
     * read-only NKBIP drive opener. Exact IDs are still checked against their
     * source occurrence and Article projection by the caller.
     *
     * @param list<string> $coordinates
     * @param list<string> $eventIds
     * @return array{coordinates: array<string, Event>, eventIds: array<string, Event>}
     */
    public function findWorkspaceDriveArticleTargets(array $coordinates, array $eventIds): array
    {
        if (count($coordinates) + count($eventIds) > 50) {
            throw new \InvalidArgumentException('Drive Article lookup is limited to one directory page.');
        }

        return $this->findBoundedReferenceTargets($coordinates, $eventIds, [30023], metadataOnly: true);
    }

    /**
     * Load one exact-event opening target from the local database. Address
     * winners use the same current-revision ordering as page previews; an
     * explicit version pin is passed in the exact-ID list and is never
     * replaced by a coordinate winner.
     *
     * @param list<string> $coordinates
     * @param list<string> $eventIds
     * @return array{coordinates: array<string, Event>, eventIds: array<string, Event>}
     */
    public function findWorkspaceDriveOpenTargets(array $coordinates, array $eventIds): array
    {
        if (count($coordinates) + count($eventIds) > 1) {
            throw new \InvalidArgumentException('Drive event opening resolves one local target at a time.');
        }

        return $this->findBoundedReferenceTargets(
            $coordinates,
            $eventIds,
            [30023, 30040, 30041],
        );
    }

    /**
     * Resolve a bounded batch using the same local address selection as
     * findByNaddr(), including its indexed-first legacy fallback.
     *
     * @param list<string> $coordinates
     * @param list<string> $eventIds
     * @return array{coordinates: array<string, Event>, eventIds: array<string, Event>}
     */
    public function findHighlightSourceTargets(array $coordinates, array $eventIds): array
    {
        if (count($coordinates) + count($eventIds) > 128) {
            throw new \InvalidArgumentException('Highlight source lookup is limited to 128 references.');
        }

        $kinds = [];
        foreach ($coordinates as $coordinate) {
            $parts = explode(':', $coordinate, 3);
            if (count($parts) === 3 && ctype_digit($parts[0])) {
                $kind = (int) $parts[0];
                if ($kind >= 30000 && $kind <= 39999) {
                    $kinds[$kind] = $kind;
                }
            }
        }

        $indexed = $this->findBoundedReferenceTargets(
            $coordinates,
            [],
            array_values($kinds),
            metadataOnly: true,
            highlightPreview: true,
            indexedIdentity: true,
        );
        $missing = array_values(array_filter(
            $coordinates,
            static fn (string $coordinate): bool => !isset($indexed['coordinates'][$coordinate]),
        ));
        $targets = $this->findBoundedReferenceTargets(
            $missing,
            $eventIds,
            array_values($kinds),
            metadataOnly: true,
            highlightPreview: true,
        );
        $targets['coordinates'] = $indexed['coordinates'] + $targets['coordinates'];

        return $targets;
    }

    /**
     * Resolve NKBIP-04 directory targets without selecting their body or
     * signature. Current coordinates use the newest local revision.
     *
     * @param list<string> $coordinates
     * @param list<string> $eventIds
     * @return array{coordinates: array<string, Event>, eventIds: array<string, Event>}
     */
    public function findWorkspaceDirectoryTargets(array $coordinates, array $eventIds): array
    {
        if (count($coordinates) + count($eventIds) > 50) {
            throw new \InvalidArgumentException('Workspace directory lookup is limited to one page.');
        }

        return $this->findBoundedReferenceTargets(
            $coordinates,
            $eventIds,
            [30045],
            metadataOnly: true,
        );
    }

    /**
     * Return the current local drive revision for each owner's d-coordinate.
     * A non-empty current revision is omitted after winner selection; older
     * revisions are never substituted. The result is bounded for inventory use.
     *
     * @return list<Event>
     */
    public function findWorkspaceCurrentDrives(string $pubkey, int $limit = 400): array
    {
        $pubkey = strtolower($pubkey);
        if (preg_match('/^[0-9a-f]{64}$/', $pubkey) !== 1 || $limit < 1) {
            return [];
        }
        $limit = min($limit, 400);

        $connection = $this->getEntityManager()->getConnection();
        $platform = $connection->getDatabasePlatform();
        $dTagExpression = match (true) {
            $platform instanceof PostgreSQLPlatform => "COALESCE(
                (SELECT tag.value->>1
                 FROM jsonb_array_elements(e.tags) WITH ORDINALITY AS tag(value, ordinality)
                 WHERE tag.value->>0 = 'd'
                 ORDER BY tag.ordinality
                 LIMIT 1),
                e.d_tag,
                ''
            )",
            $platform instanceof SQLitePlatform => "COALESCE(
                (SELECT json_extract(tag.value, '$[1]')
                 FROM json_each(e.tags) AS tag
                 WHERE json_extract(tag.value, '$[0]') = 'd'
                 ORDER BY CAST(tag.key AS INTEGER)
                 LIMIT 1),
                e.d_tag,
                ''
            )",
            default => "COALESCE(e.d_tag, '')",
        };
        $sql = "SELECT e.id, e.kind, e.pubkey, e.created_at, e.tags, e.d_tag,
                       '' AS content, '' AS sig
                FROM event e
                INNER JOIN (
                    SELECT id FROM (
                        SELECT e.id,
                               ROW_NUMBER() OVER (
                                   PARTITION BY lower(e.pubkey), {$dTagExpression}
                                   ORDER BY e.created_at DESC, lower(e.id) ASC
                               ) AS revision_rank
                        FROM event e
                        WHERE e.kind = :kind AND lower(e.pubkey) = :pubkey
                    ) current_revisions
                    WHERE revision_rank = 1
                ) winners ON lower(e.id) = lower(winners.id)
                WHERE e.content = ''
                ORDER BY e.created_at DESC, lower(e.id) ASC
                LIMIT :limit";
        $rows = $connection->executeQuery($sql, [
            'kind' => 30042,
            'pubkey' => $pubkey,
            'limit' => $limit,
        ], [
            'kind' => \Doctrine\DBAL\ParameterType::INTEGER,
            'pubkey' => \Doctrine\DBAL\ParameterType::STRING,
            'limit' => \Doctrine\DBAL\ParameterType::INTEGER,
        ])->fetchAllAssociative();

        return array_map(fn (array $row): Event => $this->mapRowToEvent($row), $rows);
    }

    /**
     * Iterate current inventory revisions in bounded batches. Parameterized
     * identities use the first signed d tag, never the derived column.
     *
     * @param list<int> $listKinds
     * @return \Generator<int, Event>
     */
    public function iterateReadingNookEvents(string $pubkey, array $listKinds, bool $includeDrives): \Generator
    {
        if (preg_match('/^[0-9a-f]{64}$/D', $pubkey) !== 1 || $listKinds === []) {
            return;
        }

        $connection = $this->getEntityManager()->getConnection();
        $platform = $connection->getDatabasePlatform();
        [$firstDTag, $tagsAreArray, $identifier] = $this->readingNookIdentitySql($platform);
        $kinds = array_unique(array_map('intval', $listKinds));
        if ($includeDrives) {
            $kinds[] = 30042;
        }
        $kindList = implode(',', $kinds);
        $sql = "WITH raw AS (
                SELECT e.*, CASE WHEN e.kind >= 30000 AND e.kind <= 39999 THEN {$firstDTag} END AS first_d
                FROM event e
                WHERE e.kind IN ({$kindList})
                    AND {$tagsAreArray}
                    AND ((e.kind = 30042 AND lower(e.pubkey) = :pubkey)
                        OR (e.kind <> 30042 AND e.pubkey = :pubkey))
            ), identities AS (
                SELECT e.*, {$identifier} AS signed_identifier FROM raw e
            ), ranked AS (
                SELECT e.*,
                    CASE WHEN e.kind = 30042 THEN 1 ELSE 0 END AS source_rank,
                    ROW_NUMBER() OVER (
                        PARTITION BY e.kind, CASE
                            WHEN e.kind >= 30000 AND e.kind <= 39999 THEN e.signed_identifier
                            ELSE '' END
                        ORDER BY e.created_at DESC, lower(e.id) ASC, e.id ASC
                    ) AS revision_rank
                FROM identities e
                WHERE (e.kind < 30000 OR e.kind > 39999 OR e.signed_identifier IS NOT NULL)
            )
            SELECT e.* FROM ranked e
            WHERE e.revision_rank = 1
            ORDER BY e.created_at DESC, e.source_rank ASC, lower(e.id) ASC, e.id ASC";
        $toEvent = function (array $row): Event {
            $event = $this->mapRowToEvent($row);
            if ($event->getKind() !== 30042) {
                $event->setDTag($row['d_tag'] === null ? null : (string) $row['d_tag']);
            }

            return $event;
        };
        if ($platform instanceof SQLitePlatform) {
            $result = $connection->executeQuery($sql, ['pubkey' => $pubkey]);
            while (($row = $result->fetchAssociative()) !== false) {
                yield $toEvent($row);
            }

            return;
        }

        // A server-side cursor avoids buffering the complete winner set in PDO
        // and evaluates the revision window only once.
        $cursor = 'nook_' . bin2hex(random_bytes(8));
        $connection->beginTransaction();
        $completed = false;
        try {
            $connection->executeStatement("DECLARE {$cursor} NO SCROLL CURSOR FOR {$sql}", ['pubkey' => $pubkey]);
            do {
                $rows = $connection->executeQuery("FETCH FORWARD 128 FROM {$cursor}")->fetchAllAssociative();
                foreach ($rows as $row) {
                    yield $toEvent($row);
                }
            } while (count($rows) === 128);
            $connection->executeStatement("CLOSE {$cursor}");
            $completed = true;
        } finally {
            if ($completed) {
                $connection->commit();
            } else {
                $connection->rollBack();
            }
        }
    }

    /**
     * Resolve the newest revision of a signed coordinate, without
     * trusting a possibly stale d_tag projection.
     */
    public function findLatestBySignedCoordinate(int $kind, string $pubkey, string $dTag): ?Event
    {
        if ($kind < 30000 || $kind > 39999 || preg_match('/^[0-9a-f]{64}$/D', $pubkey) !== 1) {
            return null;
        }
        $connection = $this->getEntityManager()->getConnection();
        [$firstDTag, $tagsAreArray, $identifier] = $this->readingNookIdentitySql($connection->getDatabasePlatform());
        $sql = "WITH raw AS (
                    SELECT e.*, {$firstDTag} AS first_d FROM event e
                    WHERE e.kind = :kind AND e.pubkey = :pubkey AND {$tagsAreArray}
                ), identities AS (
                    SELECT e.*, {$identifier} AS signed_identifier FROM raw e
                )
                SELECT * FROM identities WHERE first_d IS NOT NULL AND signed_identifier = :identifier
                ORDER BY created_at DESC, lower(id) ASC, id ASC LIMIT 1";
        $row = $connection->executeQuery($sql, [
            'kind' => $kind, 'pubkey' => $pubkey, 'identifier' => $dTag,
        ])->fetchAssociative();

        return $row === false ? null : $this->mapRowToEvent($row);
    }

    /**
     * Resolve one bounded page of subscription identities, including metadata,
     * using signed first-d identities and deterministic revision ordering.
     *
     * @param list<array{kind: int, pubkey: string, dTag: ?string}> $identities
     * @return array<string, Event> keyed by `0:pubkey` or `kind:pubkey:d`
     */
    public function findReadingNookSubscriptionTargets(array $identities): array
    {
        if (count($identities) > 128) {
            throw new \InvalidArgumentException('Subscription target batch is too large.');
        }
        $rawConditions = $identityConditions = $params = [];
        foreach ($identities as $i => $identity) {
            $kind = $identity['kind'];
            $pubkey = $identity['pubkey'];
            if (preg_match('/^[0-9a-f]{64}$/D', $pubkey) !== 1
                || ($kind !== 0 && ($kind < 30000 || $kind > 39999 || !is_string($identity['dTag'])))) {
                continue;
            }
            $pair = "(e.kind = :kind{$i} AND e.pubkey = :pubkey{$i})";
            $rawConditions[] = $pair;
            $identityConditions[] = $kind === 0 ? $pair : "({$pair} AND e.signed_identifier = :d{$i})";
            $params["kind{$i}"] = $kind;
            $params["pubkey{$i}"] = $pubkey;
            if ($kind !== 0) {
                $params["d{$i}"] = $identity['dTag'];
            }
        }
        if ($rawConditions === []) {
            return [];
        }
        $connection = $this->getEntityManager()->getConnection();
        [$firstDTag, $tagsAreArray, $identifier] = $this->readingNookIdentitySql($connection->getDatabasePlatform());
        $sql = 'WITH raw AS (
                    SELECT e.*, CASE WHEN ' . $tagsAreArray . ' THEN 1 ELSE 0 END AS valid_tags,
                        CASE WHEN e.kind = 0 THEN NULL ELSE ' . $firstDTag . ' END AS first_d
                    FROM event e WHERE (e.kind = 0 OR ' . $tagsAreArray . ') AND (' . implode(' OR ', $rawConditions) . ')
                ), identities AS (
                    SELECT e.*, CASE WHEN e.kind = 0 THEN NULL ELSE ' . $identifier . ' END AS signed_identifier FROM raw e
                ), ranked AS (
                    SELECT e.*, ROW_NUMBER() OVER (
                        PARTITION BY e.kind, e.pubkey, e.signed_identifier
                        ORDER BY e.created_at DESC, lower(e.id) ASC, e.id ASC
                    ) AS revision_rank
                    FROM identities e WHERE ' . implode(' OR ', $identityConditions) . '
                ) SELECT * FROM ranked WHERE revision_rank = 1';
        $result = [];
        foreach ($connection->executeQuery($sql, $params)->fetchAllAssociative() as $row) {
            if ((int) $row['valid_tags'] !== 1) {
                // A malformed current metadata event must not expose an older
                // revision as though it were the current signed profile.
                continue;
            }
            $key = $row['kind'] . ':' . $row['pubkey'];
            if ((int) $row['kind'] !== 0) {
                $key .= ':' . $row['signed_identifier'];
            }
            $result[$key] = $this->mapRowToEvent($row);
        }

        return $result;
    }

    /**
     * @return array{string, string, string} First d-tag SQL, valid tag-array
     *         predicate, and signed identifier SQL over the raw CTE alias e.
     */
    private function readingNookIdentitySql(\Doctrine\DBAL\Platforms\AbstractPlatform $platform): array
    {
        return match (true) {
            $platform instanceof PostgreSQLPlatform => [
                "(SELECT tag.value FROM jsonb_array_elements(
                    CASE WHEN jsonb_typeof(e.tags) = 'array' THEN e.tags ELSE '[]'::jsonb END
                ) WITH ORDINALITY AS tag(value, ordinality)
                WHERE jsonb_typeof(tag.value) = 'array' AND tag.value->>0 = 'd'
                ORDER BY tag.ordinality LIMIT 1)",
                "jsonb_typeof(e.tags) = 'array'",
                "CASE WHEN e.first_d IS NULL THEN CASE WHEN e.kind = 30042 THEN NULL ELSE '' END
                    WHEN jsonb_typeof(e.first_d->1) = 'string' THEN e.first_d->>1 ELSE NULL END",
            ],
            $platform instanceof SQLitePlatform => [
                "(SELECT tag.value FROM json_each(
                    CASE WHEN json_valid(e.tags) AND json_type(e.tags) = 'array' THEN e.tags ELSE '[]' END
                ) AS tag WHERE CASE WHEN tag.type = 'array' THEN json_extract(tag.value, '$[0]') END = 'd'
                ORDER BY CAST(tag.key AS INTEGER) LIMIT 1)",
                "CASE WHEN json_valid(e.tags) THEN json_type(e.tags) = 'array' ELSE 0 END",
                "CASE WHEN e.first_d IS NULL THEN CASE WHEN e.kind = 30042 THEN NULL ELSE '' END
                    WHEN json_type(e.first_d, '$[1]') = 'text' THEN json_extract(e.first_d, '$[1]') ELSE NULL END",
            ],
            default => throw new \LogicException('Reading Nook inventory requires PostgreSQL or SQLite.'),
        };
    }

    /**
     * @param list<string> $coordinates
     * @param list<string> $eventIds
     * @param list<int> $kinds
     * @return array{coordinates: array<string, Event>, eventIds: array<string, Event>}
     */
    private function findBoundedReferenceTargets(
        array $coordinates,
        array $eventIds,
        array $kinds,
        bool $metadataOnly = false,
        bool $requireEmptyContent = false,
        bool $highlightPreview = false,
        bool $indexedIdentity = false,
    ): array
    {
        $coordinates = array_values(array_unique(array_filter(
            $coordinates,
            static function (string $coordinate) use ($kinds): bool {
                $parts = explode(':', $coordinate, 3);

                return count($parts) === 3
                    && in_array($parts[0], array_map('strval', $kinds), true)
                    && preg_match('/^[0-9a-f]{64}$/', $parts[1]) === 1;
            },
        )));
        $eventIds = array_values(array_unique(array_filter(
            array_map('strtolower', $eventIds),
            static fn (string $id): bool => preg_match('/^[0-9a-f]{64}$/', $id) === 1,
        )));

        if ($coordinates === [] && $eventIds === []) {
            return ['coordinates' => [], 'eventIds' => []];
        }

        $connection = $this->getEntityManager()->getConnection();
        $platform = $connection->getDatabasePlatform();
        $dTagExpression = match (true) {
            $indexedIdentity => 'e.d_tag',
            $highlightPreview && $platform instanceof PostgreSQLPlatform => "(SELECT
                    CASE WHEN jsonb_typeof(tag.value->1) = 'string' THEN tag.value->>1 END
                FROM jsonb_array_elements(
                    CASE WHEN jsonb_typeof(e.tags) = 'array' THEN e.tags ELSE '[]'::jsonb END
                ) WITH ORDINALITY AS tag(value, ordinality)
                WHERE jsonb_typeof(tag.value) = 'array' AND tag.value->>0 = 'd'
                ORDER BY tag.ordinality
                LIMIT 1)",
            $highlightPreview && $platform instanceof SQLitePlatform => "(
                (SELECT CASE WHEN json_type(tag.value, '$[1]') = 'text'
                             THEN json_extract(tag.value, '$[1]') END
                 FROM json_each(
                     CASE WHEN json_valid(e.tags) AND json_type(e.tags) = 'array' THEN e.tags ELSE '[]' END
                 ) AS tag
                 WHERE CASE WHEN tag.type = 'array' THEN json_extract(tag.value, '$[0]') END = 'd'
                 ORDER BY CAST(tag.key AS INTEGER)
                 LIMIT 1)
            )",
            $highlightPreview => throw new \LogicException('Highlight source lookup requires PostgreSQL or SQLite.'),
            $platform instanceof PostgreSQLPlatform => "COALESCE(
                (SELECT tag.value->>1
                 FROM jsonb_array_elements(e.tags) WITH ORDINALITY AS tag(value, ordinality)
                 WHERE tag.value->>0 = 'd'
                 ORDER BY tag.ordinality
                 LIMIT 1),
                e.d_tag,
                ''
            )",
            $platform instanceof SQLitePlatform => "COALESCE(
                (SELECT json_extract(tag.value, '$[1]')
                 FROM json_each(e.tags) AS tag
                 WHERE json_extract(tag.value, '$[0]') = 'd'
                 ORDER BY CAST(tag.key AS INTEGER)
                 LIMIT 1),
                e.d_tag,
                ''
            )",
            default => "COALESCE(e.d_tag, '')",
        };
        $pubkeyExpression = $highlightPreview ? 'e.pubkey' : 'lower(e.pubkey)';
        $idOrder = $highlightPreview ? 'e.id' : 'lower(e.id)';
        $idExpression = $highlightPreview ? 'e.id' : 'lower(e.id)';
        $params = [];
        $coordinateSql = [];
        foreach ($coordinates as $index => $coordinate) {
            [$kind, $pubkey, $identifier] = explode(':', $coordinate, 3);
            $coordinateSql[] = sprintf(
                "(e.kind = :kind_%d AND %s = :pubkey_%d AND %s = :d_tag_%d)",
                $index,
                $pubkeyExpression,
                $index,
                $dTagExpression,
                $index,
            );
            $params['kind_' . $index] = (int) $kind;
            $params['pubkey_' . $index] = $pubkey;
            $params['d_tag_' . $index] = $identifier;
        }

        $selected = [];
        if ($coordinateSql !== []) {
            $selected[] = sprintf(
                "SELECT id, 'coordinate' AS target_type FROM (
                    SELECT e.id,
                           ROW_NUMBER() OVER (
                               PARTITION BY e.kind, %s, %s
                               ORDER BY e.created_at DESC, %s ASC
                           ) AS revision_rank
                    FROM event e
                    WHERE (%s)
                ) current_revisions
                WHERE revision_rank = 1",
                $pubkeyExpression,
                $dTagExpression,
                $idOrder,
                implode(' OR ', $coordinateSql),
            );
        }

        if ($eventIds !== []) {
            $idPlaceholders = [];
            foreach ($eventIds as $index => $eventId) {
                $placeholder = 'event_id_' . $index;
                $idPlaceholders[] = ':' . $placeholder;
                $params[$placeholder] = $eventId;
            }
            // Exact pins are fetched by ID first, then the caller validates
            // their declared kind/pubkey/d-tag. A wrong-kind pin is a mismatch,
            // not a reason to fall back to the current coordinate revision.
            $selected[] = "SELECT e.id, 'exact' AS target_type FROM event e WHERE {$idExpression} IN ("
                . implode(', ', $idPlaceholders) . ')';
        }

        // Workspace reads never select body or signature data. These detached
        // read objects are not complete signed events and must not be persisted.
        $columns = $metadataOnly
            ? "e.id, e.kind, e.pubkey, e.created_at, e.tags, e.d_tag, '' AS content, '' AS sig"
            : 'e.*';
        $sql = 'SELECT ' . $columns . ', requested_targets.target_type FROM event e INNER JOIN ('
            . implode(' UNION ALL ', $selected)
            . ') requested_targets ON e.id = requested_targets.id'
            . ($requireEmptyContent ? " WHERE e.content = ''" : '')
            . ' ORDER BY e.created_at DESC, lower(e.id) ASC, requested_targets.target_type';
        $rows = $connection->executeQuery($sql, $params)->fetchAllAssociative();

        $coordinateCandidates = [];
        $exactCandidates = [];
        foreach ($rows as $row) {
            $event = $this->mapRowToEvent($row);
            $id = strtolower($event->getId());
            if (($row['target_type'] ?? null) === 'coordinate') {
                $coordinateCandidates[$id] = $event;
            } elseif (($row['target_type'] ?? null) === 'exact') {
                $exactCandidates[$id] = $event;
            }
        }

        $byCoordinate = [];
        foreach ($coordinates as $coordinate) {
            [$kind, $pubkey, $identifier] = explode(':', $coordinate, 3);
            foreach ($coordinateCandidates as $event) {
                $eventIdentifier = $indexedIdentity
                    ? $event->getDTag()
                    : ($highlightPreview ? $this->firstSignedDTag($event) : $this->dTagFromEvent($event));
                if ($event->getKind() !== (int) $kind
                    || strtolower($event->getPubkey()) !== $pubkey
                    || $eventIdentifier !== $identifier) {
                    continue;
                }
                $byCoordinate[$coordinate] = $event;
                break;
            }
        }

        $byExactId = [];
        foreach ($eventIds as $eventId) {
            if (isset($exactCandidates[$eventId])) {
                $byExactId[$eventId] = $exactCandidates[$eventId];
            }
        }

        return ['coordinates' => $byCoordinate, 'eventIds' => $byExactId];
    }

    private function firstSignedDTag(Event $event): ?string
    {
        /** @var array<array-key, mixed> $tags */
        $tags = $event->getTags();
        foreach ($tags as $tag) {
            if (is_array($tag) && ($tag[0] ?? null) === 'd') {
                return is_string($tag[1] ?? null) ? $tag[1] : null;
            }
        }

        return '';
    }

    private function dTagFromEvent(Event $event): string
    {
        foreach ($event->getTags() as $tag) {
            if (is_array($tag) && ($tag[0] ?? null) === 'd' && is_string($tag[1] ?? null)) {
                return $tag[1];
            }
        }

        return $event->getDTag() ?? '';
    }

    /**
     * Find highlight events (kind 9802) that reference articles
     *
     * @param int $limit Maximum number of highlights to return
     * @return Event[]
     */
    public function findHighlights(int $limit = 200): array
    {
        $qb = $this->createQueryBuilder('e');

        $qb->where('e.kind = :kind')
            ->setParameter('kind', 9802)
            ->orderBy('e.created_at', \SortDirection::Descending)
            ->setMaxResults($limit);

        return $qb->getQuery()->getResult();
    }

    /**
     * Save or update an event
     *
     * @param Event $event
     * @param bool $flush
     * @return void
     */
    public function save(Event $event, bool $flush = false): void
    {
        $this->getEntityManager()->persist($event);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Flush changes to database
     *
     * @return void
     */
    public function flush(): void
    {
        $this->getEntityManager()->flush();
    }

    /**
     * Find latest metadata event (kind:0) for a pubkey.
     *
     * Uses composite index (pubkey, kind, created_at DESC) for efficient lookup.
     *
     * @param string $pubkeyHex Hex pubkey
     * @return Event|null Latest kind:0 event or null if not found
     */
    public function findLatestMetadataByPubkey(string $pubkeyHex): ?Event
    {
        return $this->createQueryBuilder('e')
            ->where('e.pubkey = :pubkey')
            ->andWhere('e.kind = :kind')
            ->setParameter('pubkey', $pubkeyHex)
            ->setParameter('kind', 0)
            ->orderBy('e.created_at', \SortDirection::Descending)
            ->addOrderBy('e.id', \SortDirection::Ascending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Find the latest persisted kind:0 metadata event for each requested pubkey.
     *
     * @param array<mixed> $pubkeys Hex pubkeys
     * @return array<string, Event> Map of pubkey => metadata event
     */
    public function findLatestMetadataByPubkeys(array $pubkeys): array
    {
        $pubkeys = array_values(array_unique(array_filter(
            $pubkeys,
            static fn (mixed $pubkey): bool => is_string($pubkey) && $pubkey !== '',
        )));

        if ($pubkeys === []) {
            return [];
        }

        $connection = $this->getEntityManager()->getConnection();
        $ids = $connection->executeQuery(
            <<<'SQL'
                SELECT DISTINCT ON (pubkey) id
                FROM event
                WHERE kind = :kind
                  AND pubkey IN (:pubkeys)
                ORDER BY pubkey, created_at DESC, id ASC
                SQL,
            [
                'kind' => KindsEnum::METADATA->value,
                'pubkeys' => $pubkeys,
            ],
            [
                'kind' => \Doctrine\DBAL\ParameterType::INTEGER,
                'pubkeys' => \Doctrine\DBAL\ArrayParameterType::STRING,
            ],
        )->fetchFirstColumn();

        if ($ids === []) {
            return [];
        }

        /** @var Event[] $events */
        $events = $this->createQueryBuilder('e')
            ->where('e.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();

        $metadataByPubkey = [];
        foreach ($events as $event) {
            $metadataByPubkey[$event->getPubkey()] = $event;
        }

        return $metadataByPubkey;
    }


    /**
     * Find latest profile event for a pubkey (metadata or relay list).
     *
     * Generic method that can fetch any profile-related kind.
     * Uses composite index (pubkey, kind, created_at DESC) for efficient lookup.
     *
     * @param string $pubkeyHex Hex pubkey
     * @param int $kind Event kind (0 for metadata, 10002 for relay list, etc.)
     * @return Event|null Latest event of specified kind or null if not found
     */
    public function findLatestByPubkeyAndKind(string $pubkeyHex, int $kind): ?Event
    {
        return $this->createQueryBuilder('e')
            ->where('e.pubkey = :pubkey')
            ->andWhere('e.kind = :kind')
            ->setParameter('pubkey', $pubkeyHex)
            ->setParameter('kind', $kind)
            ->orderBy('e.created_at', \SortDirection::Descending)
            ->addOrderBy('e.id', \SortDirection::Ascending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Find all events of a given kind authored by a pubkey.
     *
     * For parameterized replaceable events (kinds 30000–39999), only the latest
     * event per d_tag is returned (deduplication by d_tag, newest wins).
     *
     * @param string $pubkeyHex Hex pubkey
     * @param int    $kind      Event kind
     * @param int    $limit     Maximum number of results
     * @return Event[]
     */
    public function findAllByPubkeyAndKind(string $pubkeyHex, int $kind, int $limit = 100): array
    {
        $events = $this->createQueryBuilder('e')
            ->where('e.pubkey = :pubkey')
            ->andWhere('e.kind = :kind')
            ->setParameter('pubkey', $pubkeyHex)
            ->setParameter('kind', $kind)
            ->orderBy('e.created_at', \SortDirection::Descending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        // For parameterized replaceable events, deduplicate by d_tag (latest wins)
        if ($kind >= 30000 && $kind <= 39999) {
            $seen = [];
            $unique = [];
            foreach ($events as $event) {
                $dTag = $event->getDTag() ?? '';
                if (!isset($seen[$dTag])) {
                    $seen[$dTag] = true;
                    $unique[] = $event;
                }
            }
            return $unique;
        }

        return $events;
    }

    /**
     * Find all profile events for a pubkey (metadata and relay list).
     *
     * Returns both kind:0 and kind:10002 events for comprehensive profile data.
     * Uses composite index (pubkey, kind, created_at DESC) for efficient lookup.
     *
     * @param string $pubkeyHex Hex pubkey
     * @return Event[] Array of profile events (kind:0 and kind:10002)
     */
    public function findProfileEventsByPubkey(string $pubkeyHex): array
    {
        return $this->createQueryBuilder('e')
            ->where('e.pubkey = :pubkey')
            ->andWhere($this->createQueryBuilder('e')->expr()->in('e.kind', ':kinds'))
            ->setParameter('pubkey', $pubkeyHex)
            ->setParameter('kinds', [0, 10002])
            ->orderBy('e.kind', \SortDirection::Ascending)
            ->addOrderBy('e.created_at', \SortDirection::Descending)
            ->getQuery()
            ->getResult();
    }

    /**
     * Find events that reference an article/event coordinate.
     *
     * Direct root references are limited to text notes (legacy kind-1 replies),
     * comments, zap receipts, and reactions so unrelated article-tagged events
     * (highlights, reposts, ...) do not leak into the social list. The
     * recursive branch preserves the existing threaded kind-1111 comment
     * behavior.
     *
     * @param string $coordinate Article coordinate (kind:pubkey:identifier) or 64-char event id
     * @param int|null $since Optional timestamp to fetch only newer references
     * @param int $limit Maximum number of referenced events to return
     * @return Event[] Array of referenced events, ordered by created_at DESC
     */
    public function findCommentsByCoordinate(string $coordinate, ?int $since = null, int $limit = 500, ?int $timeoutMs = null): array
    {
        $conn = $this->getEntityManager()->getConnection();

        $isCoordinate = str_contains($coordinate, ':');
        $rootPairs = $isCoordinate
            ? [['A', $coordinate], ['a', $coordinate]]
            : [['E', $coordinate], ['e', $coordinate]];
        $params = [];
        $rootCondition = $this->buildTagContainmentOrCondition('e.tags', $rootPairs, $params);

        // Only comments can have descendants. Zaps, legacy notes and reactions are leaves.
        // Include the tag name in each GIN probe to narrow candidates. JSONB
        // containment ignores array positions, so still verify the exact pair.
        $sql = "WITH RECURSIVE tree (id, kind) AS (
                    SELECT e.id, e.kind
                    FROM event e
                    WHERE e.kind IN (:noteKind, :commentKind, :zapKind, :reactionKind)
                      AND {$rootCondition}

                    UNION

                    SELECT child.id, child.kind
                    FROM tree
                    JOIN event child
                      ON child.kind IN (:commentKind, :zapKind)
                     AND (child.tags @> jsonb_build_array(jsonb_build_array('E', tree.id))
                       OR child.tags @> jsonb_build_array(jsonb_build_array('e', tree.id)))
                     AND EXISTS (
                         SELECT 1 FROM jsonb_array_elements(child.tags) AS tag
                         WHERE tag->>0 IN ('E', 'e') AND tag->>1 = tree.id
                     )
                    WHERE tree.kind = :commentKind
                )
                SELECT e.* FROM tree JOIN event e ON e.id = tree.id";

        if ($since !== null && $since > 0) {
            $sql .= " WHERE e.created_at > :since";
            $params['since'] = $since;
        }

        $sql .= " ORDER BY e.created_at DESC LIMIT :limit";
        $params['limit'] = $limit;
        $params['noteKind'] = KindsEnum::TEXT_NOTE->value;
        $params['commentKind'] = KindsEnum::COMMENTS->value;
        $params['zapKind'] = KindsEnum::ZAP_RECEIPT->value;
        $params['reactionKind'] = KindsEnum::REACTION->value;

        $read = static fn () => $conn->executeQuery($sql, $params)->fetchAllAssociative();
        if ($timeoutMs !== null && $conn->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            if ($timeoutMs < 1) {
                throw new \InvalidArgumentException('Discussion query timeout must be positive.');
            }
            $results = $conn->transactional(static function ($connection) use ($read, $timeoutMs): array {
                $previous = $connection->fetchOne('SHOW statement_timeout');
                $connection->executeQuery("SELECT set_config('statement_timeout', :timeout, true)", ['timeout' => $timeoutMs . 'ms']);
                $rows = $read();
                $connection->executeQuery("SELECT set_config('statement_timeout', :timeout, true)", ['timeout' => $previous]);

                return $rows;
            });
        } else {
            $results = $read();
        }

        return array_map(fn($row) => $this->mapRowToEvent($row), $results);
    }

    /**
     * Get the latest comment timestamp for an article coordinate.
     * Used for incremental fetching with "since" parameter.
     *
     * @param string $coordinate Article coordinate (kind:pubkey:identifier)
     * @return int|null Latest comment timestamp or null if no comments exist
     */
    public function findLatestCommentTimestamp(string $coordinate): ?int
    {
        $conn = $this->getEntityManager()->getConnection();

        $isCoordinate = str_contains($coordinate, ':');
        $pairs = $isCoordinate
            ? [['A', $coordinate], ['a', $coordinate]]
            : [['E', $coordinate], ['e', $coordinate]];

        $params = [];
        $refCondition = $this->buildTagContainmentOrCondition('e.tags', $pairs, $params);

        $sql = "SELECT e.created_at FROM event e
                WHERE e.kind IN (1111, 9735)
                AND {$refCondition}
                ORDER BY e.created_at DESC
                LIMIT 1";

        $result = $conn->executeQuery($sql, $params)->fetchAssociative();

        return $result ? (int)$result['created_at'] : null;
    }

    /**
     * Count comments for an article coordinate (excluding zap receipts).
     *
     * @param string $coordinate Article coordinate (kind:pubkey:identifier)
     * @return int Number of comments
     */
    public function countCommentsByCoordinate(string $coordinate): int
    {
        $conn = $this->getEntityManager()->getConnection();

        $isCoordinate = str_contains($coordinate, ':');
        $pairs = $isCoordinate
            ? [['A', $coordinate], ['a', $coordinate]]
            : [['E', $coordinate], ['e', $coordinate]];

        $params = [];
        $refCondition = $this->buildTagContainmentOrCondition('e.tags', $pairs, $params);

        $sql = "SELECT COUNT(e.id) FROM event e
                WHERE e.kind = 1111
                AND {$refCondition}";

        return (int)$conn->executeQuery($sql, $params)->fetchOne();
    }

    /**
     * Find distinct kind:30023 article coordinates that have received a kind:1111
     * comment since the given Unix timestamp.
     *
     * Returns an array keyed by coordinate ("30023:<pubkey>:<d-tag>") with the
     * latest comment Unix timestamp as value, ordered by latest_comment_at DESC.
     *
     * @param  int $since   Unix timestamp lower bound (exclusive)
     * @param  int $limit   Maximum number of distinct coordinates to return
     * @return array<string, int>  Map of coordinate → latest_comment_at
     */
    public function findRecentlyCommentedLongformCoordinates(int $since, int $limit = 100): array
    {
        $conn = $this->getEntityManager()->getConnection();

        $sql = "SELECT elm->>1 AS coordinate, MAX(e.created_at) AS latest_comment_at
                FROM event e,
                     jsonb_array_elements(e.tags) AS elm
                WHERE e.kind = 1111
                  AND e.created_at > :since
                  AND (elm->>0 = 'a' OR elm->>0 = 'A')
                  AND elm->>1 LIKE '30023:%'
                GROUP BY elm->>1
                ORDER BY latest_comment_at DESC
                LIMIT :limit";

        $rows = $conn->executeQuery($sql, ['since' => $since, 'limit' => $limit])->fetchAllAssociative();

        $result = [];
        foreach ($rows as $row) {
            $result[$row['coordinate']] = (int) $row['latest_comment_at'];
        }

        return $result;
    }

    /**
     * Query events using a NIP-A7 spell filter structure.
     *
     * @param array $filter ['kinds' => int[], 'authors' => string[], '#t' => string[], 'since' => int, 'until' => int, 'limit' => int]
     * @return Event[]
     */
    public function findByFilter(array $filter): array
    {
        // Built as native SQL so we can use PostgreSQL's jsonb containment
        // operator `@>` for tag predicates. That operator uses the
        // GIN(jsonb_path_ops) index on event.tags, unlike
        // jsonb_array_elements()+tag->>0 which has no DQL equivalent and
        // degrades to a sequential scan.
        $conn = $this->getEntityManager()->getConnection();

        $where = [];
        $params = [];
        $types = [];

        if (isset($filter['kinds']) && is_array($filter['kinds']) && $filter['kinds'] !== []) {
            $where[] = 'e.kind IN (:kinds)';
            $params['kinds'] = array_map('intval', array_values($filter['kinds']));
            $types['kinds'] = \Doctrine\DBAL\ArrayParameterType::INTEGER;
        }
        if (isset($filter['authors']) && is_array($filter['authors']) && $filter['authors'] !== []) {
            $where[] = 'e.pubkey IN (:authors)';
            $params['authors'] = array_values($filter['authors']);
            $types['authors'] = \Doctrine\DBAL\ArrayParameterType::STRING;
        }
        if (isset($filter['ids']) && is_array($filter['ids']) && $filter['ids'] !== []) {
            $where[] = 'e.id IN (:ids)';
            $params['ids'] = array_values($filter['ids']);
            $types['ids'] = \Doctrine\DBAL\ArrayParameterType::STRING;
        }
        if (isset($filter['since'])) {
            $where[] = 'e.created_at >= :since';
            $params['since'] = (int) $filter['since'];
        }
        if (isset($filter['until'])) {
            $where[] = 'e.created_at <= :until';
            $params['until'] = (int) $filter['until'];
        }

        // Tag filters (#t, #p, #e, etc.)
        // For each tag name with N values, OR the containment predicates
        // together (Nostr filter semantics: any value matches).
        $tagIdx = 0;
        foreach ($filter as $key => $values) {
            if (!is_string($key) || !str_starts_with($key, '#') || !is_array($values) || $values === []) {
                continue;
            }
            $tagName = substr($key, 1);
            $orParts = [];
            foreach ($values as $val) {
                $p = 'tag_' . $tagIdx;
                $orParts[] = 'e.tags @> CAST(:' . $p . ' AS jsonb)';
                $params[$p] = json_encode(
                    [[$tagName, (string) $val]],
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                );
                $tagIdx++;
            }
            if ($orParts !== []) {
                $where[] = '(' . implode(' OR ', $orParts) . ')';
            }
        }

        $sql = 'SELECT * FROM event e';
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY e.created_at DESC';

        $limit = isset($filter['limit']) ? max(1, (int) $filter['limit']) : 500;
        $sql .= ' LIMIT :limit';
        $params['limit'] = $limit;

        $rows = $conn->executeQuery($sql, $params, $types)->fetchAllAssociative();
        return array_map(fn(array $row) => $this->mapRowToEvent($row), $rows);
    }

    /**
     * Count events of specified kinds that reference a given event.
     * Used by the CountNormalizer for engagement scoring.
     *
     * Checks both e-tag (by event ID) and a-tag (by coordinate for replaceable events).
     */
    public function countReferencingEvents(string $eventId, ?string $coordinate, array $kinds): int
    {
        $conn = $this->getEntityManager()->getConnection();

        $sql = "SELECT COUNT(e.id) FROM event e WHERE e.kind IN (";
        $params = [];
        $kindPlaceholders = [];
        foreach ($kinds as $i => $kind) {
            $kindPlaceholders[] = ':kind_' . $i;
            $params['kind_' . $i] = $kind;
        }
        $sql .= implode(', ', $kindPlaceholders) . ')';

        $refConditions = "EXISTS (SELECT 1 FROM jsonb_array_elements(e.tags) AS tag WHERE tag->>0 = 'e' AND tag->>1 = :eventId)";
        $params['eventId'] = $eventId;

        if ($coordinate !== null) {
            $refConditions .= " OR EXISTS (SELECT 1 FROM jsonb_array_elements(e.tags) AS tag WHERE tag->>0 = 'a' AND tag->>1 = :coordinate)";
            $params['coordinate'] = $coordinate;
        }

        $sql .= " AND ({$refConditions})";

        return (int) $conn->executeQuery($sql, $params)->fetchOne();
    }

    /**
     * Find events of specified kinds that have a tag matching (name, value).
     *
     * Used by NIP-GX traversal operators to locate children of a given event
     * (e.g. kind:1 replies referencing an event id via `e`, kind:1111 comments
     * referencing an addressable coordinate via `a`, or kind:30040 indices
     * including an event via `a`).
     *
     * @param string $tagName The first element of the tag to match (e.g. "e", "a")
     * @param string $tagValue The second element of the tag to match (event id or coordinate)
     * @param int[] $kinds Event kinds to restrict the search to; empty means any kind
     * @param int $limit Maximum number of events to return
     * @param bool $newestFirst Prefer recent candidates before applying the limit.
     * @return Event[]
     */
    public function findReferencingEvents(string $tagName, string $tagValue, array $kinds = [], int $limit = 200, bool $newestFirst = false): array
    {
        $conn = $this->getEntityManager()->getConnection();

        // Use the GIN index on event.tags (jsonb_path_ops) via the containment
        // operator `@>`. The equivalent jsonb_array_elements + tag->>0 / tag->>1
        // predicate does NOT use the GIN index and degrades to a sequential
        // scan on large event tables.
        $jsonTag = json_encode([[$tagName, $tagValue]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $sql = 'SELECT * FROM event e WHERE e.tags @> CAST(:jsonTag AS jsonb)';
        $params = ['jsonTag' => $jsonTag];

        if (!empty($kinds)) {
            $placeholders = [];
            foreach (array_values($kinds) as $i => $kind) {
                $placeholders[] = ':kind_' . $i;
                $params['kind_' . $i] = (int) $kind;
            }
            $sql .= ' AND e.kind IN (' . implode(', ', $placeholders) . ')';
        }

        $sql .= $newestFirst
            ? ' ORDER BY e.created_at DESC, e.id ASC LIMIT :limit'
            : ' ORDER BY e.created_at ASC LIMIT :limit';
        $params['limit'] = max(1, $limit);

        $results = $conn->executeQuery($sql, $params)->fetchAllAssociative();
        return array_map(fn($row) => $this->mapRowToEvent($row), $results);
    }

    /**
     * Batch variant of {@see findReferencingEvents}: returns all events of the
     * given kinds that reference ANY of the supplied tag values.
     *
     * Used by the NIP-GX traversal operators to replace N per-item queries
     * with a single OR'd containment query (e.g. find all kind:1111 comments
     * whose `a` tag matches one of 500 coordinates in a single SQL call).
     *
     * Each containment predicate `tags @> '[[name,value]]'::jsonb` uses the
     * GIN(jsonb_path_ops) index independently, so the planner can combine
     * them via bitmap OR.
     *
     * @param string   $tagName   First element of the tag to match.
     * @param string[] $tagValues Second-element values to match (deduplicated by caller).
     * @param int[]    $kinds     Restrict to these kinds; empty = any.
     * @param int      $limit     Global row cap.
     * @return Event[]            Flat list; caller groups by tag value if needed.
     */
    public function findReferencingEventsBatch(string $tagName, array $tagValues, array $kinds = [], int $limit = 1000): array
    {
        if (empty($tagValues)) {
            return [];
        }

        $conn = $this->getEntityManager()->getConnection();

        $orParts = [];
        $params = [];
        foreach (array_values(array_unique($tagValues)) as $i => $value) {
            $p = 'tag_' . $i;
            $orParts[] = 'e.tags @> CAST(:' . $p . ' AS jsonb)';
            $params[$p] = json_encode([[$tagName, (string) $value]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        $sql = 'SELECT * FROM event e WHERE (' . implode(' OR ', $orParts) . ')';

        if (!empty($kinds)) {
            $placeholders = [];
            foreach (array_values($kinds) as $i => $kind) {
                $placeholders[] = ':kind_' . $i;
                $params['kind_' . $i] = (int) $kind;
            }
            $sql .= ' AND e.kind IN (' . implode(', ', $placeholders) . ')';
        }

        $sql .= ' ORDER BY e.created_at ASC LIMIT :limit';
        $params['limit'] = max(1, $limit);

        $results = $conn->executeQuery($sql, $params)->fetchAllAssociative();
        return array_map(fn($row) => $this->mapRowToEvent($row), $results);
    }

}
