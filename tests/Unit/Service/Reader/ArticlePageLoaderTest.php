<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Reader;

use App\Dto\UserMetadata;
use App\Entity\Article;
use App\Enum\EventStatusEnum;
use App\Enum\KindsEnum;
use App\Repository\ArticleRepository;
use App\Service\Cache\RedisCacheService;
use App\Service\HighlightService;
use App\Service\Nostr\NostrEventParser;
use App\Service\Nostr\NostrIdentityService;
use App\Service\Reader\ArticleAccessService;
use App\Service\Reader\ArticlePageLoader;
use App\Service\Reader\ContentAuthorAccessPolicy;
use App\Util\CommonMark\Converter;
use DecentNewsroom\NostrKernelBundle\Contract\Nip19\Nip19DecoderInterface;
use DecentNewsroom\NostrKernelBundle\Contract\Nip19\Nip19EncoderInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class ArticlePageLoaderTest extends TestCase
{
    private const HEX = '82341f882b6eabcd2ba7f1ef90aad961cf074af15b9ef44a09f9d2a8fbfbe6a2';

    /** @dataProvider suppressedArticleTypes */
    public function testSuppressedAuthorIsRejectedBeforeArticleLookupOrRelayDispatch(bool $draft): void
    {
        $repository = $this->createMock(ArticleRepository::class);
        $repository->expects(self::never())->method('findOneBy');
        $redis = $this->createMock(RedisCacheService::class);
        $redis->expects(self::never())->method('getMetadata');
        $access = $this->createMock(ContentAuthorAccessPolicy::class);
        $access->expects(self::once())->method('assertReadable')->with(self::HEX)
            ->willThrowException(new NotFoundHttpException('Content not found.'));

        $loader = $this->loader(
            $repository,
            $this->createMock(UrlGeneratorInterface::class),
            $redis,
            authorAccess: $access,
        );

        $this->expectException(NotFoundHttpException::class);
        if ($draft) {
            $loader->loadDraftArticle(self::HEX, 'missing', $this->viewer(self::HEX));
        } else {
            $loader->loadPublicArticle(self::HEX, 'missing', null);
        }
    }

    public static function suppressedArticleTypes(): iterable
    {
        yield 'public article' => [false];
        yield 'own draft' => [true];
    }

    /** @dataProvider missingViewers */
    public function testMissingArticleReturnsLocalOnlyNotFound(?UserInterface $viewer): void
    {
        $repository = $this->createMock(ArticleRepository::class);
        $repository->expects(self::once())
            ->method('findOneBy')
            ->with(['slug' => 'missing%20slug', 'pubkey' => self::HEX, 'kind' => KindsEnum::LONGFORM], ['createdAt' => 'DESC'])
            ->willReturn(null);

        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->expects(self::never())->method('generate');

        $loader = $this->loader($repository, $urlGenerator);

        $result = $loader->loadPublicArticle(self::HEX, 'missing%20slug', $viewer);

        self::assertTrue($result->isNotFound());
        self::assertSame([
            'message' => 'reading_list_editor.article.not_found',
            'searchQuery' => 'missing%20slug',
        ], $result->notFoundTemplateParameters());
    }

    public static function missingViewers(): iterable
    {
        yield 'guest' => [null];
        yield 'signed in' => [new class implements UserInterface {
            public function getRoles(): array { return []; }
            public function eraseCredentials(): void {}
            public function getUserIdentifier(): string { return str_repeat('a', 64); }
        }];
    }

    public function testPreviouslyMissingArticleBecomesReadableAfterIndependentLocalIngestion(): void
    {
        $article = (new Article())->setPubkey(self::HEX)->setSlug('literal%2Fslug')
            ->setKind(KindsEnum::LONGFORM)->setContent('body')->setProcessedHtml('<p>body</p>');
        $repository = $this->createMock(ArticleRepository::class);
        $repository->expects(self::exactly(2))->method('findOneBy')
            ->with(['slug' => 'literal%2Fslug', 'pubkey' => self::HEX, 'kind' => KindsEnum::LONGFORM], ['createdAt' => 'DESC'])
            ->willReturnOnConsecutiveCalls(null, $article);
        $redis = $this->createMock(RedisCacheService::class);
        $redis->expects(self::once())->method('getMetadata')->with(self::HEX, false)
            ->willReturn(new UserMetadata(name: 'Author'));
        $urls = $this->createMock(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturn('https://example.test/article');
        $loader = $this->loader($repository, $urls, $redis);

        self::assertTrue($loader->loadPublicArticle(self::HEX, 'literal%2Fslug', null)->isNotFound());
        $ready = $loader->loadPublicArticle(self::HEX, 'literal%2Fslug', null);
        self::assertTrue($ready->isReady());
        self::assertSame('<p>body</p>', $ready->articleTemplateParameters()['content']);
    }

    public function testReadyArticleUsesCachedHtmlAndBuildsTemplateParameters(): void
    {
        $article = (new Article())
            ->setPubkey(self::HEX)
            ->setSlug('ready-slug')
            ->setKind(KindsEnum::LONGFORM)
            ->setContent('raw markdown')
            ->setProcessedHtml('<p>Cached</p><div class="nostr-deferred-embed" data-nostr-bech="note1example" data-nostr-type="note"></div>');
        $article->setRaw(['tags' => [['-']]]);

        $repository = $this->createMock(ArticleRepository::class);
        $repository->expects(self::once())
            ->method('findOneBy')
            ->with(['slug' => 'ready-slug', 'pubkey' => self::HEX, 'kind' => KindsEnum::LONGFORM], ['createdAt' => 'DESC'])
            ->willReturn($article);

        $converter = $this->createMock(Converter::class);
        $converter->expects(self::never())->method('convertToHTML');

        $redis = $this->createMock(RedisCacheService::class);
        $redis->expects(self::once())
            ->method('getMetadata')
            ->with(self::HEX, false)
            ->willReturn(new UserMetadata(name: 'Ada'));

        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->expects(self::once())
            ->method('generate')
            ->with('author-article-slug', ['npub' => self::HEX, 'slug' => 'ready-slug'], UrlGeneratorInterface::ABSOLUTE_URL)
            ->willReturn('https://example.test/p/' . self::HEX . '/d/ready-slug');

        $loader = $this->loader($repository, $urlGenerator, $redis, $converter);

        $result = $loader->loadPublicArticle(self::HEX, 'ready-slug', $this->viewer(self::HEX));
        $params = $result->articleTemplateParameters();

        self::assertTrue($result->isReady());
        self::assertSame($article, $params['article']);
        self::assertSame($article->getProcessedHtml(), $params['content']);
        self::assertTrue($params['canEdit']);
        self::assertSame('https://example.test/p/' . self::HEX . '/d/ready-slug', $params['canonical']);
        self::assertSame('Ada', $params['author']->name);
        self::assertTrue($params['advancedMetadata']->isProtected);
        self::assertArrayNotHasKey('isDraft', $params);
    }

    /** @dataProvider publicCanonicalFormats */
    public function testVanityCanonicalIsUsedForHtmlAndMarkdown(bool $markdown): void
    {
        $article = (new Article())->setPubkey(self::HEX)->setSlug('example')
            ->setKind(KindsEnum::LONGFORM)->setContent('body')->setProcessedHtml('<p>body</p>')
            ->setEventStatus(EventStatusEnum::PUBLISHED)->setCreatedAt(new \DateTimeImmutable('2024-01-01'));
        $repository = $this->createMock(ArticleRepository::class);
        $repository->method('findOneBy')->willReturn($article);
        $urls = $this->createMock(UrlGeneratorInterface::class);
        $urls->expects(self::once())->method('generate')
            ->with('author-vanity-article-slug', ['vanity' => 'writer', 'slug' => 'example'], UrlGeneratorInterface::ABSOLUTE_URL)
            ->willReturn('https://example.test/writer/d/example');
        $loader = $this->loader($repository, $urls);

        $result = $loader->loadPublicArticle(self::HEX, 'example', null, $markdown, 'writer');
        if ($markdown) {
            self::assertStringContainsString('https://example.test/writer/d/example', $result->markdown);
        } else {
            self::assertSame('https://example.test/writer/d/example', $result->articleTemplateParameters()['canonical']);
        }
    }

    public static function publicCanonicalFormats(): iterable
    {
        yield 'HTML' => [false];
        yield 'Markdown' => [true];
    }

    public function testUnprocessedPublicArticleConvertsLocallyWithoutChangingProjection(): void
    {
        $article = (new Article())->setPubkey(self::HEX)->setSlug('cold')
            ->setKind(KindsEnum::LONGFORM)->setContent('body');
        $repository = $this->createMock(ArticleRepository::class);
        $repository->method('findOneBy')->willReturn($article);
        $converter = $this->createMock(Converter::class);
        $converter->expects(self::once())->method('convertToHTML')->with('body', null, 30023, null)
            ->willReturn('<p>body</p>');
        $redis = $this->createMock(RedisCacheService::class);
        $redis->expects(self::once())->method('getMetadata')->with(self::HEX, false)
            ->willReturn(new UserMetadata(name: 'Author'));
        $urls = $this->createMock(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturn('https://example.test/article');
        $loader = $this->loader($repository, $urls, $redis, $converter);

        self::assertSame('<p>body</p>', $loader->loadPublicArticle(self::HEX, 'cold', null)->articleTemplateParameters()['content']);
        self::assertNull($article->getProcessedHtml());
    }

    /** @dataProvider emptyArticleKinds */
    public function testEmptyIdentifierUsesExactLocalCoordinateAndCanonicalRoute(bool $draft, KindsEnum $kind, string $route): void
    {
        $article = (new Article())->setPubkey(self::HEX)->setSlug('')
            ->setKind($kind)->setContent('body')->setProcessedHtml('<p>body</p>');
        $repository = $this->createMock(ArticleRepository::class);
        $repository->expects(self::once())->method('findOneBy')
            ->with(['slug' => '', 'pubkey' => self::HEX, 'kind' => $kind], ['createdAt' => 'DESC'])
            ->willReturn($article);
        $redis = $this->createMock(RedisCacheService::class);
        $redis->expects(self::once())->method('getMetadata')->with(self::HEX, false)
            ->willReturn(new UserMetadata(name: 'Author'));
        $urls = $this->createMock(UrlGeneratorInterface::class);
        $urls->expects(self::once())->method('generate')->with($route, ['npub' => self::HEX], UrlGeneratorInterface::ABSOLUTE_URL)
            ->willReturn('https://example.test/empty');
        $loader = $this->loader($repository, $urls, $redis);

        $result = $draft
            ? $loader->loadDraftArticle(self::HEX, '', $this->viewer(self::HEX))
            : $loader->loadPublicArticle(self::HEX, '', null);
        self::assertTrue($result->isReady());
        self::assertSame('https://example.test/empty', $result->articleTemplateParameters()['canonical']);
    }

    public static function emptyArticleKinds(): iterable
    {
        yield 'published' => [false, KindsEnum::LONGFORM, 'author-article-empty'];
        yield 'draft' => [true, KindsEnum::LONGFORM_DRAFT, 'author-draft-empty'];
    }

    public function testEmptyDraftStillRequiresTheOwner(): void
    {
        $repository = $this->createMock(ArticleRepository::class);
        $repository->expects(self::never())->method('findOneBy');
        $loader = $this->loader($repository, $this->createMock(UrlGeneratorInterface::class));
        $this->expectException(AccessDeniedException::class);
        $loader->loadDraftArticle(self::HEX, '', $this->viewer(str_repeat('f', 64)));
    }

    public function testMissingEmptyPublicArticleRemainsLocalOnly(): void
    {
        $repository = $this->createMock(ArticleRepository::class);
        $repository->expects(self::once())->method('findOneBy')
            ->with(['slug' => '', 'pubkey' => self::HEX, 'kind' => KindsEnum::LONGFORM], ['createdAt' => 'DESC'])
            ->willReturn(null);
        $loader = $this->loader($repository, $this->createMock(UrlGeneratorInterface::class));
        $result = $loader->loadPublicArticle(self::HEX, '', null);
        self::assertTrue($result->isNotFound());
        self::assertSame('', $result->notFoundTemplateParameters()['searchQuery']);
    }

    public function testExclusiveArticleDoesNotRenderForUnentitledViewer(): void
    {
        $article = (new Article())->setPubkey(self::HEX)->setSlug('exclusive')
            ->setKind(KindsEnum::LONGFORM)->setEssayistExclusive(true);
        $repository = $this->createMock(ArticleRepository::class);
        $repository->method('findOneBy')->willReturn($article);
        $redis = $this->createMock(RedisCacheService::class);
        $redis->expects(self::never())->method('getMetadata');
        $loader = $this->loader(
            $repository,
            $this->createMock(UrlGeneratorInterface::class),
            $redis,
        );

        self::assertTrue($loader->loadPublicArticle(self::HEX, 'exclusive', null)->requiresAccess());
        self::assertTrue($loader->loadPublicArticle(self::HEX, 'exclusive', $this->viewer(str_repeat('f', 64)), preferMarkdown: true)->requiresAccess());
    }

    /** @dataProvider markdownIneligibleArticles */
    public function testMarkdownKeepsExistingHtmlForIneligibleArticles(bool $exclusive, EventStatusEnum $status, string $publication): void
    {
        $article = (new Article())->setPubkey(self::HEX)->setSlug('example')->setKind(KindsEnum::LONGFORM)
            ->setEventStatus($status)->setEssayistExclusive($exclusive)->setContent('raw source')->setProcessedHtml('<p>HTML</p>')
            ->setCreatedAt(new \DateTimeImmutable('2024-04-02T00:00:00Z'))->setPublishedAt(new \DateTimeImmutable($publication));
        $repository = $this->createMock(ArticleRepository::class);
        $repository->method('findOneBy')->willReturn($article);
        $urls = $this->createMock(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturn('https://example.test/article');
        $loader = $this->loader($repository, $urls);

        $page = $loader->loadPublicArticle(self::HEX, 'example', $this->viewer(self::HEX), preferMarkdown: true);

        self::assertTrue($page->isReady());
        self::assertNull($page->markdown);
        self::assertSame('<p>HTML</p>', $page->articleTemplateParameters()['content']);
    }

    public static function markdownIneligibleArticles(): iterable
    {
        yield 'authorized Essayist reader' => [true, EventStatusEnum::PUBLISHED, '2024-04-02T00:00:00Z'];
        yield 'scheduled publication' => [false, EventStatusEnum::PUBLISHED, '2999-04-02T00:00:00Z'];
        yield 'preview' => [false, EventStatusEnum::PREVIEW, '2024-04-02T00:00:00Z'];
    }

    public function testDraftRequiresAuthenticatedViewer(): void
    {
        $repository = $this->createMock(ArticleRepository::class);
        $repository->expects(self::never())->method('findOneBy');

        $loader = $this->loader(
            $repository,
            $this->createMock(UrlGeneratorInterface::class),
        );

        $this->expectException(AccessDeniedException::class);

        $loader->loadDraftArticle(self::HEX, 'draft-slug', null);
    }

    public function testDraftForDifferentAuthorIsDenied(): void
    {
        $repository = $this->createMock(ArticleRepository::class);
        $repository->expects(self::never())->method('findOneBy');

        $loader = $this->loader(
            $repository,
            $this->createMock(UrlGeneratorInterface::class),
        );

        $this->expectException(AccessDeniedException::class);

        $loader->loadDraftArticle(self::HEX, 'draft-slug', $this->viewer(str_repeat('f', 64)));
    }

    public function testMissingDraftReturnsNotFoundResult(): void
    {
        $repository = $this->createMock(ArticleRepository::class);
        $repository->expects(self::once())
            ->method('findOneBy')
            ->with([
                'slug' => 'draft%20slug',
                'pubkey' => self::HEX,
                'kind' => KindsEnum::LONGFORM_DRAFT,
            ], ['createdAt' => 'DESC'])
            ->willReturn(null);

        $loader = $this->loader(
            $repository,
            $this->createMock(UrlGeneratorInterface::class),
        );

        $result = $loader->loadDraftArticle(self::HEX, 'draft%20slug', $this->viewer(self::HEX));

        self::assertTrue($result->isNotFound());
        self::assertSame([
            'message' => 'The draft could not be found. It may have been deleted or published.',
            'searchQuery' => 'draft%20slug',
        ], $result->notFoundTemplateParameters());
    }

    public function testDraftBuildsTemplateParametersWithHighlightsAndConvertedHtml(): void
    {
        $draft = (new Article())
            ->setPubkey(self::HEX)
            ->setSlug('draft-slug')
            ->setKind(KindsEnum::LONGFORM_DRAFT)
            ->setContent('draft markdown');
        $draft->setRaw(['tags' => [['-']]]);

        $repository = $this->createMock(ArticleRepository::class);
        $repository->expects(self::once())
            ->method('findOneBy')
            ->with([
                'slug' => 'draft-slug',
                'pubkey' => self::HEX,
                'kind' => KindsEnum::LONGFORM_DRAFT,
            ], ['createdAt' => 'DESC'])
            ->willReturn($draft);

        $converter = $this->createMock(Converter::class);
        $converter->expects(self::once())
            ->method('convertToHTML')
            ->with('draft markdown', null, KindsEnum::LONGFORM_DRAFT->value, [['-']])
            ->willReturn('<p>Draft</p>');

        $redis = $this->createMock(RedisCacheService::class);
        $redis->expects(self::once())
            ->method('getMetadata')
            ->with(self::HEX, false)
            ->willReturn(new UserMetadata(name: 'Ada'));

        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->expects(self::once())
            ->method('generate')
            ->with('author-draft-slug', ['npub' => self::HEX, 'slug' => 'draft-slug'], UrlGeneratorInterface::ABSOLUTE_URL)
            ->willReturn('https://example.test/p/' . self::HEX . '/d/draft-slug/draft');

        $highlight = (object) ['id' => 'h1'];
        $highlightService = $this->createMock(HighlightService::class);
        $highlightService->expects(self::once())
            ->method('getHighlightsForArticleFromDatabase')
            ->with('30024:' . self::HEX . ':draft-slug')
            ->willReturn([$highlight]);

        $loader = $this->loader($repository, $urlGenerator, $redis, $converter, $highlightService);

        $result = $loader->loadDraftArticle(self::HEX, 'draft-slug', $this->viewer(self::HEX));
        $params = $result->articleTemplateParameters();

        self::assertTrue($result->isReady());
        self::assertSame($draft, $params['article']);
        self::assertSame('<p>Draft</p>', $params['content']);
        self::assertNull($draft->getProcessedHtml());
        self::assertTrue($params['canEdit']);
        self::assertSame('https://example.test/p/' . self::HEX . '/d/draft-slug/draft', $params['canonical']);
        self::assertSame('Ada', $params['author']->name);
        self::assertTrue($params['advancedMetadata']->isProtected);
        self::assertSame([$highlight], $params['highlights']);
        self::assertTrue($params['isDraft']);
    }

    private function loader(
        ArticleRepository&MockObject $repository,
        UrlGeneratorInterface&MockObject $urlGenerator,
        ?RedisCacheService $redis = null,
        ?Converter $converter = null,
        ?HighlightService $highlightService = null,
        ?ContentAuthorAccessPolicy $authorAccess = null,
    ): ArticlePageLoader {
        $identityService = new NostrIdentityService(
            $this->createMock(Nip19DecoderInterface::class),
            $this->createMock(Nip19EncoderInterface::class),
        );

        $converter ??= $this->createMock(Converter::class);
        $converter->method('withLocalRendering')->willReturnCallback(static fn (callable $render): mixed => $render());

        return new ArticlePageLoader(
            $repository,
            $redis ?? $this->createMock(RedisCacheService::class),
            $converter,
            new NullLogger(),
            new NostrEventParser(),
            $identityService,
            $urlGenerator,
            new ArticleAccessService($identityService),
            $highlightService ?? $this->createMock(HighlightService::class),
            $authorAccess ?? $this->createMock(ContentAuthorAccessPolicy::class),
        );
    }

    private function viewer(string $identifier): UserInterface
    {
        return new class($identifier) implements UserInterface {
            public function __construct(private readonly string $identifier)
            {
            }

            public function getRoles(): array
            {
                return [];
            }

            public function eraseCredentials(): void
            {
            }

            public function getUserIdentifier(): string
            {
                return $this->identifier;
            }
        };
    }
}
