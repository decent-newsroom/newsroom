<?php

declare(strict_types=1);

namespace App\Service\Reader;

use App\Entity\Article;
use App\Enum\EventStatusEnum;
use App\Enum\KindsEnum;
use App\Repository\ArticleRepository;
use App\Service\Cache\RedisCacheService;
use App\Service\HighlightService;
use App\Service\Nostr\NostrEventParser;
use App\Service\Nostr\NostrIdentityService;
use App\Util\CommonMark\Converter;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Yaml\Yaml;

final readonly class ArticlePageLoader
{
    public function __construct(
        private ArticleRepository $articleRepository,
        private RedisCacheService $redisCacheService,
        private Converter $converter,
        private LoggerInterface $logger,
        private NostrEventParser $eventParser,
        private NostrIdentityService $identityService,
        private UrlGeneratorInterface $urlGenerator,
        private ArticleAccessService $articleAccess,
        private HighlightService $highlightService,
        private ContentAuthorAccessPolicy $authorAccess,
    ) {
    }

    public function loadPublicArticle(string $npub, string $slug, ?UserInterface $viewer, bool $preferMarkdown = false, ?string $vanity = null): ArticlePageResult
    {
        $pubkey = $this->resolvePubkey($npub, 'Invalid author identifier.');
        $this->authorAccess->assertReadable($pubkey);

        /** @var Article|null $article */
        $article = $this->articleRepository->findOneBy([
            'slug' => $slug,
            'pubkey' => $pubkey,
            'kind' => KindsEnum::LONGFORM,
        ], ['createdAt' => 'DESC']);

        if (!$article instanceof Article) {
            return ArticlePageResult::notFound('reading_list_editor.article.not_found', $slug, $pubkey);
        }

        if ($article->isEssayistExclusive() && !$this->articleAccess->canViewEssayistExclusive($viewer, $article)) {
            return ArticlePageResult::accessRequired();
        }

        if ($preferMarkdown && $this->canServeMarkdown($article)) {
            return $this->loadMarkdown($article, $pubkey, $npub, $slug, $vanity);
        }

        $tags = $this->tagsFromRaw($article);
        $advancedMetadata = $tags !== null ? $this->eventParser->parseAdvancedMetadata($tags) : null;
        $htmlContent = $this->resolveHtmlContent($article, $tags);
        $author = $this->redisCacheService->getMetadata((string) $article->getPubkey(), false)->toStdClass();

        return ArticlePageResult::ready(
            article: $article,
            author: $author,
            npub: $npub,
            content: $htmlContent,
            canEdit: $this->articleAccess->canEdit($viewer, $article),
            canonical: $this->publicCanonicalUrl($npub, $slug, $vanity),
            advancedMetadata: $advancedMetadata,
        );
    }

    private function canServeMarkdown(Article $article): bool
    {
        $created = $article->getCreatedAt();
        $published = $article->getPublishedAt();
        $now = new \DateTimeImmutable();

        return !$article->isEssayistExclusive()
            && $article->getEventStatus() === EventStatusEnum::PUBLISHED
            && $article->getContent() !== null
            && $created !== null && $created <= $now
            && ($published === null || $published <= $now);
    }

    private function loadMarkdown(Article $article, string $pubkey, string $npub, string $slug, ?string $vanity): ArticlePageResult
    {
        $author = $this->redisCacheService->getMetadata($pubkey, false);
        $kind = KindsEnum::LONGFORM->value;
        // A NIP-19 TLV can hold at most 255 bytes. Longer d-tags still have a coordinate.
        $nostr = strlen($slug) <= 255
            ? $this->identityService->encodeAddressable($slug, $pubkey, $kind)
            : $kind . ':' . $pubkey . ':' . $slug;
        $published = $article->getPublishedAt() ?? $article->getCreatedAt();
        $frontMatter = Yaml::dump([
            'title' => $article->getTitle(),
            'author' => $author->getDisplayName() ?: $npub,
            'author_pubkey' => $pubkey,
            'published' => $published?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d'),
            'canonical' => $this->publicCanonicalUrl($npub, $slug, $vanity),
            'nostr' => $nostr,
        ]);

        return ArticlePageResult::markdown("---\n" . $frontMatter . "---\n\n" . $article->getContent());
    }

    private function publicCanonicalUrl(string $npub, string $slug, ?string $vanity): string
    {
        if ($vanity !== null && $slug !== '') {
            return $this->urlGenerator->generate(
                'author-vanity-article-slug',
                ['vanity' => $vanity, 'slug' => $slug],
                UrlGeneratorInterface::ABSOLUTE_URL,
            );
        }

        return $this->urlGenerator->generate(
            $slug === '' ? 'author-article-empty' : 'author-article-slug',
            $slug === '' ? ['npub' => $npub] : ['npub' => $npub, 'slug' => $slug],
            UrlGeneratorInterface::ABSOLUTE_URL,
        );
    }

    public function loadDraftArticle(string $npub, string $slug, ?UserInterface $viewer): ArticlePageResult
    {
        if (!$viewer instanceof UserInterface) {
            throw new AccessDeniedException('You must be logged in to view drafts.');
        }

        $pubkey = $this->resolvePubkey($npub, 'Invalid author identifier.');
        $this->authorAccess->assertReadable($pubkey);
        $viewerPubkey = $this->resolveViewerPubkey($viewer);

        if (!hash_equals($pubkey, $viewerPubkey)) {
            throw new AccessDeniedException('You can only view your own drafts.');
        }

        /** @var Article|null $draft */
        $draft = $this->articleRepository->findOneBy([
            'slug' => $slug,
            'pubkey' => $pubkey,
            'kind' => KindsEnum::LONGFORM_DRAFT,
        ], ['createdAt' => 'DESC']);

        if (!$draft instanceof Article) {
            return ArticlePageResult::notFound(
                'The draft could not be found. It may have been deleted or published.',
                $slug,
            );
        }

        $tags = $this->tagsFromRaw($draft);
        $advancedMetadata = $tags !== null ? $this->eventParser->parseAdvancedMetadata($tags) : null;
        $htmlContent = $this->resolveHtmlContent($draft, $tags, 'Draft');
        $author = $this->redisCacheService->getMetadata((string) $draft->getPubkey(), false)->toStdClass();
        $canonical = $this->urlGenerator->generate(
            $slug === '' ? 'author-draft-empty' : 'author-draft-slug',
            $slug === '' ? ['npub' => $npub] : ['npub' => $npub, 'slug' => $slug],
            UrlGeneratorInterface::ABSOLUTE_URL,
        );

        return ArticlePageResult::ready(
            article: $draft,
            author: $author,
            npub: $npub,
            content: $htmlContent,
            canEdit: $this->articleAccess->canEdit($viewer, $draft),
            canonical: $canonical,
            advancedMetadata: $advancedMetadata,
            highlights: $this->loadDraftHighlights($draft),
            isDraft: true,
        );
    }

    /**
     * @param array<int, mixed>|null $tags
     */
    private function resolveHtmlContent(Article $article, ?array $tags, string $label = 'Article'): string
    {
        $htmlContent = $article->getProcessedHtml();
        $this->logger->info($label . ' content retrieval', [
            'article_id' => $article->getId(),
            'slug' => $article->getSlug(),
            'pubkey' => $article->getPubkey(),
            'has_cached_html' => $htmlContent !== null,
        ]);

        if ($htmlContent !== null && $htmlContent !== '') {
            return $htmlContent;
        }

        try {
            $htmlContent = $this->converter->withLocalRendering(
                fn (): string => $this->converter->convertToHTML(
                    (string) $article->getContent(),
                    null,
                    $article->getKind()?->value,
                    $tags,
                ),
            );
        } catch (\Throwable $e) {
            $this->logger->error('Error converting ' . strtolower($label) . ' content to HTML', [
                'article_id' => $article->getId(),
                'error' => $e->getMessage(),
            ]);
            $htmlContent = '';
        }

        return $htmlContent;
    }

    /**
     * @return array<int, mixed>
     */
    private function loadDraftHighlights(Article $draft): array
    {
        try {
            $draftCoordinate = KindsEnum::LONGFORM_DRAFT->value . ':' . $draft->getPubkey() . ':' . $draft->getSlug();

            return $this->highlightService->getHighlightsForArticleFromDatabase($draftCoordinate);
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @return array<int, mixed>|null
     */
    private function tagsFromRaw(Article $article): ?array
    {
        $raw = $article->getRaw();
        if (!is_array($raw)) {
            return null;
        }

        $tags = $raw['tags'] ?? null;

        return is_array($tags) ? $tags : null;
    }

    private function resolvePubkey(string $identifier, string $message): string
    {
        try {
            return strtolower($this->identityService->toHex($identifier));
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException($message, 0, $e);
        }
    }

    private function resolveViewerPubkey(UserInterface $viewer): string
    {
        try {
            return strtolower($this->identityService->toHex($viewer->getUserIdentifier()));
        } catch (\Throwable) {
            throw new AccessDeniedException('Invalid user identifier.');
        }
    }
}
