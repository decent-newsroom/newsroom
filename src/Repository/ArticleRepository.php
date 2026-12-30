<?php

namespace App\Repository;

use App\Dto\SearchFilters;
use App\Entity\Article;
use App\Entity\Event;
use App\Enum\KindsEnum;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;
use Elastica\Processor\Sort;

class ArticleRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Article::class);
    }

    /**
     * Load only the fields needed for exact Article access decisions.
     *
     * In particular, this workspace read must not hydrate processed HTML or
     * Article body content just to check the existing membership entitlement.
     * The returned transient Article is an access-policy input, not a complete
     * Article projection for rendering or persistence.
     */
    public function findWorkspaceEntitlementByEventId(string $eventId): ?Article
    {
        if (preg_match('/^[0-9a-f]{64}$/iD', $eventId) !== 1) {
            return null;
        }
        $row = $this->getEntityManager()->getConnection()->executeQuery(
            'SELECT event_id, pubkey, slug, kind, created_at, raw, essayist_exclusive
             FROM article
             WHERE lower(event_id) = :event_id AND kind = :kind
             ORDER BY id ASC
             LIMIT 1',
            [
                'event_id' => strtolower($eventId),
                'kind' => KindsEnum::LONGFORM->value,
            ],
        )->fetchAssociative();

        return $row === false ? null : $this->hydrateWorkspaceArticle($row);
    }

    /**
     * Read one page of Article identities, including articles imported without
     * a matching Event row. The same selection handles exact revisions and
     * coordinate winners. Only raw tag metadata crosses the database boundary.
     *
     * @param array<string, array{pubkey: string, slug: string, eventId: ?string}> $targets
     * @return array<string, Article>
     */
    public function findWorkspaceArticleMetadata(array $targets): array
    {
        if ($targets === []) {
            return [];
        }
        if (count($targets) > 50) {
            throw new \InvalidArgumentException('Article metadata lookup is limited to one page.');
        }

        $values = [];
        $parameters = [];
        foreach ($targets as $key => $target) {
            $values[] = '(?, ?, ?, CAST(? AS text))';
            array_push($parameters, $key, $target['pubkey'], $target['slug'], $target['eventId']);
        }
        $sql = sprintf(<<<'SQL'
            SELECT requested.target_key, selected.*
            FROM (VALUES %s) AS requested(target_key, pubkey, slug, event_id)
            CROSS JOIN LATERAL (
                SELECT a.event_id, a.pubkey, a.slug, a.kind, a.created_at, a.essayist_exclusive,
                       json_build_object('tags', a.raw->'tags') AS raw
                FROM article a
                WHERE a.kind = 30023 AND a.pubkey = requested.pubkey AND a.slug = requested.slug
                  AND (requested.event_id IS NULL OR lower(a.event_id) = requested.event_id)
                ORDER BY a.created_at DESC NULLS LAST, a.event_id ASC, a.id ASC
                LIMIT 1
            ) selected
            SQL, implode(', ', $values));

        $articles = [];
        foreach ($this->getEntityManager()->getConnection()->executeQuery($sql, $parameters)->iterateAssociative() as $row) {
            $article = $this->hydrateWorkspaceArticle($row);
            if ($article !== null) {
                $articles[$row['target_key']] = $article;
            }
        }

        return $articles;
    }

    private function hydrateWorkspaceArticle(array $row): ?Article
    {
        if (!is_string($row['event_id'] ?? null)
            || !is_string($row['pubkey'] ?? null)
            || !is_string($row['slug'] ?? null)
            || !is_numeric($row['kind'] ?? null)
            || !is_string($row['created_at'] ?? null)) {
            return null;
        }
        try {
            $raw = is_array($row['raw'] ?? null)
                ? $row['raw']
                : json_decode((string) ($row['raw'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($raw)) {
                return null;
            }
            $createdAt = new \DateTimeImmutable($row['created_at']);
        } catch (\Throwable) {
            return null;
        }

        $article = new Article();
        $article->setEventId(strtolower($row['event_id']));
        $article->setPubkey(strtolower($row['pubkey']));
        $article->setSlug($row['slug']);
        $article->setKind((int) $row['kind']);
        $article->setCreatedAt($createdAt);
        $article->setRaw($raw);
        // PostgreSQL drivers may return booleans as "t"/"f" strings; an
        // unknown representation is treated as exclusive (fail closed).
        $article->setEssayistExclusive(!in_array(
            $row['essayist_exclusive'] ?? null,
            [false, 0, '0', 'f', 'false'],
            true,
        ));

        return $article;
    }

    /**
     * Load every exact-ID projection that a local preview could select.
     *
     * @param list<string> $eventIds
     * @return array<string, list<Article>> Exact event ID to projections
     */
    public function findHighlightSourcesByEventIds(array $eventIds): array
    {
        if (count($eventIds) > 128) {
            throw new \InvalidArgumentException('Highlight source lookup is limited to 128 event IDs.');
        }
        $eventIds = array_values(array_unique(array_filter(
            $eventIds,
            static fn (string $id): bool => preg_match('/^[0-9a-f]{64}$/iD', $id) === 1,
        )));
        if ($eventIds === []) {
            return [];
        }

        $articles = $this->createQueryBuilder('a')
            ->where('a.eventId IN (:eventIds)')
            ->setParameter('eventIds', $eventIds)
            ->orderBy('a.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        $result = [];
        foreach ($articles as $article) {
            $id = (string) $article->getEventId();
            $result[$id][] = $article;
        }

        return $result;
    }

    /**
     * Return the newest revision of each slug for one author and event kind.
     *
     * The DISTINCT ON query keeps revision collapsing in PostgreSQL instead of
     * hydrating every historical revision and reducing the result in PHP.
     *
     * @return Article[]
     */
    public function findLatestRevisionsByAuthorAndKind(string $pubkey, KindsEnum $kind): array
    {
        $connection = $this->getEntityManager()->getConnection();
        $ids = $connection->fetchFirstColumn(
            <<<'SQL'
                SELECT latest.id
                FROM (
                    SELECT DISTINCT ON (slug) id, slug, created_at
                    FROM article
                    WHERE pubkey = :pubkey
                      AND kind = :kind
                      AND slug IS NOT NULL
                    ORDER BY slug, created_at DESC
                ) latest
                ORDER BY latest.created_at DESC
                SQL,
            [
                'pubkey' => $pubkey,
                'kind' => $kind->value,
            ],
            [
                'pubkey' => ParameterType::STRING,
                'kind' => ParameterType::INTEGER,
            ],
        );

        if ($ids === []) {
            return [];
        }

        return $this->createQueryBuilder('a')
            ->where('a.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->orderBy('a.createdAt', \SortDirection::Descending)
            ->getQuery()
            ->getResult();
    }

    /**
     * Find latest articles, grouped by slug (one per slug), excluding muted pubkeys
     *
     * @param int $limit
     * @param array<string> $excludedPubkeys
     * @param bool $includeEssayistExclusive When false (default) drops rows flagged
     *        as Essayist-exclusive so anonymous / non-member listings never leak them.
     * @return Article[]
     */
    public function findLatestArticles(int $limit = 50, array $excludedPubkeys = [], bool $includeEssayistExclusive = false): array
    {
        return $this->queryLatestArticles($limit, $excludedPubkeys, $includeEssayistExclusive, false);
    }

    /**
     * Recent feed candidates whose author already has a persisted kind-0 event.
     * The EXISTS predicate runs before the row limit so missing profiles cannot
     * consume the candidate budget.
     *
     * @param string[] $excludedPubkeys
     * @return Article[]
     */
    public function findLatestForRecentFeed(int $limit = 50, array $excludedPubkeys = []): array
    {
        return $this->queryLatestArticles($limit, $excludedPubkeys, false, true);
    }

    /** @return Article[] */
    private function queryLatestArticles(int $limit, array $excludedPubkeys, bool $includeEssayistExclusive, bool $requirePersistedMetadata): array
    {
        $qb = $this->createQueryBuilder('a');

        $qb->where('a.publishedAt IS NOT NULL')
            ->andWhere('a.slug IS NOT NULL')
            ->andWhere("a.slug != ''")
            ->andWhere('a.title IS NOT NULL')
            ->andWhere("a.title != ''")
            ->andWhere('a.kind != :draftKind')
            ->setParameter('draftKind', KindsEnum::LONGFORM_DRAFT)
            ->andWhere($qb->expr()->notLike('a.slug', ':slugPattern'))
            ->setParameter('slugPattern', '%/%')
            // Only fresh releases: filter out revisions where published_at differs from created_at
            ->andWhere('a.publishedAt = a.createdAt')
            ->orderBy('a.createdAt', \SortDirection::Descending)
            ->setMaxResults($limit * 2); // Get more initially, will dedupe by slug

        if (!$includeEssayistExclusive) {
            $qb->andWhere('a.essayistExclusive = false');
        }

        if ($requirePersistedMetadata) {
            $metadataQuery = $this->getEntityManager()->createQueryBuilder()
                ->select('metadata.id')
                ->from(Event::class, 'metadata')
                ->where('metadata.pubkey = a.pubkey')
                ->andWhere('metadata.kind = :metadataKind');
            $qb->andWhere($qb->expr()->exists($metadataQuery->getDQL()))
                ->setParameter('metadataKind', KindsEnum::METADATA->value);
        }

        if (!empty($excludedPubkeys)) {
            $qb->andWhere($qb->expr()->notIn('a.pubkey', ':excludedPubkeys'))
                ->setParameter('excludedPubkeys', $excludedPubkeys);
        }

        /** @var Article[] $allArticles */
        $allArticles = $qb->getQuery()->getResult();

        // Group by slug and keep the most recent version of each
        $slugMap = [];
        foreach ($allArticles as $article) {
            $key = $requirePersistedMetadata
                ? $article->getPubkey() . ':' . $article->getSlug()
                : $article->getSlug();
            if (!isset($slugMap[$key]) || $article->getCreatedAt() > $slugMap[$key]->getCreatedAt()) {
                $slugMap[$key] = $article;
            }
        }

        // Sort by createdAt DESC and limit
        usort($slugMap, function($a, $b) {
            return $b->getCreatedAt() <=> $a->getCreatedAt();
        });

        return array_slice(array_values($slugMap), 0, $limit);
    }

    /**
     * Search articles by query string using database full-text search
     *
     * @param string $query
     * @param int $limit
     * @param int $offset
     * @return Article[]
     */
    public function searchByQuery(string $query, int $limit = 12, int $offset = 0, bool $includeEssayistExclusive = false): array
    {
        $qb = $this->createQueryBuilder('a');

        // Use LIKE for basic text search (works with PostgreSQL and MySQL)
        // For better performance, consider using PostgreSQL full-text search or MySQL FULLTEXT indexes
        $searchTerm = '%' . $query . '%';

        $qb->where(
            $qb->expr()->orX(
                $qb->expr()->like('a.title', ':search'),
                $qb->expr()->like('a.content', ':search'),
                $qb->expr()->like('a.summary', ':search')
            )
        )
        ->andWhere($qb->expr()->notLike('a.slug', ':slugPattern'))
        ->setParameter('search', $searchTerm)
        ->setParameter('slugPattern', '%/%')
        ->orderBy('a.createdAt', \SortDirection::Descending)
        ->setFirstResult($offset)
        ->setMaxResults($limit);

        if (!$includeEssayistExclusive) {
            $qb->andWhere('a.essayistExclusive = false');
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Find articles by full coordinate tuples (kind:pubkey:slug).
     *
     * Used by the magazine category page, which references articles by full
     * NIP-01 replaceable-event coordinates in its `a` tags. Slug-only lookup
     * collides across authors and kinds, so we match on all three components
     * and return the most recent revision per coordinate.
     *
     * @param array<array{kind:int,pubkey:string,slug:string}> $coordinates
     * @return Article[] keyed by "kind:pubkey:slug"
     */
    public function findByCoordinates(array $coordinates): array
    {
        if (empty($coordinates)) {
            return [];
        }

        $qb = $this->createQueryBuilder('a');
        $orX = $qb->expr()->orX();
        foreach ($coordinates as $i => $c) {
            $orX->add(sprintf('(a.kind = :k%1$d AND a.pubkey = :p%1$d AND a.slug = :s%1$d)', $i));
            $qb->setParameter('k' . $i, (int) $c['kind']);
            $qb->setParameter('p' . $i, $c['pubkey']);
            $qb->setParameter('s' . $i, $c['slug']);
        }
        $qb->where($orX)
            ->orderBy('a.createdAt', \SortDirection::Descending)
            ->addOrderBy('a.eventId', \SortDirection::Ascending);

        /** @var Article[] $results */
        $results = $qb->getQuery()->getResult();

        // Keep newest revision per coordinate key
        $map = [];
        foreach ($results as $article) {
            $key = $article->getKind()?->value . ':' . $article->getPubkey() . ':' . $article->getSlug();
            if (!isset($map[$key]) || $article->getCreatedAt() > $map[$key]->getCreatedAt()) {
                $map[$key] = $article;
            }
        }

        return $map;
    }

    /**
     * Find articles by slugs
     *
     * @param array $slugs
     * @param int $limit
     * @return Article[]
     */
    public function findBySlugs(array $slugs, int $limit = 200): array
    {
        if (empty($slugs)) {
            return [];
        }

        $qb = $this->createQueryBuilder('a');

        $qb->where($qb->expr()->in('a.slug', ':slugs'))
            ->setParameter('slugs', $slugs)
            ->orderBy('a.createdAt', \SortDirection::Descending)
            ->setMaxResults($limit);

        $results = $qb->getQuery()->getResult();

        // Group by slug and keep the most recent version of each
        $slugMap = [];
        foreach ($results as $article) {
            $slug = $article->getSlug();
            if (!isset($slugMap[$slug]) || $article->getCreatedAt() > $slugMap[$slug]->getCreatedAt()) {
                $slugMap[$slug] = $article;
            }
        }

        return array_values($slugMap);
    }

    /**
     * Find articles by topics
     *
     * @param array $topics
     * @param int $limit
     * @param int $offset
     * @return Article[]
     * @throws Exception|\JsonException
     */
    public function findByTopics(array $topics, int $limit = 12, int $offset = 0, bool $includeEssayistExclusive = false, array $excludedPubkeys = []): array
    {
        if (empty($topics)) {
            return [];
        }

        $conn = $this->getEntityManager()->getConnection();
        $wheres = [];
        $params = [];
        $types  = [];

        foreach ($topics as $i => $t) {
            $key = "needle_$i";
            $wheres[] = "topics::jsonb @> :$key::jsonb";
            $params[$key] = json_encode([$t], JSON_THROW_ON_ERROR);
            $types[$key] = ParameterType::STRING;
        }

        $exclusiveClause = $includeEssayistExclusive ? '' : ' AND essayist_exclusive = FALSE';
        $mutedClause = '';
        if ($excludedPubkeys !== []) {
            $mutedClause = ' AND pubkey NOT IN (:excluded_pubkeys)';
            $params['excluded_pubkeys'] = $excludedPubkeys;
            $types['excluded_pubkeys'] = \Doctrine\DBAL\ArrayParameterType::STRING;
        }

        $sql = 'SELECT DISTINCT id, created_at FROM article WHERE (' . implode(' OR ', $wheres) . ')'
             // Only fresh releases: skip revisions where published_at differs from created_at
             . ' AND (published_at IS NULL OR published_at = created_at)'
             . $exclusiveClause
             . $mutedClause
             . ' ORDER BY created_at DESC';

        if ($limit > 0) {
            $sql .= ' LIMIT ' . (int) $limit;
        }
        if ($offset > 0) {
            $sql .= ' OFFSET ' . (int) $offset;
        }

        $ids = array_column($conn->fetchAllAssociative($sql, $params, $types), 'id');

        if (empty($ids)) {
            return [];
        }

        // Fetch the actual Article entities by ID
        $qb = $this->createQueryBuilder('a');
        $qb->where($qb->expr()->in('a.id', ':ids'))
            ->setParameter('ids', $ids)
            ->orderBy('a.createdAt', \SortDirection::Descending);

        return $qb->getQuery()->getResult();
    }

    /**
     * Find latest articles from a set of authors, deduplicated by coordinate (pubkey+slug).
     *
     * Uses the composite index (pubkey, created_at DESC) for efficient lookup.
     * Fetches extra rows to compensate for deduplication, then trims to $limit.
     *
     * @param string[] $pubkeys Hex pubkeys of followed authors
     * @param int $limit Max articles to return
     * @return Article[]
     */
    public function findLatestByPubkeys(array $pubkeys, int $limit = 50, bool $includeEssayistExclusive = false): array
    {
        if (empty($pubkeys)) {
            return [];
        }

        $qb = $this->createQueryBuilder('a');
        $qb->where($qb->expr()->in('a.pubkey', ':pubkeys'))
            ->setParameter('pubkeys', $pubkeys)
            ->andWhere('a.title IS NOT NULL')
            ->andWhere('a.slug IS NOT NULL')
            ->andWhere('a.kind != :draftKind')
            ->setParameter('draftKind', KindsEnum::LONGFORM_DRAFT)
            // Only fresh releases: skip revisions where published_at differs from created_at
            ->andWhere('a.publishedAt IS NULL OR a.publishedAt = a.createdAt')
            ->orderBy('a.createdAt', \SortDirection::Descending)
            ->setMaxResults($limit * 2); // overfetch for deduplication

        if (!$includeEssayistExclusive) {
            $qb->andWhere('a.essayistExclusive = false');
        }

        /** @var Article[] $articles */
        $articles = $qb->getQuery()->getResult();

        // Deduplicate by coordinate (pubkey:slug) — newest revision wins
        $seen = [];
        $result = [];
        foreach ($articles as $article) {
            $key = $article->getPubkey() . ':' . $article->getSlug();
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $result[] = $article;
            if (count($result) >= $limit) {
                break;
            }
        }

        return $result;
    }

    /**
     * Count distinct articles (by slug) per pubkey, in a single query.
     *
     * @param string[] $pubkeys Hex pubkeys to count articles for
     * @return array<string, int> Map of pubkey => article count
     */
    public function countArticlesByPubkeys(array $pubkeys): array
    {
        if (empty($pubkeys)) {
            return [];
        }

        $conn = $this->getEntityManager()->getConnection();
        $sql = 'SELECT pubkey, COUNT(DISTINCT slug) AS cnt
                FROM article
                WHERE pubkey IN (:pubkeys)
                  AND slug IS NOT NULL
                  AND title IS NOT NULL
                  AND kind != :draftKind
                GROUP BY pubkey';

        $result = $conn->executeQuery($sql, [
            'pubkeys' => $pubkeys,
            'draftKind' => KindsEnum::LONGFORM_DRAFT->value,
        ], [
            'pubkeys' => \Doctrine\DBAL\ArrayParameterType::STRING,
            'draftKind' => ParameterType::INTEGER,
        ]);

        $counts = [];
        foreach ($result->fetchAllAssociative() as $row) {
            $counts[$row['pubkey']] = (int) $row['cnt'];
        }

        return $counts;
    }

    /**
     * Count the total number of distinct articles (by pubkey+slug coordinate)
     * across a set of pubkeys.
     *
     * @param string[] $pubkeys Hex pubkeys
     * @return int Total unique article count
     */
    public function countTotalArticlesForPubkeys(array $pubkeys): int
    {
        if (empty($pubkeys)) {
            return 0;
        }

        $conn = $this->getEntityManager()->getConnection();
        $sql = 'SELECT COUNT(*) AS cnt FROM (
                    SELECT DISTINCT pubkey, slug
                    FROM article
                    WHERE pubkey IN (:pubkeys)
                      AND slug IS NOT NULL
                      AND title IS NOT NULL
                      AND kind != :draftKind
                ) AS unique_articles';

        $result = $conn->executeQuery($sql, [
            'pubkeys' => $pubkeys,
            'draftKind' => KindsEnum::LONGFORM_DRAFT->value,
        ], [
            'pubkeys' => \Doctrine\DBAL\ArrayParameterType::STRING,
            'draftKind' => ParameterType::INTEGER,
        ]);

        return (int) $result->fetchOne();
    }

    /**
     * Count unique longform articles for one author, deduplicated by slug.
     */
    public function countDeduplicatedLongformByPubkey(string $pubkey): int
    {
        if ('' === trim($pubkey)) {
            return 0;
        }

        return (int) $this->createQueryBuilder('a')
            ->select('COUNT(DISTINCT a.slug)')
            ->where('a.pubkey = :pubkey')
            ->andWhere('a.kind = :kind')
            ->andWhere('a.slug IS NOT NULL')
            ->andWhere('a.title IS NOT NULL')
            ->setParameter('pubkey', $pubkey)
            ->setParameter('kind', KindsEnum::LONGFORM)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Find all deduplicated articles for a set of pubkeys, sorted by newest.
     * Uses PostgreSQL DISTINCT ON to keep only the latest revision per coordinate.
     *
     * @param string[] $pubkeys Hex pubkeys
     * @return Article[]
     */
    public function findAllByPubkeysDeduplicated(array $pubkeys): array
    {
        if (empty($pubkeys)) {
            return [];
        }

        $conn = $this->getEntityManager()->getConnection();

        // Use DISTINCT ON (pubkey, slug) to get only the latest revision per article
        $sql = 'SELECT id FROM (
                    SELECT DISTINCT ON (pubkey, slug) id, created_at
                    FROM article
                    WHERE pubkey IN (:pubkeys)
                      AND slug IS NOT NULL
                      AND title IS NOT NULL
                      AND kind != :draftKind
                    ORDER BY pubkey, slug, created_at DESC
                ) AS deduped
                ORDER BY created_at DESC';

        $result = $conn->executeQuery($sql, [
            'pubkeys' => $pubkeys,
            'draftKind' => KindsEnum::LONGFORM_DRAFT->value,
        ], [
            'pubkeys' => \Doctrine\DBAL\ArrayParameterType::STRING,
            'draftKind' => ParameterType::INTEGER,
        ]);

        $ids = array_column($result->fetchAllAssociative(), 'id');

        if (empty($ids)) {
            return [];
        }

        // Fetch Article entities by IDs, preserving the order
        $qb = $this->createQueryBuilder('a');
        $qb->where($qb->expr()->in('a.id', ':ids'))
            ->setParameter('ids', $ids)
            ->orderBy('a.createdAt', \SortDirection::Descending);

        return $qb->getQuery()->getResult();
    }

    /**
     * Find articles by pubkey (author)
     *
     * @param string $pubkey
     * @param int $limit
     * @param int $offset
     * @return Article[]
     */
    public function findByPubkey(string $pubkey, int $limit = 12, int $offset = 0, bool $includeEssayistExclusive = false): array
    {
        $qb = $this->createQueryBuilder('a');

        $qb->where('a.pubkey = :pubkey')
            // ->andWhere($qb->expr()->notLike('a.slug', ':slugPattern'))
            ->setParameter('pubkey', $pubkey)
            // ->setParameter('slugPattern', '%/%')
            ->orderBy('a.createdAt', \SortDirection::Descending)
            ->setFirstResult($offset)
            ->setMaxResults($limit);

        if (!$includeEssayistExclusive) {
            $qb->andWhere('a.essayistExclusive = false');
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Find every revision (Article row) for a given coordinate (pubkey, kind, slug).
     * Used to enforce NIP-01 replaceable-event ordering before persisting a new
     * revision so we never accumulate duplicate rows for the same (author, kind, d-tag).
     *
     * Result is ordered newest-first per NIP-01 tie-break (createdAt DESC, then
     * eventId ASC — lower lexicographic event id wins on equal createdAt).
     *
     * @return Article[]
     */
    public function findAllRevisionsByCoordinate(string $pubkey, KindsEnum $kind, string $slug): array
    {
        if ($pubkey === '' || $slug === '') {
            return [];
        }

        return $this->createQueryBuilder('a')
            ->where('a.pubkey = :pubkey')
            ->andWhere('a.kind = :kind')
            ->andWhere('a.slug = :slug')
            ->setParameter('pubkey', $pubkey)
            ->setParameter('kind', $kind)
            ->setParameter('slug', $slug)
            ->orderBy('a.createdAt', \SortDirection::Descending)
            ->addOrderBy('a.eventId', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * Get article counts grouped by tags
     *
     * @param array $tags Array of tags to count
     * @return array<string, int> Tag => count mapping
     * @throws Exception|\JsonException
     */
    public function getTagCounts(array $tags, array $excludedPubkeys = []): array
    {
        if (empty($tags)) {
            return [];
        }

        $conn = $this->getEntityManager()->getConnection();
        $counts = [];

        // Normalize tags to lowercase
        $tags = array_map('strtolower', array_map('trim', $tags));
        $tags = array_values(array_unique($tags));

        foreach ($tags as $tag) {
            $sql = "SELECT COUNT(*) FROM article WHERE topics::jsonb @> :needle::jsonb";
            $params = [
                'needle' => json_encode([$tag], JSON_THROW_ON_ERROR)
            ];
            $types = [];
            if ($excludedPubkeys !== []) {
                $sql .= ' AND pubkey NOT IN (:excluded_pubkeys)';
                $params['excluded_pubkeys'] = $excludedPubkeys;
                $types['excluded_pubkeys'] = \Doctrine\DBAL\ArrayParameterType::STRING;
            }
            $count = $conn->fetchOne($sql, $params, $types);
            $counts[$tag] = (int) $count;
        }

        return $counts;
    }

    /**
     * Advanced search with filters: date range, author, tags, kind, sort.
     *
     * @param string $query   Free-text query (may be empty)
     * @param SearchFilters $filters
     * @param int $limit
     * @param int $offset
     * @return Article[]
     */
    public function advancedSearch(string $query, SearchFilters $filters, int $limit = 12, int $offset = 0, bool $includeEssayistExclusive = false): array
    {
        $query = trim($query);
        $qb = $this->createQueryBuilder('a');

        // Exclude slashes in slug
        $qb->andWhere($qb->expr()->notLike('a.slug', ':slugPattern'))
            ->setParameter('slugPattern', '%/%');

        if (!$includeEssayistExclusive) {
            $qb->andWhere('a.essayistExclusive = false');
        }

        // Text query (LIKE fallback)
        if ($query !== '') {
            $searchTerm = '%' . $query . '%';
            $qb->andWhere(
                $qb->expr()->orX(
                    $qb->expr()->like('a.title', ':search'),
                    $qb->expr()->like('a.content', ':search'),
                    $qb->expr()->like('a.summary', ':search')
                )
            )
            ->setParameter('search', $searchTerm);
        }

        // Date from
        if ($filters->dateFrom) {
            $qb->andWhere('a.createdAt >= :dateFrom')
                ->setParameter('dateFrom', new \DateTimeImmutable($filters->dateFrom . ' 00:00:00', new \DateTimeZone('UTC')));
        }

        // Date to (exclusive start of the following day)
        if ($filters->dateTo) {
            $qb->andWhere('a.createdAt < :dateTo')
                ->setParameter('dateTo', (new \DateTimeImmutable($filters->dateTo . ' 00:00:00', new \DateTimeZone('UTC')))->modify('+1 day'));
        }

        // Author (hex pubkey)
        if (!empty($filters->author)) {
            $qb->andWhere('a.pubkey = :pubkey')
                ->setParameter('pubkey', $filters->author);
        }

        // Kind
        if ($filters->kind !== null) {
            $kind = KindsEnum::tryFrom($filters->kind);
            if ($kind !== null) {
                $qb->andWhere('a.kind = :kind')
                    ->setParameter('kind', $kind);
            }
        }

        // Tags — PostgreSQL jsonb containment (requires native SQL)
        $tagsArray = $filters->getTagsArray();
        if (!empty($tagsArray)) {
            return $this->advancedSearchWithTags($query, $filters, $tagsArray, $limit, $offset, $includeEssayistExclusive);
        }

        // Sort
        $sort = match ($filters->sortBy) {
            'oldest' => ['a.createdAt', \SortDirection::Ascending],
            default  => ['a.createdAt', \SortDirection::Descending],
        };
        $qb->orderBy($sort[0], $sort[1]);

        $qb->setFirstResult($offset)->setMaxResults($limit);

        return $qb->getQuery()->getResult();
    }

    /**
     * Advanced search using native SQL for jsonb tag filtering (PostgreSQL).
     */
    private function advancedSearchWithTags(string $query, SearchFilters $filters, array $tags, int $limit, int $offset, bool $includeEssayistExclusive = false): array
    {
        $conn = $this->getEntityManager()->getConnection();

        $wheres = ["slug NOT LIKE '%/%'"];
        $params = [];
        $types = [];

        if (!$includeEssayistExclusive) {
            $wheres[] = 'essayist_exclusive = FALSE';
        }

        // Text query
        if ($query !== '') {
            $wheres[] = "(title ILIKE :search OR content ILIKE :search OR summary ILIKE :search)";
            $params['search'] = '%' . $query . '%';
            $types['search'] = ParameterType::STRING;
        }

        // Date range
        if ($filters->dateFrom) {
            $wheres[] = "created_at >= :dateFrom";
            $params['dateFrom'] = (new \DateTimeImmutable($filters->dateFrom . ' 00:00:00', new \DateTimeZone('UTC')))
                ->format('Y-m-d H:i:s');
            $types['dateFrom'] = ParameterType::STRING;
        }
        if ($filters->dateTo) {
            $wheres[] = "created_at < :dateTo";
            $params['dateTo'] = (new \DateTimeImmutable($filters->dateTo . ' 00:00:00', new \DateTimeZone('UTC')))
                ->modify('+1 day')
                ->format('Y-m-d H:i:s');
            $types['dateTo'] = ParameterType::STRING;
        }

        // Author
        if (!empty($filters->author)) {
            $wheres[] = "pubkey = :pubkey";
            $params['pubkey'] = $filters->author;
            $types['pubkey'] = ParameterType::STRING;
        }

        // Kind
        if ($filters->kind !== null) {
            $wheres[] = "kind = :kind";
            $params['kind'] = $filters->kind;
            $types['kind'] = ParameterType::INTEGER;
        }

        // Tags (jsonb containment)
        foreach ($tags as $i => $tag) {
            $key = "tag_$i";
            $wheres[] = "topics::jsonb @> :$key::jsonb";
            $params[$key] = json_encode([$tag], JSON_THROW_ON_ERROR);
            $types[$key] = ParameterType::STRING;
        }

        // Sort
        $orderBy = match ($filters->sortBy) {
            'oldest' => 'created_at ASC',
            default  => 'created_at DESC',
        };

        $sql = 'SELECT id FROM article WHERE ' . implode(' AND ', $wheres) . ' ORDER BY ' . $orderBy;

        if ($limit > 0) {
            $sql .= ' LIMIT ' . (int)$limit;
        }
        if ($offset > 0) {
            $sql .= ' OFFSET ' . (int)$offset;
        }

        $ids = array_column($conn->fetchAllAssociative($sql, $params, $types), 'id');

        if (empty($ids)) {
            return [];
        }

        $qb = $this->createQueryBuilder('a');
        $qb->where($qb->expr()->in('a.id', ':ids'))
            ->setParameter('ids', $ids)
            ->orderBy('a.createdAt', $filters->sortBy === 'oldest' ? \SortDirection::Ascending : \SortDirection::Descending);

        return $qb->getQuery()->getResult();
    }

    /**
     * Find articles that have comments (kind 1111), ordered by most recent comment.
     *
     * Joins the event table (comment events) against the article table via
     * the 'A' tag coordinate (kind:pubkey:slug). Deduplicates by article
     * coordinate and returns comment counts per article.
     *
     * @param int $limit Maximum articles to return
     * @param string[] $excludedPubkeys Hex pubkeys to exclude (article authors)
     * @param positive-int|null $recentCommentLimit Count only within this many recent comment events when set
     * @return array{articles: Article[], commentCounts: array<string, int>}
     */
    public function findArticlesWithComments(
        int $limit = 50,
        array $excludedPubkeys = [],
        bool $includeEssayistExclusive = false,
        ?int $recentCommentLimit = null,
    ): array
    {
        $conn = $this->getEntityManager()->getConnection();

        $params = ['coord_limit' => $limit * 3]; // overfetch for dedup + exclusion
        $commentSource = 'SELECT id, created_at, tags FROM event WHERE kind = 1111';
        if ($recentCommentLimit !== null) {
            $commentSource .= ' ORDER BY created_at DESC, id LIMIT :comment_limit';
            $params['comment_limit'] = $recentCommentLimit;
        }

        // Step 1: Get article coordinates with comment counts + latest comment time
        $sql = <<<SQL
            SELECT
                atag.coordinate,
                COUNT(*)             AS comment_count,
                MAX(e.created_at)    AS latest_comment_at
            FROM ($commentSource) AS e
            CROSS JOIN LATERAL (
                SELECT tag->>1 AS coordinate
                FROM jsonb_array_elements(e.tags) AS tag
                WHERE tag->>0 = 'A'
                LIMIT 1
            ) AS atag
            WHERE atag.coordinate LIKE '30023:%'
            GROUP BY atag.coordinate
            ORDER BY latest_comment_at DESC, atag.coordinate
            LIMIT :coord_limit
        SQL;

        $coordRows = $conn->executeQuery($sql, $params)->fetchAllAssociative();

        if (empty($coordRows)) {
            return ['articles' => [], 'commentCounts' => []];
        }

        // Step 2: Parse coordinates and look up articles
        $commentCounts = [];
        $articleLookups = []; // pubkey => [slugs]
        $coordOrder = [];     // coordinate => latest_comment_at (for sorting)

        foreach ($coordRows as $row) {
            $coord = $row['coordinate'];
            $parts = explode(':', $coord, 3);
            if (count($parts) !== 3) {
                continue;
            }
            [, $pubkey, $slug] = $parts;

            // Apply exclusion
            if (!empty($excludedPubkeys) && in_array($pubkey, $excludedPubkeys, true)) {
                continue;
            }

            $commentCounts[$coord] = (int) $row['comment_count'];
            $coordOrder[$coord] = (int) $row['latest_comment_at'];
            $articleLookups[$pubkey][] = $slug;
        }

        if (empty($articleLookups)) {
            return ['articles' => [], 'commentCounts' => []];
        }

        // Step 3: Batch-fetch articles by (pubkey, slug) pairs
        $qb = $this->createQueryBuilder('a');
        $orConditions = [];
        $paramIdx = 0;
        foreach ($articleLookups as $pubkey => $slugs) {
            foreach ($slugs as $slug) {
                $pkParam = 'pk_' . $paramIdx;
                $slParam = 'sl_' . $paramIdx;
                $orConditions[] = $qb->expr()->andX(
                    $qb->expr()->eq('a.pubkey', ':' . $pkParam),
                    $qb->expr()->eq('a.slug', ':' . $slParam)
                );
                $qb->setParameter($pkParam, $pubkey);
                $qb->setParameter($slParam, $slug);
                $paramIdx++;
            }
        }

        $qb->where($qb->expr()->orX(...$orConditions))
            ->andWhere('a.title IS NOT NULL')
            ->andWhere('a.slug IS NOT NULL')
            ->andWhere('a.kind != :draftKind')
            ->setParameter('draftKind', KindsEnum::LONGFORM_DRAFT)
            // Only fresh releases: skip revisions where published_at differs from created_at
            ->andWhere('a.publishedAt IS NULL OR a.publishedAt = a.createdAt');

        if (!$includeEssayistExclusive) {
            $qb->andWhere('a.essayistExclusive = false');
        }

        /** @var Article[] $allArticles */
        $allArticles = $qb->getQuery()->getResult();

        // Step 4: Deduplicate by coordinate (pubkey:slug) — keep newest revision
        $articleMap = []; // coordinate => Article
        foreach ($allArticles as $article) {
            $coord = '30023:' . $article->getPubkey() . ':' . $article->getSlug();
            if (!isset($coordOrder[$coord])) {
                continue; // not in our result set
            }
            if (!isset($articleMap[$coord])
                || $article->getCreatedAt() > $articleMap[$coord]->getCreatedAt()) {
                $articleMap[$coord] = $article;
            }
        }

        // Step 5: Sort by latest comment time DESC
        uksort($articleMap, fn(string $a, string $b) => ($coordOrder[$b] ?? 0) <=> ($coordOrder[$a] ?? 0));

        $articles = array_values(array_slice($articleMap, 0, $limit));

        // Filter commentCounts to only the returned articles
        $finalCounts = [];
        foreach ($articles as $article) {
            $coord = '30023:' . $article->getPubkey() . ':' . $article->getSlug();
            $finalCounts[$coord] = $commentCounts[$coord] ?? 0;
        }

        return ['articles' => $articles, 'commentCounts' => $finalCounts];
    }

    /**
     * Search articles with PostgreSQL full-text search (ts_vector)
     * This is an optimized version for PostgreSQL if you have full-text indexes set up
     *
     * @param string $query
     * @param int $limit
     * @param int $offset
     * @return Article[]
     */
    public function searchByQueryPostgreSQL(string $query, int $limit = 12, int $offset = 0): array
    {
        // This requires a tsvector column in your database
        // You can uncomment and use this if you set up PostgreSQL full-text search
        /*
        $conn = $this->getEntityManager()->getConnection();

        $sql = "
            SELECT a.* FROM article a
            WHERE
                to_tsvector('english', COALESCE(a.title, '') || ' ' || COALESCE(a.content, '') || ' ' || COALESCE(a.summary, ''))
                @@ plainto_tsquery('english', :query)
                AND a.slug NOT LIKE '%/%'
            ORDER BY
                ts_rank(to_tsvector('english', COALESCE(a.title, '') || ' ' || COALESCE(a.content, '') || ' ' || COALESCE(a.summary, '')), plainto_tsquery('english', :query)) DESC,
                a.created_at DESC
            LIMIT :limit OFFSET :offset
        ";

        $stmt = $conn->prepare($sql);
        $result = $stmt->executeQuery([
            'query' => $query,
            'limit' => $limit,
            'offset' => $offset
        ]);

        $articles = [];
        foreach ($result->fetchAllAssociative() as $row) {
            $articles[] = $this->find($row['id']);
        }

        return $articles;
        */

        // Fallback to simple search
        return $this->searchByQuery($query, $limit, $offset);
    }

    /**
     * Flip the `essayist_exclusive` flag for every revision of a given
     * coordinate (pubkey + slug). Operates as a single bulk UPDATE — no
     * entities are hydrated, so the call is safe to invoke from CLI tooling
     * even when the article has dozens of historical revisions.
     *
     * @return int Number of article rows updated.
     */
    public function setEssayistExclusiveByCoordinate(string $pubkey, string $slug, bool $exclusive): int
    {
        if ('' === trim($pubkey) || '' === trim($slug)) {
            return 0;
        }

        $conn = $this->getEntityManager()->getConnection();
        return (int) $conn->executeStatement(
            'UPDATE article SET essayist_exclusive = :flag WHERE pubkey = :pubkey AND slug = :slug',
            [
                'flag'   => $exclusive,
                'pubkey' => $pubkey,
                'slug'   => $slug,
            ],
            [
                'flag'   => ParameterType::BOOLEAN,
                'pubkey' => ParameterType::STRING,
                'slug'   => ParameterType::STRING,
            ]
        );
    }
}
