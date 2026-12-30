<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Bookshelf\BookContainingIndexes;
use App\Bookshelf\BookshelfIndexSource;
use App\Bookshelf\BookshelfIndex;
use App\Bookshelf\BookshelfReaderArticles;
use App\Bookshelf\BookshelfReaderContents;
use App\Controller\Bookshelf\IndexController;
use App\Entity\Article;
use App\Entity\Event;
use App\Entity\User;
use App\Repository\DeletedEventRepository;
use App\Repository\EventRepository;
use App\Repository\ArticleRepository;
use App\Repository\HiddenCoordinateRepository;
use App\Dto\UserMetadata;
use App\Service\Cache\RedisCacheService;
use App\Service\EventWorkspace\EventPresentationFactory;
use App\Service\EventWorkspace\AuthoredArticlePreview;
use App\Service\EventWorkspace\EventPreviewAccessPolicy;
use App\Service\EventWorkspace\EventWorkspaceSourceAdapter;
use App\Service\EventWorkspace\PublicationTocArticles;
use App\Service\EventWorkspace\PublicationChapterPreview;
use App\Service\EventWorkspace\PublicationTocPage;
use App\Service\EventWorkspace\PublicationTocSourceAccess;
use App\Service\EventWorkspace\PublicationTocTraversalSigner;
use App\Service\Graph\RecordIdentityService;
use App\Service\Magazine\PublicationIndexClassifier;
use App\Service\Nostr\NostrNip19Service;
use App\Service\Nostr\NostrEventVerifier;
use App\Service\Nostr\NostrKeyService;
use App\Service\Nostr\NostrIdentityService;
use App\Service\Nostr\NostrSigner;
use App\Service\Reader\ArticleAccessService;
use App\Service\Reader\ContentAuthorAccessPolicy;
use App\Service\UserMuteListService;
use App\Util\CommonMark\Converter;
use DecentNewsroom\NostrKernelBundle\Contract\Nip19\Nip19DecoderInterface;
use DecentNewsroom\NostrKernelBundle\Contract\Nip19\Nip19EncoderInterface;
use Innis\Nostr\Core\Infrastructure\Adapter\Secp256k1SignatureAdapter;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;
use Psr\Log\NullLogger;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Environment;

final class BookshelfIndexControllerTest extends TestCase
{
    private const ROOT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const CHILD = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const AUTHOR = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';
    private const FOREIGN = 'dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd';

    private EventRepository&MockObject $events;
    private DeletedEventRepository&MockObject $deletions;
    private HiddenCoordinateRepository&MockObject $hidden;
    private ContentAuthorAccessPolicy&MockObject $authors;
    private RedisCacheService&MockObject $profiles;
    private UserMetadata $cachedProfile;
    private EventPresentationFactory $presentations;
    private PublicationTocTraversalSigner $signer;
    private ArticleRepository&MockObject $articles;
    /** @var list<Article> */
    private array $articleTargets = [];

    /** @var array<string, Event> */
    private array $stored = [];
    /** @var array<string, mixed>|null */
    private ?array $captured = null;
    /** @var list<array{string, bool}> */
    private array $profileLookups = [];
    private ?string $template = null;

    protected function setUp(): void
    {
        $this->events = $this->createMock(EventRepository::class);
        $this->events->method('findOneBy')->willReturnCallback(function (array $criteria): ?Event {
            self::assertSame(['id', 'kind'], array_keys($criteria));
            self::assertSame(30040, $criteria['kind']);
            $event = $this->stored[$criteria['id']] ?? null;

            return $event?->getKind() === 30040 ? $event : null;
        });
        $this->events->expects(self::never())->method('findByNaddr');
        $this->deletions = $this->createMock(DeletedEventRepository::class);
        $this->deletions->expects(self::never())->method('findSuppressedEventIds');
        $this->hidden = $this->createMock(HiddenCoordinateRepository::class);
        $this->authors = $this->createMock(ContentAuthorAccessPolicy::class);
        $this->profiles = $this->createMock(RedisCacheService::class);
        $this->cachedProfile = new UserMetadata();
        $this->profiles->method('getMetadata')->willReturnCallback(function (string $pubkey, bool $refreshOnMiss): UserMetadata {
            $this->profileLookups[] = [$pubkey, $refreshOnMiss];

            return $this->cachedProfile;
        });
        $this->presentations = new EventPresentationFactory(new RecordIdentityService(), new NostrNip19Service());
        $this->signer = new PublicationTocTraversalSigner('bookshelf-test-secret');
        $this->articles = $this->createMock(ArticleRepository::class);
        $this->articles->method('findWorkspaceArticleMetadata')->willReturnCallback(function (array $targets): array {
            $result = [];
            foreach ($targets as $key => $target) {
                foreach ($this->articleTargets as $article) {
                    if ($article->getPubkey() === $target['pubkey'] && $article->getSlug() === $target['slug']
                        && ($target['eventId'] === null || $article->getEventId() === $target['eventId'])) {
                        $result[$key] = $article;
                        break;
                    }
                }
            }
            return $result;
        });
    }

    public function testRoutesArePublicReadOnlyAndUseExactIdentity(): void
    {
        foreach ([
            'redirectIndex' => 'bookshelf_index',
            'containingIndexes' => 'bookshelf_index_containing_indexes',
            'contents' => 'bookshelf_index_contents',
            'toc' => 'bookshelf_index_toc',
            'articlePreview' => 'bookshelf_index_article_preview',
        ] as $method => $name) {
            $reflection = new \ReflectionMethod(IndexController::class, $method);
            $route = $reflection->getAttributes(Route::class)[0]->newInstance();
            self::assertSame($name, $route->name);
            self::assertSame(['GET'], $route->methods);
            self::assertSame($method === 'redirectIndex' ? '[a-fA-F0-9]{64}' : '[0-9a-f]{64}', $route->requirements['eventId']);
            self::assertSame([], $reflection->getAttributes(\Symfony\Component\Security\Http\Attribute\IsGranted::class));
        }
    }

    public function testLegacyIndexRedirectsToExactReaderId(): void
    {
        $controller = $this->controller(renders: false);
        $router = $this->createMock(\Symfony\Component\Routing\Generator\UrlGeneratorInterface::class);
        $router->expects(self::once())->method('generate')
            ->with('bookshelf_read_native_fallback', ['id' => self::ROOT])
            ->willReturn('/bookshelf/' . self::ROOT);
        $container = new Container();
        $container->set('router', $router);
        $controller->setContainer($container);

        $response = $controller->redirectIndex(self::ROOT);
        self::assertSame(301, $response->getStatusCode());
        self::assertSame('/bookshelf/' . self::ROOT, $response->headers->get('Location'));
    }

    public function testRootShellDoesNotResolveOrEnrichChildrenAndFragmentPaginatesIndependently(): void
    {
        $tags = [['d', 'root']];
        for ($i = 0; $i < 51; ++$i) {
            $tags[] = ['a', '30040:' . self::FOREIGN . ':missing-' . $i];
        }
        $this->stored = [self::ROOT => $this->event(self::ROOT, self::AUTHOR, $tags)];
        $this->events->expects(self::never())->method('findReferencingEvents');
        $this->events->expects(self::exactly(2))->method('findPublicationIndexTargets')
            ->willReturn(['coordinates' => [], 'eventIds' => []]);
        $controller = $this->controller();
        $controller->show(self::ROOT, new Request(['page' => '2']), new PublicationIndexClassifier());
        self::assertArrayNotHasKey('tocPage', $this->captured);
        self::assertArrayNotHasKey('containingIndexes', $this->captured);
        self::assertSame(2, $this->captured['tocPageNumber']);

        $controller->contents(self::ROOT, new Request());
        $first = $this->captured['tocPage'];
        self::assertSame('bookshelf_index_contents', $first['routeName']);
        self::assertCount(50, $first['entries']);
        self::assertTrue($first['hasNext']);
        $controller->contents(self::ROOT, new Request(['page' => '2']));
        $second = $this->captured['tocPage'];
        self::assertSame($first['frameId'], $second['frameId']);
        self::assertSame([51], array_column(array_column($second['entries'], 'reference'), 'position'));
        self::assertTrue($second['hasPrevious']);
    }

    /** @dataProvider restrictedRootFragments */
    public function testRootFragmentReauthorizesSource(string $restriction, string $fragment): void
    {
        $event = $this->event(self::ROOT, self::AUTHOR, [['d', 'root']]);
        if ($restriction === 'scoped') {
            $event->setTags([['d', 'root'], ['h', 'private']]);
        }
        $this->stored = [self::ROOT => $event];
        $this->hidden->method('isHidden')->willReturn($restriction === 'hidden');
        if ($restriction === 'suppressed') {
            $this->authors->method('assertReadable')->willThrowException(new NotFoundHttpException());
        }
        $this->events->expects(self::never())->method('findReferencingEvents');
        $this->events->expects(self::never())->method('findPublicationIndexTargets');
        $this->expectException(NotFoundHttpException::class);
        $controller = $this->controller(authenticated: true, renders: false);
        if ($fragment === 'containing indexes') {
            $controller->containingIndexes(self::ROOT, $this->containingIndexes());
        } else {
            $controller->contents(self::ROOT, new Request());
        }
    }

    public static function restrictedRootFragments(): iterable
    {
        foreach (['hidden', 'scoped', 'suppressed'] as $restriction) {
            yield 'contents, ' . $restriction => [$restriction, 'contents'];
            yield 'containing indexes, ' . $restriction => [$restriction, 'containing indexes'];
        }
    }

    public function testForeignParentStaysInBookshelfAndNestedPinnedContentsCanExpand(): void
    {
        $coordinate = '30040:' . self::FOREIGN . ':same:slug';
        $parent = $this->event(self::ROOT, self::AUTHOR, [
            ['d', 'same:slug'], ['a', $coordinate, '', self::CHILD], ['a', $coordinate, '', self::CHILD],
        ]);
        $child = $this->event(self::CHILD, self::FOREIGN, [
            ['d', 'same:slug'], ['title', 'Pinned foreign index'],
            ['a', '30041:' . self::FOREIGN . ':first'],
            ['a', '30041:' . self::FOREIGN . ':second'],
            ['a', '30040:' . self::AUTHOR . ':same:slug', '', self::ROOT],
        ]);
        $this->stored = [self::ROOT => $parent, self::CHILD => $child];
        $this->events->expects(self::never())->method('findReferencingEvents');
        $this->events->expects(self::exactly(2))->method('findPublicationIndexTargets')
            ->willReturnCallback(function (array $coordinates, array $ids) use ($child, $parent): array {
                self::assertSame([], $coordinates);
                foreach ($ids as $id) {
                    self::assertContains($id, [self::ROOT, self::CHILD]);
                }

                return ['coordinates' => [], 'eventIds' => [self::CHILD => $child, self::ROOT => $parent]];
            });
        $controller = $this->controller();
        $response = $controller->show(self::ROOT, new Request(), new PublicationIndexClassifier());
        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($response->isRedirection());
        self::assertSame('bookshelf/index.html.twig', $this->template);
        self::assertFalse($this->captured['isBook']);
        self::assertSame(self::AUTHOR, $this->captured['presentation']->authorPubkey);
        self::assertSame('bookshelf.publication.chapters', $this->captured['tocHeading']);
        self::assertArrayNotHasKey('tocPage', $this->captured);
        $controller->contents(self::ROOT, new Request());
        $entries = $this->captured['tocPage']['entries'];
        self::assertSame([1, 2], array_column(array_column($entries, 'reference'), 'position'));
        self::assertSame(self::CHILD, $entries[0]['target']['eventId']);
        self::assertNotSame($entries[0]['nestedOccurrenceId'], $entries[1]['nestedOccurrenceId']);
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $response = $controller->toc(self::CHILD, new Request([
            'path' => implode(',', $entries[0]['nestedPath']),
            'occurrence' => $entries[0]['nestedOccurrenceId'],
            'coordinate' => $coordinate,
            'signature' => $entries[0]['nestedSignature'],
        ]));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('reader/reading_nook/_publication_toc.html.twig', $this->template);
        self::assertSame('bookshelf_index_toc', $this->captured['tocPage']['routeName']);
        self::assertSame(['first', 'second', 'same:slug'], array_column(
            array_column($this->captured['tocPage']['entries'], 'reference'), 'targetIdentifier',
        ));
        self::assertTrue($this->captured['tocPage']['entries'][2]['cycle']);
        self::assertNull($this->captured['tocPage']['entries'][2]['nestedOccurrenceId']);
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertSame([[self::AUTHOR, false]], $this->profileLookups);
    }

    public function testContainingIndexesFragmentLinksToCurrentParentsByExactEventId(): void
    {
        $childCoordinate = '30040:' . self::FOREIGN . ':nested';
        $parentCoordinate = '30040:' . self::AUTHOR . ':parent';
        $child = $this->event(self::CHILD, self::FOREIGN, [['d', 'nested'], ['title', 'Nested index']]);
        $parent = $this->event(self::ROOT, self::AUTHOR, [
            ['d', 'parent'], ['title', 'Parent index'], ['a', $childCoordinate, '', self::CHILD],
        ]);
        $this->stored = [self::CHILD => $child];
        $this->events->expects(self::once())->method('findReferencingEvents')
            ->with('a', $childCoordinate, [30040], 50, true)
            ->willReturn([$parent]);
        $this->events->expects(self::once())->method('findPublicationIndexTargets')
            ->with([$parentCoordinate], [])
            ->willReturn(['coordinates' => [$parentCoordinate => $parent], 'eventIds' => []]);

        $response = $this->controller(authenticated: true)->containingIndexes(self::CHILD, $this->containingIndexes());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('bookshelf/_containing_indexes.html.twig', $this->template);
        self::assertSame(self::CHILD, $this->captured['eventId']);
        self::assertSame([['title' => 'Parent index', 'eventId' => self::ROOT]], $this->captured['containingIndexes']);
        self::assertSame([], $this->profileLookups);
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function testContainingIndexesFragmentDoesNotExposeAHiddenParent(): void
    {
        $childCoordinate = '30040:' . self::AUTHOR . ':child';
        $parentCoordinate = '30040:' . self::FOREIGN . ':parent';
        $this->stored = [self::ROOT => $this->event(self::ROOT, self::AUTHOR, [['d', 'child']])];
        $parent = $this->event(self::CHILD, self::FOREIGN, [
            ['d', 'parent'], ['title', 'Hidden parent'], ['a', $childCoordinate],
        ]);
        $this->events->expects(self::once())->method('findReferencingEvents')
            ->with('a', $childCoordinate, [30040], 50, true)->willReturn([$parent]);
        $this->events->expects(self::once())->method('findPublicationIndexTargets')
            ->with([$parentCoordinate], [])
            ->willReturn(['coordinates' => [$parentCoordinate => $parent], 'eventIds' => []]);
        $this->hidden->method('isHidden')->willReturnMap([[$childCoordinate, false], [$parentCoordinate, true]]);

        $this->controller(authenticated: true)->containingIndexes(self::ROOT, $this->containingIndexes());

        self::assertSame([], $this->captured['containingIndexes']);
        self::assertStringNotContainsString('Hidden parent', serialize($this->captured));
    }

    public function testCollidingAuthorsAndOldExactRevisionsAreNotReplacedBySlug(): void
    {
        $this->stored = [
            self::ROOT => $this->event(self::ROOT, self::AUTHOR, [['d', 'same']]),
            self::CHILD => $this->event(self::CHILD, self::FOREIGN, [['d', 'same']]),
        ];
        $this->events->expects(self::never())->method('findPublicationIndexTargets');
        foreach ([self::ROOT => self::AUTHOR, self::CHILD => self::FOREIGN] as $id => $author) {
            $this->controller()->show($id, new Request(), new PublicationIndexClassifier());
            self::assertSame($id, $this->captured['presentation']->eventId);
            self::assertSame($author, $this->captured['presentation']->authorPubkey);
            self::assertTrue($this->captured['isBook']);
        }
    }

    /** @dataProvider authorMetadataCases */
    public function testDetailReadsOnlyLocalAuthorMetadata(?string $content, ?string $displayName, ?string $name): void
    {
        $this->stored = [
            self::ROOT => $this->event(self::ROOT, self::AUTHOR, [
                ['d', 'index'], ['title', 'Publication title'],
            ]),
        ];
        $metadataEvent = null;
        if ($content !== null) {
            $metadataEvent = new Event();
            $metadataEvent->setContent($content);
        }
        $this->events->expects(self::once())->method('findLatestMetadataByPubkey')
            ->with(self::AUTHOR)
            ->willReturn($metadataEvent);

        $this->controller()->show(self::ROOT, new Request(), new PublicationIndexClassifier());

        self::assertSame('Publication title', $this->captured['presentation']->title);
        self::assertSame($displayName, $this->captured['authorMetadata']->display_name);
        self::assertSame($name, $this->captured['authorMetadata']->name);
        self::assertSame($content === null ? [[self::AUTHOR, false]] : [], $this->profileLookups);
    }

    public function testMissingMetadataEventUsesCachedProfileWithoutRefresh(): void
    {
        $this->stored = [self::ROOT => $this->event(self::ROOT, self::AUTHOR, [['d', 'index']])];
        $this->cachedProfile = new UserMetadata(displayName: 'Cached author');

        $this->controller()->show(self::ROOT, new Request(), new PublicationIndexClassifier());

        self::assertSame('Cached author', $this->captured['authorMetadata']->display_name);
        self::assertSame([[self::AUTHOR, false]], $this->profileLookups);
    }

    public function testArticleLeavesUseArticlesHeading(): void
    {
        $this->stored = [
            self::ROOT => $this->event(self::ROOT, self::AUTHOR, [
                ['d', 'index'],
                ['a', '30023:' . self::FOREIGN . ':first'],
                ['a', '30023:' . self::FOREIGN . ':second'],
                ['a', 'invalid-address'],
            ]),
        ];

        $this->controller()->show(self::ROOT, new Request(), new PublicationIndexClassifier());

        self::assertSame('bookshelf.publication.articles', $this->captured['tocHeading']);
        self::assertSame(30023, $this->captured['presentation']->references[0]->targetKind);
    }

    public function testMixedArticleAndChapterLeavesUseGenericContentsHeading(): void
    {
        $this->stored = [
            self::ROOT => $this->event(self::ROOT, self::AUTHOR, [
                ['d', 'index'],
                ['a', '30023:' . self::FOREIGN . ':article'],
                ['a', '30041:' . self::FOREIGN . ':chapter'],
            ]),
        ];

        $this->controller()->show(self::ROOT, new Request(), new PublicationIndexClassifier());

        self::assertSame('bookshelf.publication.contents', $this->captured['tocHeading']);
    }

    public function testIndexDetailSeparatesFeaturedArticleFromItsIndexes(): void
    {
        $this->stored = [
            self::ROOT => $this->event(self::ROOT, self::AUTHOR, [
                ['d', 'index'],
                ['a', '30040:' . self::FOREIGN . ':first'],
                ['a', '30023:' . self::FOREIGN . ':featured'],
                ['a', '30040:' . self::FOREIGN . ':second'],
            ]),
        ];
        $this->events->expects(self::once())->method('findPublicationIndexTargets')
            ->willReturn(['coordinates' => [], 'eventIds' => []]);
        $this->events->expects(self::never())->method('findWorkspaceDriveArticleTargets');

        $this->controller()->show(self::ROOT, new Request(), new PublicationIndexClassifier());

        self::assertSame('bookshelf.publication.contents', $this->captured['tocHeading']);
        $this->controller()->contents(self::ROOT, new Request());
        self::assertSame(2, $this->captured['tocPage']['featuredEntry']['reference']->position);
        self::assertSame('featured', $this->captured['tocPage']['featuredEntry']['reference']->targetIdentifier);
        self::assertNull($this->captured['tocPage']['featuredEntry']['target']);
        self::assertSame([1, 3], array_column(
            array_column($this->captured['tocPage']['entries'], 'reference'), 'position',
        ));
    }

    public function testArticleMetadataIsAddedToRootAndNestedBookshelfPages(): void
    {
        $childCoordinate = '30040:' . self::FOREIGN . ':child';
        $this->stored = [
            self::ROOT => $this->event(self::ROOT, self::AUTHOR, [
                ['d', 'root'], ['a', $childCoordinate], ['a', '30023:' . self::FOREIGN . ':story'],
            ]),
            self::CHILD => $this->event(self::CHILD, self::FOREIGN, [
                ['d', 'child'], ['a', '30023:' . self::FOREIGN . ':story'],
            ]),
        ];
        $article = (new Article())->setEventId(str_repeat('e', 64))->setPubkey(self::FOREIGN)
            ->setKind(30023)->setSlug('story')->setCreatedAt(123);
        $article->setRaw(['tags' => [['d', 'story'], ['title', 'Story title'], ['summary', 'Story summary']]]);
        $this->events->method('findPublicationIndexTargets')
            ->willReturn(['coordinates' => [$childCoordinate => $this->stored[self::CHILD]], 'eventIds' => []]);
        $this->articleTargets = [$article];
        $controller = $this->controller();
        $controller->contents(self::ROOT, new Request());
        self::assertSame('Story title', $this->captured['tocPage']['featuredEntry']['target']['title']);
        self::assertNotNull($this->captured['tocPage']['featuredEntry']['chapterPreviewSignature']);
        self::assertTrue($this->captured['tocArticlePreviewEnabled']);
        $entry = $this->captured['tocPage']['entries'][0];

        $controller->toc(self::CHILD, new Request([
            'path' => implode(',', $entry['nestedPath']),
            'occurrence' => $entry['nestedOccurrenceId'],
            'coordinate' => $childCoordinate,
            'signature' => $entry['nestedSignature'],
        ]));
        self::assertSame('Story summary', $this->captured['tocPage']['entries'][0]['target']['summary']);
        self::assertNotNull($this->captured['tocPage']['entries'][0]['chapterPreviewSignature']);
    }

    public function testReaderResolvesSignedArticleOccurrencesFromArticleRepository(): void
    {
        $signer = new NostrSigner(Secp256k1SignatureAdapter::create());
        $raw = $signer->signWithPrivateKey(30023, [['d', 'story'], ['title', 'Signed story']],
            '# Article body', str_repeat('0', 63) . '1', 123)->toArray();
        $article = (new Article())->setEventId($raw['id'])->setPubkey($raw['pubkey'])
            ->setKind(30023)->setSlug('story')->setCreatedAt(123);
        $article->setRaw($raw);
        $metadata = clone $article;
        $metadata->setRaw(['tags' => $raw['tags']]);
        $this->articleTargets = [$metadata];
        $this->articles->method('findOneBy')->willReturn($article);
        $coordinate = '30023:' . $raw['pubkey'] . ':story';
        $blocked = false;
        $this->hidden->method('findHiddenCoordinates')->willReturnCallback(
            static function (array $coordinates) use (&$blocked): array { return $blocked ? $coordinates : []; },
        );
        $source = (object) ['id' => self::ROOT, 'tags' => [
            ['a', $coordinate], ['a', $coordinate], ['a', $coordinate, '', str_repeat('f', 64)],
            ['a', $coordinate, '', 'bad-pin'],
        ]];
        $books = $this->createMock(BookshelfIndex::class);
        $books->expects(self::never())->method('getEventsByIds');
        $books->expects(self::never())->method('getChapterRevisions');
        $converter = $this->createMock(Converter::class);
        $converter->method('withLocalRendering')->willReturnCallback(static fn (callable $render): mixed => $render());
        $converter->expects(self::once())->method('convertToHTML')->with('# Article body', 'markdown', 30023)
            ->willReturn('<h1>Article body</h1>');
        $reader = new BookshelfReaderContents($this->events, $this->authors, $this->hidden, new NullLogger(), $books,
            new \Symfony\Component\Cache\Adapter\ArrayAdapter(), new BookshelfReaderArticles($this->tocArticles(), $converter, new NullLogger()));

        $entries = $reader->level($source)['entries'];
        self::assertSame([true, true, false, false], array_column($entries, 'available'));
        self::assertSame([0, 1, 2, 3], array_column($entries, 'position'));
        self::assertSame(['<h1>Article body</h1>', '<h1>Article body</h1>'], [$entries[0]['html'], $entries[1]['html']]);
        self::assertTrue($entries[3]['invalid']);
        $blocked = true;
        self::assertSame([false, false, false, false], array_column($reader->level($source)['entries'], 'available'));
    }

    public function testArticlePreviewLoadsVerifiedProjectionWithoutAnEventRowAndRechecksAccess(): void
    {
        $signer = new NostrSigner(Secp256k1SignatureAdapter::create());
        $raw = $signer->signWithPrivateKey(30023, [
            ['d', 'story'], ['title', 'Signed story'],
        ], '# On demand', str_repeat('0', 63) . '1', 123)->toArray();
        $article = (new Article())->setEventId($raw['id'])->setPubkey($raw['pubkey'])
            ->setKind(30023)->setSlug('story')->setCreatedAt(123);
        $article->setRaw($raw);
        $metadata = clone $article;
        $metadata->setRaw(['tags' => $raw['tags']]);
        $this->articleTargets = [$metadata];
        $this->articles->method('findOneBy')->willReturn($article);
        $coordinate = '30023:' . $raw['pubkey'] . ':story';
        $this->stored = [self::ROOT => $this->event(self::ROOT, self::AUTHOR, [
            ['d', 'root'], ['a', $coordinate],
        ])];
        $this->events->expects(self::never())->method('findWorkspaceDriveArticleTargets');
        $this->events->expects(self::never())->method('findById');
        $blocked = false;
        $this->hidden->method('isHidden')->willReturnCallback(static function (string $value) use (&$blocked, $coordinate): bool {
            return $blocked && $value === $coordinate;
        });
        $controller = $this->controller();
        $controller->contents(self::ROOT, new Request());
        $entry = $this->captured['tocPage']['entries'][0];
        self::assertSame('Signed story', $entry['target']['title']);
        self::assertStringNotContainsString('On demand', serialize($this->captured));
        $request = new Request([
            'target' => $raw['id'], 'targetCoordinate' => $coordinate,
            'targetOccurrence' => $entry['chapterPreviewOccurrenceId'],
            'targetSignature' => $entry['chapterPreviewSignature'],
        ]);
        $preview = new PublicationChapterPreview(
            $this->events, $this->presentations,
            new PublicationTocSourceAccess($this->events, $this->presentations, $this->deletions, $this->hidden, $this->authors),
            $this->tocArticles(),
        );
        $converter = $this->createMock(Converter::class);
        $converter->method('withLocalRendering')->willThrowException(new \RuntimeException('conversion failed'));
        $response = $controller->articlePreview(self::ROOT, '1', $request, $preview, $converter, new NullLogger());
        self::assertSame('reader/reading_nook/_publication_chapter_preview.html.twig', $this->template);
        self::assertSame('# On demand', $this->captured['chapter']['content']);
        self::assertNull($this->captured['contentHtml']);
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));

        $tampered = clone $request;
        $tampered->query->set('target', str_repeat('f', 64));
        try {
            $controller->articlePreview(self::ROOT, '1', $tampered, $preview, $converter, new NullLogger());
            self::fail('A tampered target must not be previewed.');
        } catch (BadRequestHttpException) {
            self::assertTrue(true);
        }

        $blocked = true;
        $this->expectException(NotFoundHttpException::class);
        $controller->articlePreview(self::ROOT, '1', $request, $preview, $converter, new NullLogger());
    }

    public function testArticleOccurrencesPreserveDuplicatesPinsAndMissingTargets(): void
    {
        $id = str_repeat('e', 64);
        $coordinate = '30023:' . self::FOREIGN . ':story';
        $this->stored = [self::ROOT => $this->event(self::ROOT, self::AUTHOR, [
            ['d', 'root'], ['a', $coordinate], ['a', $coordinate, '', $id],
            ['a', $coordinate, '', str_repeat('f', 64)], ['a', $coordinate, '', 'bad-pin'],
        ])];
        $article = (new Article())->setEventId($id)->setPubkey(self::FOREIGN)
            ->setKind(30023)->setSlug('story')->setCreatedAt(123);
        $article->setRaw(['tags' => [['d', 'story'], ['title', 'Story']]]);
        $this->articleTargets = [$article];
        $this->controller()->contents(self::ROOT, new Request());
        $entries = $this->captured['tocPage']['entries'];
        self::assertSame(['available', 'available', 'missing', null], array_column($entries, 'targetResolution'));
        self::assertNotSame($entries[0]['chapterPreviewOccurrenceId'], $entries[1]['chapterPreviewOccurrenceId']);
        self::assertSame($id, $entries[1]['target']['eventId']);
        self::assertTrue($entries[3]['invalidVersionPin']);
        self::assertNull($entries[2]['target']);
        self::assertNull($entries[3]['target']);
    }

    public function testNestedArticlePreviewRechecksAncestorAndRejectsTamperedTraversal(): void
    {
        $childCoordinate = '30040:' . self::FOREIGN . ':child';
        $articleCoordinate = '30023:' . self::FOREIGN . ':story';
        $target = str_repeat('e', 64);
        $occurrence = str_repeat('f', 64);
        $targetOccurrence = hash('sha256', $occurrence . ':chapter:1:' . $target);
        $this->stored = [
            self::ROOT => $this->event(self::ROOT, self::AUTHOR, [['d', 'root']]),
            self::CHILD => $this->event(self::CHILD, self::FOREIGN, [['d', 'child'], ['a', $articleCoordinate]]),
        ];
        $this->hidden->method('isHidden')->willReturnCallback(
            static fn (string $coordinate): bool => $coordinate === '30040:' . self::AUTHOR . ':root',
        );
        $query = [
            'page' => '1', 'path' => self::ROOT, 'occurrence' => $occurrence,
            'coordinate' => $childCoordinate,
            'signature' => $this->signer->sign(self::CHILD, 1, [self::ROOT], $occurrence, $childCoordinate),
            'target' => $target, 'targetCoordinate' => $articleCoordinate,
            'targetOccurrence' => $targetOccurrence,
            'targetSignature' => $this->signer->sign($target, 1, [self::ROOT, self::CHILD], $targetOccurrence, $articleCoordinate),
        ];
        $preview = new PublicationChapterPreview(
            $this->events, $this->presentations,
            new PublicationTocSourceAccess($this->events, $this->presentations, $this->deletions, $this->hidden, $this->authors),
            $this->tocArticles(),
        );
        $converter = $this->createMock(Converter::class);
        $controller = $this->controller(renders: false);
        $tampered = $query;
        $tampered['signature'] = str_repeat('0', 64);
        try {
            $controller->articlePreview(self::CHILD, '1', new Request($tampered), $preview, $converter, new NullLogger());
            self::fail('A tampered traversal must not be previewed.');
        } catch (BadRequestHttpException) {
            self::assertTrue(true);
        }
        $this->expectException(NotFoundHttpException::class);
        $controller->articlePreview(self::CHILD, '1', new Request($query), $preview, $converter, new NullLogger());
    }

    public function testNestedBookshelfFragmentSeparatesAndPaginatesFeaturedArticle(): void
    {
        $childCoordinate = '30040:' . self::FOREIGN . ':child';
        $parent = $this->event(self::ROOT, self::AUTHOR, [['d', 'root'], ['a', $childCoordinate]]);
        $childTags = [['d', 'child']];
        for ($i = 1; $i <= 50; ++$i) {
            $childTags[] = ['a', '30040:' . self::AUTHOR . ':section-' . $i];
        }
        $childTags[] = ['a', '30023:' . self::FOREIGN . ':late-article', '', self::ROOT];
        $child = $this->event(self::CHILD, self::FOREIGN, $childTags);
        $this->stored = [self::ROOT => $parent, self::CHILD => $child];
        $this->events->expects(self::exactly(3))->method('findPublicationIndexTargets')
            ->willReturn(['coordinates' => [$childCoordinate => $child], 'eventIds' => []]);
        $this->events->expects(self::never())->method('findWorkspaceDriveArticleTargets');
        $controller = $this->controller();

        $controller->contents(self::ROOT, new Request());
        $parentEntry = $this->captured['tocPage']['entries'][0];
        $query = [
            'path' => implode(',', $parentEntry['nestedPath']),
            'occurrence' => $parentEntry['nestedOccurrenceId'],
            'coordinate' => $childCoordinate,
            'signature' => $parentEntry['nestedSignature'],
        ];
        $firstResponse = $controller->toc(self::CHILD, new Request($query));
        $firstPage = $this->captured['tocPage'];

        self::assertSame('reader/reading_nook/_publication_toc.html.twig', $this->template);
        self::assertSame('bookshelf_index_toc', $firstPage['routeName']);
        self::assertSame(51, $firstPage['featuredEntry']['reference']->position);
        self::assertSame(self::ROOT, $firstPage['featuredEntry']['reference']->versionEventId);
        self::assertNull($firstPage['featuredEntry']['target']);
        self::assertCount(49, $firstPage['entries']);
        self::assertSame(range(1, 49), array_column(array_column($firstPage['entries'], 'reference'), 'position'));
        self::assertTrue($firstPage['hasNext']);
        self::assertStringContainsString('no-store', (string) $firstResponse->headers->get('Cache-Control'));

        $query['page'] = '2';
        $query['signature'] = $firstPage['pageSignatures']['next'];
        $controller->toc(self::CHILD, new Request($query));
        $secondPage = $this->captured['tocPage'];

        self::assertSame($firstPage['frameId'], $secondPage['frameId']);
        self::assertSame(51, $secondPage['featuredEntry']['reference']->position);
        self::assertSame([50], array_column(array_column($secondPage['entries'], 'reference'), 'position'));
        self::assertSame(50, $secondPage['start']);
        self::assertTrue($secondPage['hasPrevious']);
        self::assertFalse($secondPage['hasNext']);
        self::assertTrue($this->signer->isValid(
            self::CHILD, 1, [self::ROOT], $query['occurrence'], $childCoordinate,
            $secondPage['pageSignatures']['previous'],
        ));
    }

    /** @return iterable<string, array{?string, ?string, ?string}> */
    public static function authorMetadataCases(): iterable
    {
        yield 'named profile' => ['{"display_name":"Jane","name":"jane"}', 'Jane', 'jane'];
        yield 'missing profile' => [null, null, null];
        yield 'malformed JSON' => ['{broken', null, null];
        yield 'malformed field' => ['{"display_name":[{}],"name":"Fallback"}', null, 'Fallback'];
    }

    /** @dataProvider restrictedChildren */
    public function testRestrictedChildrenKeepOccurrenceWithoutMetadata(string $restriction, bool $featured): void
    {
        $coordinate = '30040:' . self::FOREIGN . ':child';
        $child = $this->event(self::CHILD, self::FOREIGN, [
            ['d', $restriction === 'mismatched pin' ? 'wrong-child' : 'child'], ['title', 'Must not leak'],
        ]);
        if ($restriction === 'draft') {
            $child->setKind(30024);
        } elseif ($restriction === 'scoped') {
            $child->setTags([['d', 'child'], ['title', 'Must not leak'], ['h', 'members']]);
        }
        $this->stored = [
            self::ROOT => $this->event(self::ROOT, self::AUTHOR, [
                ['d', 'root'], ['a', $coordinate, '', self::CHILD],
                ...($featured ? [['a', '30023:' . self::FOREIGN . ':featured']] : []),
            ]),
        ];
        $this->events->expects(self::once())->method('findPublicationIndexTargets')->with([], [self::CHILD])
            ->willReturn(['coordinates' => [], 'eventIds' => $restriction === 'missing' ? [] : [self::CHILD => $child]]);
        $this->hidden->method('findHiddenCoordinates')->willReturn($restriction === 'hidden' ? [$coordinate] : []);
        $this->authors->method('suppressedPubkeys')->willReturn($restriction === 'suppressed' ? [self::FOREIGN] : []);

        $response = $this->controller(authenticated: true)->contents(self::ROOT, new Request());
        self::assertSame(200, $response->getStatusCode());
        $entries = $this->captured['tocPage']['entries'];
        self::assertCount(1, $entries);
        self::assertSame(1, $entries[0]['reference']->position);
        self::assertSame(self::CHILD, $entries[0]['reference']->versionEventId);
        self::assertSame('unavailable', $entries[0]['targetResolution']);
        self::assertNull($entries[0]['target']);
        self::assertNull($entries[0]['nestedOccurrenceId']);
        self::assertSame($featured ? 2 : null, $this->captured['tocPage']['featuredEntry']['reference']->position ?? null);
        self::assertNull($this->captured['tocPage']['featuredEntry']['target'] ?? null);
        self::assertStringNotContainsString('Must not leak', serialize($this->captured));
        self::assertStringNotContainsString('Do not process bodies', serialize($this->captured));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function restrictedChildren(): iterable
    {
        foreach (['hidden', 'suppressed', 'draft', 'missing', 'mismatched pin', 'scoped'] as $restriction) {
            yield $restriction => [$restriction, false];
            yield $restriction . ' with featured article' => [$restriction, true];
        }
    }

    /** @dataProvider restrictedSources */
    public function testSourcePolicyAppliesToDetailAndFragment(string $restriction, bool $fragment): void
    {
        $event = $this->event(self::CHILD, self::FOREIGN, [
            ['d', 'child'],
            ['a', '30040:' . self::AUTHOR . ':section'],
            ['a', '30023:' . self::FOREIGN . ':featured'],
        ]);
        if ($restriction === 'draft') {
            $event->setKind(30024);
        } elseif ($restriction === 'scoped') {
            $event->setTags([['d', 'child'], ['h', 'members']]);
        }
        $this->stored = [self::CHILD => $event, self::ROOT => $this->event(self::ROOT, self::AUTHOR, [
            ['d', 'root'], ...($restriction === 'scoped ancestor' ? [['h']] : []),
        ])];
        $this->hidden->method('isHidden')->willReturnCallback(
            static fn (string $coordinate): bool => $restriction === 'hidden'
                || ($restriction === 'ancestor' && $coordinate === '30040:' . self::AUTHOR . ':root'),
        );
        if ($restriction === 'suppressed') {
            $this->authors->method('assertReadable')->willThrowException(new NotFoundHttpException());
        }
        $this->events->expects(self::never())->method('findReferencingEvents');
        $this->events->expects(self::never())->method('findPublicationIndexTargets');
        $this->events->expects(self::never())->method('findLatestMetadataByPubkey');
        $this->profiles->expects(self::never())->method('getMetadata');
        $controller = $this->controller(true, false);
        $this->expectException(NotFoundHttpException::class);
        if ($fragment) {
            $controller->toc(self::CHILD, $this->signedRequest());
        } else {
            $controller->show(self::CHILD, new Request(), new PublicationIndexClassifier());
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function restrictedSources(): iterable
    {
        foreach (['draft', 'hidden', 'suppressed', 'scoped'] as $restriction) {
            yield $restriction . ' detail' => [$restriction, false];
            yield $restriction . ' fragment' => [$restriction, true];
        }
        yield 'ancestor policy changed' => ['ancestor', true];
        yield 'scoped ancestor' => ['scoped ancestor', true];
    }

    /**
     * @dataProvider invalidTraversal
     * @param array<string, mixed> $query
     */
    public function testInvalidTraversalCannotReadSources(array $query): void
    {
        $this->events->expects(self::never())->method('findOneBy');
        $this->expectException(BadRequestHttpException::class);
        $this->controller(renders: false)->toc(self::CHILD, new Request($query));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidTraversal(): iterable
    {
        yield 'empty' => [[]];
        yield 'array' => [['path' => [self::ROOT]]];
        yield 'unsigned' => [['path' => self::ROOT, 'occurrence' => self::ROOT, 'coordinate' => '30040:' . self::FOREIGN . ':child', 'signature' => self::ROOT]];
        yield 'depth' => [['path' => implode(',', array_fill(0, 6, self::ROOT)), 'occurrence' => self::ROOT, 'coordinate' => 'x', 'signature' => self::ROOT]];
    }

    public function testSignedCoordinateMismatchCannotRenderOrFallBack(): void
    {
        $this->stored = [
            self::ROOT => $this->event(self::ROOT, self::AUTHOR, [['d', 'root']]),
            self::CHILD => $this->event(self::CHILD, self::AUTHOR, [['d', 'child']]),
        ];
        $this->expectException(NotFoundHttpException::class);
        $this->controller(renders: false)->toc(self::CHILD, $this->signedRequest());
    }

    public function testExpansionRollbackDisablesOnlyFragment(): void
    {
        $this->expectException(NotFoundHttpException::class);
        $this->controller(renders: false, enabled: false)->toc(self::CHILD, new Request());
    }

    public function testSignedCycleCannotRenderSourceAgain(): void
    {
        $this->stored = [self::CHILD => $this->event(self::CHILD, self::FOREIGN, [['d', 'child']])];
        $coordinate = '30040:' . self::FOREIGN . ':child';
        $this->expectException(NotFoundHttpException::class);
        $this->controller(renders: false)->toc(self::CHILD, new Request([
            'path' => self::CHILD, 'occurrence' => self::ROOT, 'coordinate' => $coordinate,
            'signature' => $this->signer->sign(self::CHILD, 1, [self::CHILD], self::ROOT, $coordinate),
        ]));
    }

    private function signedRequest(): Request
    {
        $coordinate = '30040:' . self::FOREIGN . ':child';

        return new Request([
            'path' => self::ROOT, 'occurrence' => self::ROOT, 'coordinate' => $coordinate,
            'signature' => $this->signer->sign(self::CHILD, 1, [self::ROOT], self::ROOT, $coordinate),
        ]);
    }

    private function controller(bool $authenticated = false, bool $renders = true, bool $enabled = true): IndexController
    {
        $identities = new RecordIdentityService();
        $tocArticles = $this->tocArticles();
        $controller = new IndexController(
            new BookshelfIndexSource($this->events, $this->presentations, $this->authors, $this->hidden),
            $this->presentations,
            new PublicationTocPage(
                new EventWorkspaceSourceAdapter($identities), $this->presentations, $this->events,
                $this->deletions, $this->authors, $this->hidden, $this->signer,
                articles: $tocArticles,
            ),
            $this->signer, $this->events, $this->profiles,
            $enabled,
        );
        $container = new Container();
        $storage = new TokenStorage();
        if ($authenticated) {
            $user = new User();
            $user->setNpub(PublicKey::fromHex(self::AUTHOR)->toBech32());
            $storage->setToken(new UsernamePasswordToken($user, 'main', ['ROLE_USER']));
        }
        $container->set('security.token_storage', $storage);
        $twig = $this->createMock(Environment::class);
        $twig->expects($renders ? self::atLeastOnce() : self::never())->method('render')
            ->willReturnCallback(function (string $template, array $parameters): string {
                $this->template = $template;
                $this->captured = $parameters;

                return 'bookshelf-index';
            });
        $container->set('twig', $twig);
        $controller->setContainer($container);

        return $controller;
    }

    private function tocArticles(): PublicationTocArticles
    {
        $identities = new RecordIdentityService();
        $logger = new NullLogger();
        $access = new EventPreviewAccessPolicy(
            $this->authors, $this->deletions, $this->hidden, $identities, $this->createStub(Security::class),
            $this->createStub(UserMuteListService::class), new NostrKeyService(), $logger,
            new ArticleAccessService(new NostrIdentityService(
                $this->createStub(Nip19DecoderInterface::class), $this->createStub(Nip19EncoderInterface::class),
            )),
        );
        return new PublicationTocArticles(
            $this->articles, $access, new AuthoredArticlePreview($this->presentations),
            new NostrEventVerifier(new NostrSigner(Secp256k1SignatureAdapter::create())), $logger,
        );
    }

    private function containingIndexes(): BookContainingIndexes
    {
        return new BookContainingIndexes($this->events, $this->presentations, $this->authors, $this->hidden);
    }

    /** @param list<list<string>> $tags */
    private function event(string $id, string $author, array $tags): Event
    {
        $event = new Event();
        $event->setId($id);
        $event->setPubkey($author);
        $event->setKind(30040);
        $event->setTags($tags);
        $event->setContent('<script>Do not process bodies</script>');
        $event->setCreatedAt(123);

        return $event;
    }
}
