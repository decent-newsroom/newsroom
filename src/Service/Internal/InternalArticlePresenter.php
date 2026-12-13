<?php

declare(strict_types=1);

namespace App\Service\Internal;

use App\Entity\Article;
use App\Enum\KindsEnum;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;

use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Normalizes Article entities into a stable JSON-serializable shape for the
 * internal read-only API consumed by the standalone MCP service.
 *
 * This is the single source of truth for the article contract exposed to the
 * MCP layer. Keep fields additive so downstream consumers do not break.
 */
class InternalArticlePresenter
{
    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly string $publicBaseUrl,
    ) {
    }

    /**
     * Normalize a list of articles, deduplicating replaceable events by
     * coordinate (kind:pubkey:slug), keeping the newest revision.
     *
     * @param iterable<Article> $articles
     * @param bool $includeContent Whether to include the full content markdown.
     * @return array<int, array<string, mixed>>
     */
    public function presentMany(iterable $articles, bool $includeContent = false): array
    {
        $byCoordinate = [];

        foreach ($articles as $article) {
            $item = $this->present($article, $includeContent);
            if ($item === null) {
                continue;
            }

            $coordinate = $item['coordinate'];
            $ts = $article->getCreatedAt()?->getTimestamp() ?? 0;

            if (isset($byCoordinate[$coordinate]) && $ts <= $byCoordinate[$coordinate]['ts']) {
                continue;
            }

            $byCoordinate[$coordinate] = ['ts' => $ts, 'item' => $item];
        }

        return array_values(array_map(
            static fn (array $entry): array => $entry['item'],
            $byCoordinate
        ));
    }

    /**
     * Normalize a single article into the internal contract shape.
     * Returns null for articles unavailable to anonymous MCP clients or missing required fields.
     *
     * @return array<string, mixed>|null
     */
    public function present(Article $article, bool $includeContent = false): ?array
    {
        $kind = $article->getKind() ?? KindsEnum::LONGFORM;
        if ($kind !== KindsEnum::LONGFORM || $article->isEssayistExclusive()) {
            return null;
        }

        $pubkey = $article->getPubkey();
        $slug = $article->getSlug();
        $title = $article->getTitle();

        if ($pubkey === null || $pubkey === '' || $slug === null || $slug === '' || $title === null || $title === '') {
            return null;
        }

        $coordinate = $kind->value . ':' . $pubkey . ':' . $slug;

        $topics = $article->getTopics();
        if (!is_array($topics)) {
            $topics = [];
        }

        $data = [
            'coordinate' => $coordinate,
            'kind' => $kind->value,
            'title' => $title,
            'summary' => $article->getSummary() ?? '',
            'pubkey' => $pubkey,
            'npub' => $this->encodeNpub($pubkey),
            'slug' => $slug,
            'topics' => array_values($topics),
            'image' => $article->getImage(),
            'publishedAt' => $article->getPublishedAt()?->format(\DateTimeInterface::ATOM),
            'createdAt' => $article->getCreatedAt()?->format(\DateTimeInterface::ATOM),
            'url' => $this->buildUrl($pubkey, $slug),
        ];

        if ($includeContent) {
            $data['content'] = $article->getContent() ?? '';
        }

        return $data;
    }

    private function encodeNpub(string $pubkey): ?string
    {
        try {
            return (static function (string $pubkey): string { return PublicKey::fromHex(strtolower(trim($pubkey)))?->toBech32() ?? throw new \InvalidArgumentException('Not a valid hex pubkey'); })((string) ($pubkey));
        } catch (\Throwable) {
            return null;
        }
    }

    private function buildUrl(string $pubkey, string $slug): ?string
    {
        try {
            $npub = (static function (string $pubkey): string { return PublicKey::fromHex(strtolower(trim($pubkey)))?->toBech32() ?? throw new \InvalidArgumentException('Not a valid hex pubkey'); })((string) ($pubkey));

            return rtrim($this->publicBaseUrl, '/') . $this->urlGenerator->generate(
                'author-article-slug',
                ['npub' => $npub, 'slug' => $slug],
                UrlGeneratorInterface::ABSOLUTE_PATH
            );
        } catch (\Throwable) {
            return null;
        }
    }
}
