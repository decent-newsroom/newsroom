<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Event;
use App\Enum\KindsEnum;
use App\Repository\ArticleInPublicationRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Result;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Maintains the article_in_publication index and provides reverse-lookup:
 * given an article coordinate, which publications (magazines / reading lists) include it?
 *
 * Index lifecycle
 * ───────────────
 * • Called by GenericEventProjector whenever a kind 30040 event is persisted.
 * • Can be rebuilt in bulk via the `app:rebuild-publication-index` command.
 *
 * Query-time resolution
 * ─────────────────────
 * Fast path: article_in_publication lookup by article coordinate.
 * Fallback: indexed tag lookup for events missing from the projection.
 */
class ArticlePublicationIndexer
{
    public function __construct(
        private readonly ArticleInPublicationRepository $repository,
        private readonly EntityManagerInterface         $em,
        private readonly LoggerInterface                $logger,
    ) {}

    // ──────────────────────────────────────────────────────────────────────
    // Index maintenance
    // ──────────────────────────────────────────────────────────────────────

    /**
     * Process a kind 30040 event and refresh the index for that container.
     *
     * Idempotent: calling it multiple times with the same event is safe.
     */
    public function indexPublicationEvent(Event $event): void
    {
        if ($event->getKind() !== KindsEnum::PUBLICATION_INDEX->value) {
            return;
        }

        $containerPubkey = $event->getPubkey();
        $containerDTag   = $event->getDTag() ?? $event->getSlug();

        if ($containerDTag === null || $containerDTag === '') {
            $this->logger->debug('ArticlePublicationIndexer: skipping event without d-tag', [
                'event_id' => $event->getId(),
            ]);
            return;
        }

        // Collect article coordinates referenced by this event
        $articleCoordinates = [];
        foreach ($event->getTags() as $tag) {
            if (!isset($tag[0], $tag[1]) || $tag[0] !== 'a') {
                continue;
            }
            $coord = (string) $tag[1];
            // Only direct article references (not sub-index 30040 pointers)
            if (str_starts_with($coord, '30023:') || str_starts_with($coord, '30024:')) {
                $articleCoordinates[] = $coord;
            }
        }

        try {
            $this->repository->upsertForContainer(
                $containerPubkey,
                $containerDTag,
                $articleCoordinates,
                $event->getTitle(),
            );

            $this->logger->debug('ArticlePublicationIndexer: indexed container', [
                'pubkey'   => substr($containerPubkey, 0, 8) . '...',
                'd_tag'    => $containerDTag,
                'articles' => count($articleCoordinates),
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('ArticlePublicationIndexer: failed to upsert for container', [
                'pubkey' => substr($containerPubkey, 0, 8) . '...',
                'd_tag'  => $containerDTag,
                'error'  => $e->getMessage(),
            ]);
        }
    }

    // ──────────────────────────────────────────────────────────────────────
    // Query
    // ──────────────────────────────────────────────────────────────────────

    /**
     * Return all publications that contain the given article.
     *
     * Falls back to matching event tags when the publication index has no entry.
     *
     * Each entry in the returned array:
     * [
     *   'magazine_title'    => string|null,
     *   'magazine_slug'     => string,
     *   'magazine_pubkey'   => string,
     *   'category_title'    => string|null,   // null when article is directly in the magazine
     *   'category_slug'     => string|null,
     *   'is_reading_list'   => bool,          // true when the top-level container has type='reading-list'
     * ]
     *
     * @return array<int, array{magazine_title: string|null, magazine_slug: string, magazine_pubkey: string, category_title: string|null, category_slug: string|null, is_reading_list: bool}>
     */
    public function findPublicationsForArticle(string $articlePubkey, string $articleSlug): array
    {
        // Build both possible coordinates: published (30023) and draft (30024)
        $coordinate30023 = "30023:{$articlePubkey}:{$articleSlug}";
        $coordinate30024 = "30024:{$articlePubkey}:{$articleSlug}";

        // ── Fast path: AIP index ──────────────────────────────────────────
        $rows = array_merge(
            $this->repository->findByArticleCoordinate($coordinate30023),
            $this->repository->findByArticleCoordinate($coordinate30024),
        );

        if (!empty($rows)) {
            return $this->resolveFromAipRows($rows);
        }

        return $this->findPublicationsDirect($coordinate30023, $coordinate30024);
    }

    // ──────────────────────────────────────────────────────────────────────
    // Internals
    // ──────────────────────────────────────────────────────────────────────

    /**
     * Resolve AIP rows into the publication display structure.
     *
     * @param  \App\Entity\ArticleInPublication[] $rows
     * @return array<int, array{magazine_title: string|null, magazine_slug: string, magazine_pubkey: string, category_title: string|null, category_slug: string|null, is_reading_list: bool}>
     */
    private function resolveFromAipRows(array $rows): array
    {
        $results = [];

        foreach ($rows as $row) {
            $results[] = $this->resolveContainer(
                $row->getContainerPubkey(),
                $row->getContainerDTag(),
                $row->getContainerTitle(),
            );
        }

        return $this->deduplicateByMagazine($results);
    }

    /**
     * @return array<int, array{magazine_title: string|null, magazine_slug: string, magazine_pubkey: string, category_title: string|null, category_slug: string|null, is_reading_list: bool}>
     */
    private function findPublicationsDirect(string $publishedCoordinate, string $draftCoordinate): array
    {
        $containerRows = $this->findPublicationReferences([$publishedCoordinate, $draftCoordinate])->fetchAllAssociative();
        $results = [];

        foreach ($containerRows as $containerRow) {
            $tags = is_string($containerRow['tags'])
                ? (json_decode($containerRow['tags'], true) ?? [])
                : $containerRow['tags'];

            $containerTitle  = null;
            $containerDTag   = null;
            $containerType   = null;
            foreach ($tags as $tag) {
                if (($tag[0] ?? '') === 'title' && isset($tag[1])) {
                    $containerTitle = (string) $tag[1];
                }
                if (($tag[0] ?? '') === 'd' && isset($tag[1])) {
                    $containerDTag = (string) $tag[1];
                }
                if (($tag[0] ?? '') === 'type' && isset($tag[1])) {
                    $containerType = (string) $tag[1];
                }
            }

            if ($containerDTag === null) {
                continue;
            }

            $results[] = $this->resolveContainer(
                $containerRow['pubkey'],
                $containerDTag,
                $containerTitle,
                $containerType === 'reading-list',
            );
        }

        return $this->deduplicateByMagazine($results);
    }

    /**
     * @return array{magazine_title: string|null, magazine_slug: string, magazine_pubkey: string, category_title: string|null, category_slug: string|null, is_reading_list: bool}
     */
    private function resolveContainer(string $pubkey, string $slug, ?string $title, ?bool $isReadingList = null): array
    {
        $parent = $this->findParentMagazineData("30040:{$pubkey}:{$slug}");
        if ($parent !== null) {
            return [
                'magazine_title'  => $parent['title'],
                'magazine_slug'   => $parent['slug'],
                'magazine_pubkey' => $parent['pubkey'],
                'category_title'  => $title,
                'category_slug'   => $slug,
                'is_reading_list' => false,
            ];
        }

        return [
            'magazine_title'  => $title,
            'magazine_slug'   => $slug,
            'magazine_pubkey' => $pubkey,
            'category_title'  => null,
            'category_slug'   => null,
            'is_reading_list' => $isReadingList ?? ($this->getContainerTypeTag($pubkey, $slug) === 'reading-list'),
        ];
    }

    /** @param non-empty-list<string> $coordinates */
    private function findPublicationReferences(array $coordinates, bool $firstOnly = false): Result
    {
        $params = ['kind' => KindsEnum::PUBLICATION_INDEX->value, 'coordinates' => $coordinates];
        $predicates = [];
        foreach ($coordinates as $index => $value) {
            $parameter = 'tag' . $index;
            $predicates[] = 'e.tags @> CAST(:' . $parameter . ' AS jsonb)';
            $params[$parameter] = json_encode([['a', $value]], JSON_THROW_ON_ERROR);
        }

        // Filter candidates before ordering so a parent miss can use the tag GIN index.
        // Containment ignores array order, so verify the tag positions on the candidates.
        $containment = implode(' OR ', $predicates);
        $sql = "WITH candidates AS MATERIALIZED (
                    SELECT pubkey, tags, created_at
                    FROM event e
                    WHERE kind = :kind AND ({$containment})
                )
                SELECT pubkey, tags FROM candidates
                WHERE EXISTS (
                    SELECT 1 FROM jsonb_array_elements(candidates.tags) AS tag
                    WHERE tag->>0 = 'a' AND tag->>1 IN (:coordinates)
                )
                ORDER BY created_at DESC";
        if ($firstOnly) {
            $sql .= ' LIMIT 1';
        }

        return $this->em->getConnection()->executeQuery($sql, $params, ['coordinates' => ArrayParameterType::STRING]);
    }

    /**
     * Find the kind 30040 event that references $categoryCoordinate in an 'a' tag.
     *
     * Returns a minimal array [title, slug, pubkey] or null when no parent found.
     *
     * @return array{title: string|null, slug: string, pubkey: string}|null
     */
    private function findParentMagazineData(string $categoryCoordinate): ?array
    {
        /** @var array{pubkey: string, tags: string|array<mixed>}|false $row */
        $row = $this->findPublicationReferences([$categoryCoordinate], firstOnly: true)->fetchAssociative();

        if (!$row) {
            return null;
        }

        $tags = is_string($row['tags']) ? (json_decode($row['tags'], true) ?? []) : $row['tags'];

        $title = null;
        $slug  = '';
        foreach ($tags as $tag) {
            if (($tag[0] ?? '') === 'title' && isset($tag[1])) {
                $title = (string) $tag[1];
            }
            if (($tag[0] ?? '') === 'd' && isset($tag[1])) {
                $slug = (string) $tag[1];
            }
        }

        if ($slug === '') {
            return null;
        }

        return [
            'title'  => $title,
            'slug'   => $slug,
            'pubkey' => $row['pubkey'],
        ];
    }

    /**
     * Fetch the 'type' tag value from a kind 30040 container event identified by pubkey + d-tag.
     * Returns null when the event is not found or has no 'type' tag.
     */
    private function getContainerTypeTag(string $pubkey, string $dtag): ?string
    {
        $conn = $this->em->getConnection();

        $sql = "SELECT e.tags
                FROM   event e
                WHERE  e.kind    = :kind
                  AND  e.pubkey  = :pubkey
                  AND  EXISTS (
                      SELECT 1
                      FROM   jsonb_array_elements(e.tags) AS tag
                      WHERE  tag->>0 = 'd'
                        AND  tag->>1 = :dtag
                  )
                ORDER BY e.created_at DESC
                LIMIT 1";

        /** @var array{tags: string|array<mixed>}|false $row */
        $row = $conn->executeQuery($sql, [
            'kind'   => KindsEnum::PUBLICATION_INDEX->value,
            'pubkey' => $pubkey,
            'dtag'   => $dtag,
        ])->fetchAssociative();

        if (!$row) {
            return null;
        }

        $tags = is_string($row['tags']) ? (json_decode($row['tags'], true) ?? []) : $row['tags'];

        foreach ($tags as $tag) {
            if (($tag[0] ?? '') === 'type' && isset($tag[1])) {
                return (string) $tag[1];
            }
        }

        return null;
    }

    /**
     * Deduplicate a results list by magazine (slug + pubkey).
     *
     * @param  array<int, array{magazine_title: string|null, magazine_slug: string, magazine_pubkey: string, category_title: string|null, category_slug: string|null, is_reading_list: bool}> $results
     * @return array<int, array{magazine_title: string|null, magazine_slug: string, magazine_pubkey: string, category_title: string|null, category_slug: string|null, is_reading_list: bool}>
     */
    private function deduplicateByMagazine(array $results): array
    {
        $seen    = [];
        $deduped = [];
        foreach ($results as $item) {
            $key = $item['magazine_slug'] . ':' . $item['magazine_pubkey'];
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $deduped[]  = $item;
            }
        }
        return $deduped;
    }
}

