<?php

declare(strict_types=1);

namespace App\Service\LatestArticles;

use App\Dto\UserMetadata;
use App\Entity\Article;
use App\Repository\ArticleRepository;
use App\Repository\EventRepository;
use App\Service\Cache\RedisViewStore;

final readonly class RecentArticlesFeed
{
    public function __construct(
        private RedisViewStore $viewStore,
        private LatestArticlesExclusionPolicy $exclusionPolicy,
        private ArticleRepository $articleRepository,
        private EventRepository $eventRepository,
    ) {}

    /**
     * @param list<string> $excludedPubkeys
     * @return array{articles: list<Article|\stdClass>, authorsMetadata: array<string, \stdClass>}
     */
    public function load(array $excludedPubkeys): array
    {
        $articles = [];
        $authorsMetadata = [];
        $excluded = array_fill_keys($excludedPubkeys, true);
        foreach ($this->viewStore->fetchLatestArticles() ?? [] as $baseObject) {
            $article = $baseObject['article'] ?? null;
            $pubkey = $article['pubkey'] ?? null;
            if (!is_string($pubkey) || $pubkey === '' || isset($excluded[$pubkey])
                || empty($article['slug']) || empty($article['title'])) {
                continue;
            }

            $author = $authorsMetadata[$pubkey] ?? UserMetadata::fromRedisBaseObject($baseObject, $pubkey)?->toStdClass();
            if ($this->exclusionPolicy->shouldExcludeArticleData($article, $author)) {
                continue;
            }

            $articles[] = (object) $article;
            if ($author !== null) {
                $authorsMetadata[$pubkey] = $author;
            }
        }

        if ($articles !== []) {
            return ['articles' => $articles, 'authorsMetadata' => $authorsMetadata];
        }

        $candidates = $this->articleRepository->findLatestForRecentFeed(50, $excludedPubkeys);
        if ($candidates !== []) {
            $pubkeys = array_map(static fn (Article $article): ?string => $article->getPubkey(), $candidates);
            foreach ($this->eventRepository->findLatestMetadataByPubkeys(array_values(array_filter($pubkeys))) as $pubkey => $event) {
                $authorsMetadata[$pubkey] = UserMetadata::fromMetadataEvent($event)->toStdClass();
            }

            foreach ($candidates as $article) {
                $author = $authorsMetadata[$article->getPubkey()] ?? null;
                if ($author !== null && !$this->exclusionPolicy->shouldExclude($article, $author)) {
                    $articles[] = $article;
                }
            }
        }

        return ['articles' => $articles, 'authorsMetadata' => $authorsMetadata];
    }
}
