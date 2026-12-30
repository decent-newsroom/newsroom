<?php

declare(strict_types=1);

namespace App\Service\Reader;

use App\Entity\Article;
use App\Repository\ArticleRepository;
use App\Service\MutedPubkeysService;
use Psr\Cache\CacheException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/** Short-lived, ordered candidates shared by public discovery pages. */
final readonly class PublicArticleSelection
{
    public function __construct(
        #[Autowire(service: 'articles.cache')] private CacheInterface $cache,
        private ArticleRepository $articles,
        private ?MutedPubkeysService $mutedPubkeys = null,
    ) {}

    /**
     * @param callable(): Article[] $select
     * @return list<Article>
     */
    public function load(string $key, callable $select): array
    {
        $muted = $this->mutedPubkeys?->getMutedPubkeys() ?? [];
        sort($muted, SORT_STRING);
        $key .= '.' . hash('sha256', serialize($muted));
        $read = static fn (): array => array_values(array_filter(
            $select(),
            static fn (Article $article): bool => !$article->isEssayistExclusive() && !in_array($article->getPubkey(), $muted, true),
        ));
        $selected = null;
        $startedSelection = false;
        try {
            $ids = $this->cache->get('public_article_selection_v1.' . $key, static function (ItemInterface $item, bool &$save) use ($read, &$selected, &$startedSelection): array {
                $startedSelection = true;
                $selected = $read();
                $item->expiresAfter(60);
                // An empty result can mean the search backend failed.
                $ids = array_map(static fn (Article $article): ?int => $article->getId(), $selected);
                $save = $ids !== [] && !in_array(null, $ids, true);

                return $ids;
            });
        } catch (CacheException|\RedisException $exception) {
            if ($startedSelection && $selected === null) {
                throw $exception;
            }

            return $selected ?? $read();
        }

        if ($selected !== null) {
            return $selected;
        }
        if (!is_array($ids) || $ids === [] || array_filter($ids, 'is_int') !== $ids) {
            return $read();
        }

        $byId = [];
        foreach ($this->articles->findBy(['id' => $ids, 'essayistExclusive' => false]) as $article) {
            $byId[$article->getId()] = $article;
        }

        $result = [];
        foreach ($ids as $id) {
            if (isset($byId[$id]) && !in_array($byId[$id]->getPubkey(), $muted, true)) {
                $result[] = $byId[$id];
            }
        }

        return $result;
    }
}
