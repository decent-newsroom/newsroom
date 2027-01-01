<?php

declare(strict_types=1);

namespace App\Tests\Unit\Bookshelf;

use App\Bookshelf\BookshelfIndex;
use App\Bookshelf\BookContainingIndexes;
use App\Bookshelf\BookshelfReaderContents;
use App\Bookshelf\BookshelfBookPresentation;
use App\Bookshelf\BookshelfReaderTraversalSigner;
use App\Controller\Bookshelf\BookshelfReadController;
use App\Entity\Event;
use App\Repository\EventRepository;
use App\Repository\HiddenCoordinateRepository;
use App\Service\Reader\ContentAuthorAccessPolicy;
use App\Service\EventWorkspace\EventPresentationFactory;
use App\Service\Graph\RecordIdentityService;
use App\Service\Nostr\NostrNip19Service;
use App\Util\CommonMark\Converter;
use AsciiDocConverter;
use DecentNewsroom\BookshelfBundle\Contract\DirectoryEventStoreInterface;
use DecentNewsroom\BookshelfBundle\Service\Bookshelf\BookshelfDirectoryService;
use DecentNewsroom\BookshelfBundle\Service\Mercury\Exception\MercuryApiException;
use DecentNewsroom\BookshelfBundle\Service\Mercury\Model\MercuryEvent;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class BookshelfReaderContentsTest extends TestCase
{
    /** @dataProvider rootReaderKinds */
    public function testReaderControllerRendersDirectChaptersAndLeavesNestedIndexesClosed(?int $kind, string $childIdentifier = 'child', string $rootIdentifier = 'book'): void
    {
        $pubkey = str_repeat('a', 64);
        $tags = $kind === null ? [['title', 'Metadata only']] : [['a', "$kind:$pubkey:$childIdentifier"]];
        $tags[] = ['s', 'https://www.gutenberg.org/ebooks/1342'];
        $root = $this->entity($this->event('b', $pubkey, 30040, $rootIdentifier, $tags));
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::once())->method('findByIds')->willReturn([$root->getId() => $root]);
        $events->expects(self::never())->method('findPublicationIndexTargets');
        $api = $this->createMock(BookshelfIndex::class);
        if ($kind === 30041) {
            $chapter = $this->event('c', $pubkey, 30041, $childIdentifier, [['s', 'https://example.test/chapter']], 'Chapter body');
            $api->expects(self::once())->method('getChapterRevisions')
                ->with([['pubkey' => $pubkey, 'identifier' => $childIdentifier]])->willReturn([$chapter]);
        } else {
            $api->expects(self::never())->method('getChapterRevisions');
        }
        if ($kind === 30040) {
            $part = $this->event('c', $pubkey, 30040, $childIdentifier, [['title', 'Signed index title']], 'Index intro');
            $api->expects(self::once())->method('getPublicationRevisions')
                ->with([['pubkey' => $pubkey, 'identifier' => $childIdentifier]])->willReturn([$part]);
        } else {
            $api->expects(self::never())->method('getPublicationRevisions');
        }
        $logger = $this->createStub(LoggerInterface::class);
        $contents = new BookshelfReaderContents(
            $events, $this->createStub(ContentAuthorAccessPolicy::class),
            $this->createStub(HiddenCoordinateRepository::class),
            $logger, $api,
        );
        $controller = new BookshelfReadController();
        $container = new Container();
        $container->set('security.token_storage', new TokenStorage());
        $twig = $this->createMock(Environment::class);
        $twig->expects(self::once())->method('render')->willReturnCallback(
            static function (string $template, array $parameters) use ($rootIdentifier, $pubkey, $kind): string {
                self::assertSame('bookshelf/read_nested.html.twig', $template);
                self::assertArrayHasKey('contents', $parameters);
                self::assertSame($kind === 30041 ? '<p>Body</p>' : null, $parameters['contents']['entries'][0]['html'] ?? null);
                if ($kind === 30040) {
                    self::assertSame('Signed index title', $parameters['contents']['entries'][0]['title']);
                    self::assertNull($parameters['contents']['entries'][0]['content']);
                }
                self::assertSame("30040:$pubkey:$rootIdentifier", $parameters['book']['coordinate']);
                return 'reader shell';
            },
        );
        $container->set('twig', $twig);
        $controller->setContainer($container);
        $converter = $this->createMock(AsciiDocConverter::class);
        $converter->expects($kind === 30041 ? self::once() : self::never())->method('convert')->willReturn('<p>Body</p>');
        $api->expects(self::never())->method('getEvent');
        $response = $controller->read(
            $root->getId(), new Request(), new BookshelfBookPresentation(),
            $contents, new BookshelfDirectoryService($this->createStub(DirectoryEventStoreInterface::class)), $logger,
            new BookshelfReaderTraversalSigner('test-secret'), $converter,
        );
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public static function rootReaderKinds(): iterable
    {
        yield 'flat chapter' => [30041];
        yield 'nested index' => [30040];
        yield 'empty chapter identifier' => [30041, ''];
        yield 'empty root identifier and no children' => [null, '', ''];
        yield 'metadata-only index' => [null];
    }

    public function testContentsBatchesDirectChaptersAndPreservesSignedOccurrences(): void
    {
        $pubkey = str_repeat('a', 64);
        $other = str_repeat('b', 64);
        $tags = [
            ['a', "30041:$pubkey:first"],
            ['a', "30040:$pubkey:nested"],
            ['a', "30041:$pubkey:first"],
            ['a', "30041:$pubkey:pinned", '', str_repeat('f', 64)],
            ['a', "30041:$pubkey:invalid", '', 'invalid-pin'],
            ['a', "30041:$pubkey:last"],
            ['a', "30040:$other:another-index"],
            ['a', "30040:$pubkey:nested", '', str_repeat('1', 64)],
        ];
        $root = $this->entity($this->event('b', $pubkey, 30040, 'book', $tags));
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::once())->method('findByIds')->with([$root->getId()])->willReturn([$root->getId() => $root]);
        $events->expects(self::never())->method('findPublicationIndexTargets');
        $api = $this->createMock(BookshelfIndex::class);
        $api->expects(self::once())->method('getChapterRevisions')->with([
            ['pubkey' => $pubkey, 'identifier' => 'first'],
            ['pubkey' => $pubkey, 'identifier' => 'last'],
        ])->willReturn([
            $this->event('d', $pubkey, 30041, 'last', [], 'Last chapter'),
            $this->event('c', $pubkey, 30041, 'first', [], 'First chapter'),
        ]);
        $api->expects(self::once())->method('getPublicationRevisions')->with([
            ['pubkey' => $pubkey, 'identifier' => 'nested'],
            ['pubkey' => $other, 'identifier' => 'another-index'],
        ])->willReturn([
            $this->event('2', $other, 30040, 'another-index', [['title', 'Another index']]),
            $this->event('3', $pubkey, 30040, 'nested', [['title', 'Current index']], 'Nested intro'),
        ]);
        $api->expects(self::once())->method('getPublicationEventsByIds')->with([str_repeat('1', 64)])
            ->willReturn([$this->event('1', $pubkey, 30040, 'nested', [['title', 'Pinned index']])]);
        $api->expects(self::once())->method('getEventsByIds')->with([str_repeat('f', 64)])
            ->willReturn([$this->event('f', $pubkey, 30041, 'pinned', [], 'Pinned chapter')]);
        $logger = $this->createStub(LoggerInterface::class);
        $reader = new BookshelfReaderContents(
            $events, $this->createStub(ContentAuthorAccessPolicy::class),
            $this->createStub(HiddenCoordinateRepository::class),
            $logger, $api, new ArrayAdapter(),
        );
        $signer = new BookshelfReaderTraversalSigner('test-secret');
        $container = new Container();
        $container->set('security.token_storage', new TokenStorage());
        $twig = $this->createMock(Environment::class);
        $twig->expects(self::once())->method('render')->willReturnCallback(
            static function (string $template, array $parameters) use ($signer, $root): string {
                self::assertSame('bookshelf/_reader_contents.html.twig', $template);
                $entries = $parameters['contents']['entries'];
                self::assertSame(['first', 'Current index', 'first', 'pinned', 'invalid', 'last', 'Another index', 'Pinned index'], array_column($entries, 'title'));
                self::assertSame(range(1, 8), array_column($entries, 'position'));
                self::assertSame([true, true, true, true, false, true, true, true], array_column($entries, 'available'));
                self::assertNull($entries[1]['content']);
                self::assertTrue($entries[4]['invalid']);
                self::assertSame(['<p>First chapter</p>', '<p>First chapter</p>', '<pre>Pinned chapter</pre>', '<p>Last chapter</p>'], array_column($entries, 'html'));
                self::assertTrue($signer->isValid($root->getId(), [2], [], $parameters['childSignatures'][2]));

                return 'complete level';
            },
        );
        $container->set('twig', $twig);
        $controller = new BookshelfReadController();
        $controller->setContainer($container);
        $converter = $this->createMock(AsciiDocConverter::class);
        $converter->expects(self::exactly(3))->method('convert')->willReturnCallback(static fn (string $text): string => match ($text) {
            'Pinned chapter' => throw new \RuntimeException('Conversion failed'),
            default => '<p>' . $text . '</p>',
        });
        $response = $controller->contents($root->getId(), new Request(), $reader, $signer, $converter, $logger);
        self::assertSame('complete level', $response->getContent());
    }

    public function testLargeLevelKeepsItsOrderWhenAnElasticsearchBatchFails(): void
    {
        $pubkey = str_repeat('a', 64);
        $identifiers = array_map(static fn (int $i): string => 'chapter-' . $i, range(1, 201));
        $source = $this->event('b', $pubkey, 30040, 'book', array_map(
            static fn (string $identifier): array => ['a', "30041:$pubkey:$identifier"],
            $identifiers,
        ));
        $chapter = $this->event('c', $pubkey, 30041, 'chapter-201', [], 'Last chapter');
        $calls = 0;
        $books = $this->createMock(BookshelfIndex::class);
        $books->expects(self::exactly(3))->method('getChapterRevisions')->willReturnCallback(
            static function (array $coordinates) use (&$calls, $chapter, $pubkey): array {
                ++$calls;
                self::assertCount($calls === 3 ? 1 : 100, $coordinates);
                self::assertSame(['pubkey' => $pubkey, 'identifier' => 'chapter-' . (100 * ($calls - 1) + 1)], $coordinates[0]);

                return match ($calls) {
                    1 => [],
                    2 => throw new MercuryApiException('Books index temporarily unavailable'),
                    3 => [$chapter],
                };
            },
        );
        $reader = $this->service($books);

        $entries = $reader->level((object) $source->toArray())['entries'];

        self::assertCount(201, $entries);
        self::assertNull($entries[100]['content']);
        self::assertSame('Last chapter', $entries[200]['content']);
    }

    public function testChapterRequestResolvesAndConvertsOnlyItsOwnOccurrence(): void
    {
        $pubkey = str_repeat('a', 64);
        $tags = [];
        for ($i = 1; $i <= 6; ++$i) {
            $tags[] = ['a', "30041:$pubkey:chapter-$i"];
        }
        $root = $this->entity($this->event('b', $pubkey, 30040, 'book', $tags));
        $chapter = $this->event('c', $pubkey, 30041, 'chapter-6', [['title', 'Sixth']], 'Body six');
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::once())->method('findByIds')->willReturn([$root->getId() => $root]);
        $events->expects(self::never())->method('findPublicationIndexTargets');
        $api = $this->createMock(BookshelfIndex::class);
        $api->expects(self::once())->method('getChapterRevisions')
            ->with([['pubkey' => $pubkey, 'identifier' => 'chapter-6']])->willReturn([$chapter]);
        $logger = $this->createStub(LoggerInterface::class);
        $reader = new BookshelfReaderContents(
            $events, $this->createStub(ContentAuthorAccessPolicy::class),
            $this->createStub(HiddenCoordinateRepository::class),
            $logger, $api,
        );
        $controller = new BookshelfReadController();
        $container = new Container();
        $container->set('security.token_storage', new TokenStorage());
        $twig = $this->createMock(Environment::class);
        $twig->expects(self::once())->method('render')->willReturnCallback(
            static function (string $template, array $parameters): string {
                self::assertSame('bookshelf/_reader_chapter.html.twig', $template);
                self::assertSame([], $parameters['path']);
                self::assertSame(6, $parameters['position']);
                self::assertSame('Sixth', $parameters['chapter']['title']);
                self::assertSame('<p>Six</p>', $parameters['chapter']['html']);
                return 'chapter six';
            },
        );
        $container->set('twig', $twig);
        $controller->setContainer($container);
        $converter = $this->createMock(AsciiDocConverter::class);
        $converter->expects(self::once())->method('convert')->with('Body six')->willReturn('<p>Six</p>');
        $signer = new BookshelfReaderTraversalSigner('test-secret');
        $response = $controller->chapter(
            $root->getId(), 6, new Request(['signature' => $signer->signChapter($root->getId(), [], [], 6)]),
            $reader, $signer, $converter, $logger,
        );
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function testChapterSignatureCannotBeReusedForAnotherOccurrence(): void
    {
        $id = str_repeat('b', 64);
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::never())->method('findByIds');
        $events->expects(self::never())->method('findPublicationIndexTargets');
        $reader = new BookshelfReaderContents(
            $events,
            $this->createStub(ContentAuthorAccessPolicy::class),
            $this->createStub(HiddenCoordinateRepository::class), $this->createStub(LoggerInterface::class),
            $this->createStub(BookshelfIndex::class),
        );
        $signer = new BookshelfReaderTraversalSigner('test-secret');
        $converter = $this->createMock(AsciiDocConverter::class);
        $converter->expects(self::never())->method('convert');
        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        (new BookshelfReadController())->chapter(
            $id, 2, new Request(['signature' => $signer->signChapter($id, [], [], 1)]),
            $reader, $signer, $converter, $this->createStub(LoggerInterface::class),
        );
    }

    public function testChapterRequestReauthorizesRootBeforeResolvingAnyTarget(): void
    {
        $pubkey = str_repeat('a', 64);
        $root = $this->entity($this->event('b', $pubkey, 30040, 'book', [['a', "30041:$pubkey:chapter"]]));
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::once())->method('findByIds')->willReturn([$root->getId() => $root]);
        $events->expects(self::never())->method('findPublicationIndexTargets');
        $authors = $this->createStub(ContentAuthorAccessPolicy::class);
        $authors->method('suppressedPubkeys')->willReturn([$pubkey]);
        $reader = new BookshelfReaderContents(
            $events,
            $authors, $this->createStub(HiddenCoordinateRepository::class),
            $this->createStub(LoggerInterface::class), $this->createStub(BookshelfIndex::class),
        );
        $container = new Container();
        $container->set('security.token_storage', new TokenStorage());
        $twig = $this->createMock(Environment::class);
        $twig->expects(self::once())->method('render')->willReturnCallback(static function (string $template, array $parameters): string {
            self::assertNull($parameters['chapter']);
            return 'unavailable';
        });
        $container->set('twig', $twig);
        $controller = new BookshelfReadController();
        $controller->setContainer($container);
        $signer = new BookshelfReaderTraversalSigner('test-secret');
        $converter = $this->createMock(AsciiDocConverter::class);
        $converter->expects(self::never())->method('convert');
        $controller->chapter(
            $root->getId(), 1, new Request(['signature' => $signer->signChapter($root->getId(), [], [], 1)]),
            $reader, $signer, $converter, $this->createStub(LoggerInterface::class),
        );
    }

    public function testLegacyChapterFrameAndIndexBodyStillRender(): void
    {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 3) . '/templates'), ['strict_variables' => true]);
        $twig->addFilter(new TwigFilter('trans', static fn (string $key): string => $key));
        $rootId = str_repeat('b', 64);
        $html = $twig->render('bookshelf/_reader_chapter.html.twig', [
            'rootId' => $rootId, 'path' => [], 'position' => 6,
            'chapter' => ['title' => 'Chapter six', 'summary' => 'Summary', 'html' => '<p>Body</p>'],
        ]);
        $crawler = new Crawler($html);
        self::assertCount(1, $crawler->filter('turbo-frame#bookshelf-chapter-' . $rootId . '-root-6'));
        self::assertSame('Chapter six', $crawler->filter('h2')->text());
        self::assertSame('Body', $crawler->filter('.bookshelf-chapter__content')->text());

        $html = $twig->render('bookshelf/_reader_chapter.html.twig', [
            'rootId' => $rootId, 'path' => [3, 5], 'position' => -1, 'chapter' => ['html' => '<p>Introduction</p>'],
        ]);
        $crawler = new Crawler($html);
        self::assertCount(1, $crawler->filter('turbo-frame#bookshelf-chapter-' . $rootId . '-3-5--1'));
        self::assertSame('Introduction', $crawler->filter('.bookshelf-chapter__content')->text());
        self::assertCount(0, $crawler->filter('h2'));
    }

    public function testSeparateChapterRequestBindsOpenedIndexRevisionAndRejectsTampering(): void
    {
        $pubkey = str_repeat('a', 64);
        $root = $this->entity($this->event('b', $pubkey, 30040, 'book', [['a', "30040:$pubkey:part"]]));
        $tags = array_fill(0, 6, ['a', "30041:$pubkey:section"]);
        $old = $this->event('c', $pubkey, 30040, 'part', $tags, 'Index introduction');
        $new = $this->event('d', $pubkey, 30040, 'part', [['a', "30040:$pubkey:new"]]);
        $chapter = $this->event('e', $pubkey, 30041, 'section', [], 'Section body');
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::exactly(2))->method('findByIds')->with([$root->getId()])->willReturn([$root->getId() => $root]);
        $events->expects(self::never())->method('findPublicationIndexTargets');
        $api = $this->createMock(BookshelfIndex::class);
        $api->expects(self::once())->method('getPublicationRevisions')
            ->with([['pubkey' => $pubkey, 'identifier' => 'part']])->willReturn([$old]);
        $api->expects(self::once())->method('getPublicationEventsByIds')->with([$old->id])->willReturn([$old]);
        $api->expects(self::exactly(2))->method('getChapterRevisions')
            ->with([['pubkey' => $pubkey, 'identifier' => 'section']])->willReturn([$chapter]);
        $authors = $this->createMock(ContentAuthorAccessPolicy::class);
        $authors->expects(self::exactly(4))->method('suppressedPubkeys')->with([$pubkey])->willReturn([]);
        $hidden = $this->createMock(HiddenCoordinateRepository::class);
        $hidden->expects(self::exactly(4))->method('findHiddenCoordinates')
            ->withConsecutive(
                [["30040:$pubkey:book", "30040:$pubkey:part"]],
                [["30041:$pubkey:section"]],
                [["30040:$pubkey:book", "30040:$pubkey:part"]],
                [["30041:$pubkey:section"]],
            )->willReturn([]);
        $logger = $this->createStub(LoggerInterface::class);
        $reader = new BookshelfReaderContents(
            $events,
            $authors, $hidden, $logger, $api, new ArrayAdapter(),
        );
        $captured = [];
        $twig = $this->createMock(Environment::class);
        $twig->method('render')->willReturnCallback(static function (string $template, array $parameters) use (&$captured): string {
            $captured = $parameters;
            return 'fragment';
        });
        $container = new Container();
        $container->set('security.token_storage', new TokenStorage());
        $container->set('twig', $twig);
        $controller = new BookshelfReadController();
        $controller->setContainer($container);
        $signer = new BookshelfReaderTraversalSigner('test-secret');
        $converter = $this->createMock(AsciiDocConverter::class);
        $converter->expects(self::exactly(2))->method('convert')
            ->willReturnCallback(static fn (string $content): string => match ($content) {
                'Section body' => '<p>Section</p>',
                'Index introduction' => '<p>Introduction</p>',
            });
        $controller->contents($root->getId(), new Request([
            'path' => '1', 'signature' => $signer->sign($root->getId(), [1], []),
        ]), $reader, $signer, $converter, $logger);
        self::assertSame([$old->id], $captured['revisions']);
        self::assertCount(6, $captured['contents']['entries']);
        self::assertSame(array_fill(0, 6, '<p>Section</p>'), array_column($captured['contents']['entries'], 'html'));
        self::assertSame('<p>Introduction</p>', $captured['indexBody']);
        $signature = $signer->signChapter($root->getId(), [1], [$old->id], 6);
        $controller->chapter($root->getId(), 6, new Request([
            'path' => '1', 'revisions' => $old->id, 'signature' => $signature,
        ]), $reader, $signer, $converter, $logger);
        self::assertSame($chapter->id, $captured['chapter']['id']);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        $controller->chapter($root->getId(), 6, new Request([
            'path' => '1', 'revisions' => $new->id, 'signature' => $signature,
        ]), $reader, $signer, $converter, $logger);
    }

    public function testOneChapterBatchCanSpanAuthorsAndMatchEmptyIdentifiers(): void
    {
        $authors = array_map(static fn (int $i): string => str_repeat((string) $i, 64), range(1, 5));
        $tags = [];
        foreach ($authors as $i => $author) {
            $tags[] = ['a', '30041:' . $author . ':' . ($i === 4 ? '' : 'chapter-' . $i)];
        }
        $root = (object) $this->event('b', str_repeat('a', 64), 30040, 'book', $tags)->toArray();
        $api = $this->createMock(BookshelfIndex::class);
        $expected = [];
        foreach ($authors as $i => $author) {
            $expected[] = ['pubkey' => $author, 'identifier' => $i === 4 ? '' : 'chapter-' . $i];
        }
        $api->expects(self::once())->method('getChapterRevisions')->with($expected)->willReturn([]);
        $page = $this->service($api)->level($root);
        self::assertCount(5, $page['entries']);
    }

    public function testBoundNestedAncestryRechecksPinsCoordinatesAndVisibility(): void
    {
        $pubkey = str_repeat('a', 64);
        $root = $this->event('b', $pubkey, 30040, 'book', [['a', "30040:$pubkey:part", '', str_repeat('c', 64)]]);
        $part = $this->event('c', $pubkey, 30040, 'part', [['a', "30040:$pubkey:leaf"]]);
        $leaf = $this->event('d', $pubkey, 30040, 'leaf');
        $api = $this->createStub(BookshelfIndex::class);
        $api->method('getPublicationEventsByIds')->willReturnCallback(static fn (array $ids): array =>
            in_array(str_repeat('c', 64), $ids, true) ? [$part] : [$leaf]);
        $reader = $this->service($api);
        $resolved = [];
        self::assertNotNull($reader->indexAtPath((object) $root->toArray(), [1, 1], [
            str_repeat('c', 64), str_repeat('d', 64),
        ], $resolved));
        self::assertSame([str_repeat('c', 64), str_repeat('d', 64)], $resolved);
        self::assertNull($reader->indexAtPath((object) $root->toArray(), [1], [str_repeat('d', 64)]));
    }

    public function testReaderSelectsLowestIdAmongRevisionsWithTheSameTimestamp(): void
    {
        $pubkey = str_repeat('a', 64);
        $root = (object) $this->event('b', $pubkey, 30040, 'book', [['a', "30041:$pubkey:section"]])->toArray();
        $laterId = $this->event('e', $pubkey, 30041, 'section', [], 'later ID');
        $lowerId = $this->event('c', $pubkey, 30041, 'section', [], 'lower ID');
        $api = $this->createStub(BookshelfIndex::class);
        $api->method('getChapterRevisions')->willReturn([$laterId, $lowerId]);
        $entries = $this->service($api)->level($root)['entries'];
        self::assertSame(str_repeat('c', 64), $entries[0]['id']);
        self::assertSame('lower ID', $entries[0]['content']);
    }

    /** @dataProvider elasticsearchContainingIndexCases */
    public function testContainingIndexesResolvesAndAuthorizesElasticsearchRoot(bool $hiddenRoot, bool $matchingPin): void
    {
        $pubkey = str_repeat('a', 64);
        $root = $this->event('b', $pubkey, 30040, 'child');
        $coordinate = '30040:' . $pubkey . ':child';
        $parentCoordinate = '30040:' . $pubkey . ':parent';
        $parent = $this->entity($this->event('c', $pubkey, 30040, 'parent', [
            ['title', 'Parent'], ['a', $coordinate, '', $matchingPin ? $root->id : str_repeat('d', 64)],
        ]));
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::once())->method('findByIds')->with([$root->id])->willReturn([]);
        $events->expects($hiddenRoot ? self::never() : self::once())->method('findReferencingEvents')
            ->willReturn([$parent]);
        if (!$hiddenRoot) {
            $events->expects(self::once())->method('findPublicationIndexTargets')
                ->willReturn(['coordinates' => [$parentCoordinate => $parent], 'eventIds' => []]);
        }
        $api = $this->createMock(BookshelfIndex::class);
        $api->expects(self::once())->method('getEvent')->with($root->id)->willReturn($root);
        $authors = $this->createStub(ContentAuthorAccessPolicy::class);
        $authors->method('suppressedPubkeys')->willReturn([]);
        $hidden = $this->createStub(HiddenCoordinateRepository::class);
        $hidden->method('findHiddenCoordinates')->willReturn($hiddenRoot ? [$coordinate] : []);
        $hidden->method('isHidden')->willReturn(false);
        $reader = new BookshelfReaderContents($events, $authors, $hidden, $this->createStub(LoggerInterface::class), $api);
        $parents = new BookContainingIndexes($events, new EventPresentationFactory(new RecordIdentityService(), new NostrNip19Service()), $authors, $hidden);
        $controller = new BookshelfReadController();
        $container = new Container();
        $twig = $this->createMock(Environment::class);
        $twig->expects($hiddenRoot ? self::never() : self::once())->method('render')
            ->willReturnCallback(static function (string $template, array $parameters) use ($root, $parent, $matchingPin): string {
                self::assertSame('bookshelf/_containing_indexes.html.twig', $template);
                self::assertSame($root->id, $parameters['eventId']);
                self::assertSame($matchingPin ? [['title' => 'Parent', 'eventId' => $parent->getId()]] : [], $parameters['containingIndexes']);
                return 'parents';
            });
        $container->set('twig', $twig);
        $controller->setContainer($container);
        if ($hiddenRoot) {
            $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        }
        $response = $controller->containingIndexes($root->id, $reader, $parents);
        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public static function elasticsearchContainingIndexCases(): iterable
    {
        yield 'matching pin' => [false, true];
        yield 'different revision' => [false, false];
        yield 'hidden root' => [true, true];
    }

    public function testReaderLoadsContainingIndexesForItsExactId(): void
    {
        $files = new FilesystemLoader(dirname(__DIR__, 3) . '/templates');
        $twig = new Environment(new ChainLoader([
            new ArrayLoader([
                '@Bookshelf/bookshelf/read.html.twig' => '{% block body %}{% endblock %}{% block aside %}{% endblock %}',
                'bookshelf/_reader_contents.html.twig' => '',
            ]),
            $files,
        ]), ['strict_variables' => true]);
        $twig->addFilter(new TwigFilter('trans', static fn (string $key): string => $key));
        $twig->addFunction(new TwigFunction('path', static fn (string $route, array $params = []): string =>
            $route === 'bookshelf_reader_containing_indexes' ? '/bookshelf/' . $params['id'] . '/containing-indexes' : '/bookshelf'));
        $twig->addFunction(new TwigFunction('ux_icon', static fn (): string => ''));
        $twig->addFunction(new TwigFunction('csrf_token', static fn (): string => 'csrf'));
        $id = str_repeat('b', 64);
        $html = $twig->render('bookshelf/read_nested.html.twig', [
            'readerId' => $id, 'query' => '', 'app' => ['user' => null],
            'book' => ['type' => 'book', 'title' => 'Title', 'authors' => [], 'summary' => null,
                'language' => null, 'releaseDate' => null, 'version' => null, 'source' => null],
        ]);
        $frame = (new Crawler($html))->filter('turbo-frame#bookshelf-containing-indexes-' . $id);
        self::assertCount(1, $frame);
        self::assertSame('/bookshelf/' . $id . '/containing-indexes', $frame->attr('src'));
        self::assertSame('lazy', $frame->attr('loading'));
    }

    public function testUnavailableReaderHasDirectRetryLink(): void
    {
        $files = new FilesystemLoader(dirname(__DIR__, 3) . '/templates');
        $files->addPath(dirname(__DIR__, 3) . '/vendor/decent-newsroom/bookshelf-bundle/src/Resources/views', 'Bookshelf');
        $twig = new Environment(new ChainLoader([
            new ArrayLoader(['@Bookshelf/bookshelf-layout.html.twig' => '{% block title %}{% endblock %}{% block ogtags %}{% endblock %}{% block body %}{% endblock %}{% block aside %}{% endblock %}']),
            $files,
        ]), ['strict_variables' => true]);
        $twig->addFilter(new TwigFilter('trans', static fn (string $key): string => $key));
        $twig->addFunction(new TwigFunction('path', static fn (string $route, array $params = []): string =>
            $route === 'bookshelf_read_native_fallback' ? '/bookshelf/' . $params['id'] : '/bookshelf'));
        $twig->addFunction(new TwigFunction('csrf_token', static fn (): string => 'csrf'));
        $twig->addFunction(new TwigFunction('ux_icon', static fn (): string => ''));
        $id = str_repeat('b', 64);
        $html = $twig->render('bookshelf/read_unavailable.html.twig', [
            'book' => null, 'available' => false, 'query' => '', 'readerId' => $id,
            'app' => ['user' => null],
        ]);
        self::assertSame('/bookshelf/' . $id, (new Crawler($html))->filter('.bookshelf-unavailable a')->first()->attr('href'));
    }

    public function testNestedIndexesShowTitlesBeforeTheirChaptersLoad(): void
    {
        $pubkey = str_repeat('a', 64);
        $root = $this->event('b', $pubkey, 30040, 'book', [
            ['a', "30041:$pubkey:first"], ['a', "30040:$pubkey:part"],
            ['a', "30040:$pubkey:part"], ['a', "30040:$pubkey:other"],
        ]);
        $part = $this->event('c', $pubkey, 30040, 'part', [
            ['title', 'Part title'],
            ['a', "30041:$pubkey:second"], ['a', "30040:$pubkey:book"],
        ]);
        $first = $this->event('d', $pubkey, 30041, 'first', [], 'First');
        $second = $this->event('e', $pubkey, 30041, 'second', [], 'Second');
        $api = $this->createMock(BookshelfIndex::class);
        $api->expects(self::once())->method('getEvent')->with($root->id)->willReturn($root);
        $partCoordinate = ['pubkey' => $pubkey, 'identifier' => 'part'];
        $api->expects(self::exactly(4))->method('getPublicationRevisions')->withConsecutive(
            [[$partCoordinate, ['pubkey' => $pubkey, 'identifier' => 'other']]],
            [[$partCoordinate]],
            [[['pubkey' => $pubkey, 'identifier' => 'book']]],
            [[$partCoordinate]],
        )->willReturnOnConsecutiveCalls([$part], [$part], [$root], [$part]);
        $api->expects(self::exactly(2))->method('getChapterRevisions')
            ->withConsecutive([[['pubkey' => $pubkey, 'identifier' => 'first']]], [[['pubkey' => $pubkey, 'identifier' => 'second']]])
            ->willReturnOnConsecutiveCalls([$first], [$second]);
        $service = $this->service($api);
        $source = $service->source($root->id);
        self::assertNotNull($source);
        $page = $service->level($source);
        self::assertSame(['first', 'Part title', 'Part title', 'other'], array_column($page['entries'], 'title'));
        self::assertSame([1, 2, 3, 4], array_column($page['entries'], 'position'));
        self::assertSame('First', $page['entries'][0]['content']);
        $index = $service->indexAtPath($source, [3]);
        self::assertNotNull($index);
        $nested = $service->level($index);
        self::assertSame('Second', $nested['entries'][0]['content']);
        self::assertNull($service->indexAtPath($source, [3, 3]));
    }

    public function testLazyPathEnforcesPinsScopeAndDepth(): void
    {
        $pubkey = str_repeat('a', 64);
        $root = $this->event('b', $pubkey, 30040, 'book', [
            ['a', "30040:$pubkey:part", '', str_repeat('f', 64)],
            ['a', "30040:$pubkey:private"],
        ]);
        $wrong = $this->event('f', $pubkey, 30040, 'other');
        $private = $this->event('c', $pubkey, 30040, 'private', [['h', 'private']]);
        $api = $this->createMock(BookshelfIndex::class);
        $api->expects(self::once())->method('getPublicationEventsByIds')->with([$wrong->id])->willReturn([$wrong]);
        $api->expects(self::once())->method('getPublicationRevisions')
            ->with([['pubkey' => $pubkey, 'identifier' => 'private']])->willReturn([$private]);
        $service = $this->service($api);
        $source = (object) $root->toArray();
        self::assertNull($service->indexAtPath($source, [1]));
        self::assertNull($service->indexAtPath($source, [2]));
        self::assertNull($service->indexAtPath($source, [0, 0, 0, 0, 0, 0]));
        self::assertNull($service->indexAtPath($source, [500]));
    }

    public function testLazyPathRechecksEveryAncestorAndExactVersion(): void
    {
        $pubkey = str_repeat('a', 64);
        $other = str_repeat('f', 64);
        $root = $this->event('b', $pubkey, 30040, 'book', [
            ['a', "30040:$other:part", '', str_repeat('c', 64)],
        ]);
        $part = $this->event('c', $other, 30040, 'part', [['a', "30040:$pubkey:leaf"]]);
        $leaf = $this->event('d', $pubkey, 30040, 'leaf', [], 'Leaf body');
        $api = $this->createStub(BookshelfIndex::class);
        $api->method('getPublicationEventsByIds')->willReturn([$part]);
        $api->method('getPublicationRevisions')->willReturn([$leaf]);
        $hidden = $this->createStub(HiddenCoordinateRepository::class);
        $hidden->method('findHiddenCoordinates')->willReturnCallback(static fn (array $coordinates): array =>
            in_array("30040:$other:part", $coordinates, true) ? ["30040:$other:part"] : []);
        $service = new BookshelfReaderContents(
            $this->events(), $this->createStub(ContentAuthorAccessPolicy::class),
            $hidden, $this->createStub(LoggerInterface::class),
            $this->createStub(BookshelfIndex::class),
        );
        self::assertNull($service->indexAtPath((object) $root->toArray(), [1, 1]));

        $readable = $this->service($api);
        $result = $readable->indexAtPath((object) $root->toArray(), [1, 1]);
        self::assertNotNull($result);
        self::assertSame('Leaf body', $result->content);
    }

    public function testReaderBoundsOccurrencesAndKeepsNestedIndexesCollapsed(): void
    {
        $pubkey = str_repeat('a', 64);
        $tags = array_fill(0, 501, ['a', "30040:$pubkey:part"]);
        $source = (object) $this->event('b', $pubkey, 30040, 'book', $tags)->toArray();
        $part = $this->event('c', $pubkey, 30040, 'part', [['title', 'Part title']]);
        $api = $this->createMock(BookshelfIndex::class);
        $api->expects(self::once())->method('getPublicationRevisions')
            ->with([['pubkey' => $pubkey, 'identifier' => 'part']])->willReturn([$part]);
        $service = $this->service($api);
        $page = $service->level($source);
        self::assertCount(500, $page['entries']);
        self::assertSame('Part title', $page['entries'][499]['title']);
        self::assertTrue($page['truncated']);

        $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 3) . '/templates'), ['strict_variables' => true]);
        $twig->addFilter(new TwigFilter('trans', static fn (string $key): string => $key));
        $twig->addFunction(new TwigFunction('path', static fn (): string => '/contents'));
        $html = $twig->render('bookshelf/_reader_contents.html.twig', [
            'rootId' => str_repeat('b', 64), 'path' => [], 'page' => 1,
            'contents' => $page, 'indexBody' => null, 'indexMetadata' => null,
            'revisions' => [], 'childSignatures' => array_fill_keys(range(1, 500), 'signed'),
        ]);
        $crawler = new Crawler($html);
        self::assertCount(500, $crawler->filter('details.bookshelf-reader__index:not([open])'));
        self::assertCount(500, $crawler->filter('details.bookshelf-reader__index turbo-frame[data-deferred-src]:not([src])'));
        self::assertCount(500, $crawler->filter('.bookshelf-toc li'));
    }

    public function testNestedReaderRendersBodiesInlineAndKeepsBoundRevisionInChildUrl(): void
    {
        $id = str_repeat('b', 64);
        $revision = str_repeat('c', 64);
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 3) . '/templates'), ['strict_variables' => true]);
        $twig->addFilter(new TwigFilter('trans', static fn (string $key): string => $key));
        $twig->addFunction(new TwigFunction('path', static fn (string $route, array $params): string =>
            '/contents?' . http_build_query($params)));
        $html = $twig->render('bookshelf/_reader_contents.html.twig', [
            'rootId' => $id, 'path' => [3], 'page' => 1,
            'contents' => ['entries' => [
                ['kind' => 30040, 'position' => 7, 'title' => 'Part', 'invalid' => false],
                ['kind' => 30041, 'position' => 8, 'title' => 'Chapter', 'invalid' => false, 'available' => true, 'summary' => 'Chapter summary', 'html' => '<p>Chapter inline</p>'],
            ], 'truncated' => false],
            'indexBody' => '<p>Index intro inline</p>', 'indexMetadata' => ['title' => 'Opened index', 'summary' => 'Index description'],
            'revisions' => [$revision], 'childSignatures' => [7 => 'child-signature'],
        ]);
        $crawler = new Crawler($html);
        self::assertStringNotContainsString('Opened index', $crawler->text());
        self::assertSame('Index description', $crawler->filter('.bookshelf-reader__index-header > p')->text());
        self::assertSame('Part', $crawler->filter('details.bookshelf-reader__index > summary.bookshelf-reader__title--h3')->text());
        self::assertSame('Chapter', $crawler->filter('.bookshelf-chapter > header > h3.bookshelf-reader__title--h3')->text());
        self::assertSame('Chapter summary', $crawler->filter('.bookshelf-chapter > header > h3 + p')->text());
        $child = $crawler->filter('details.bookshelf-reader__index turbo-frame');
        parse_str((string) parse_url($child->attr('data-deferred-src'), PHP_URL_QUERY), $childQuery);
        self::assertSame(['id' => $id, 'path' => '3.7', 'revisions' => $revision, 'signature' => 'child-signature'], $childQuery);
        self::assertSame($child->attr('data-deferred-src'), $child->filter('a')->attr('href'));
        self::assertCount(0, $crawler->filter('turbo-frame[src]'));
        self::assertSame(['Index intro inline', 'Chapter inline'], $crawler->filter('.bookshelf-chapter__content')->each(
            static fn (Crawler $body): string => $body->text(),
        ));
    }

    public static function readerSessions(): iterable
    {
        yield 'anonymous' => [false];
        yield 'signed in' => [true];
    }

    /** @dataProvider readerSessions */
    public function testReaderRendersEveryDirectChapterAndOnlyNestedIndexHasASourceFrame(bool $signedIn): void
    {
        $files = new FilesystemLoader(dirname(__DIR__, 3) . '/templates');
        $files->addPath(dirname(__DIR__, 3) . '/vendor/decent-newsroom/bookshelf-bundle/src/Resources/views', 'Bookshelf');
        $twig = new Environment(new ChainLoader([
            new ArrayLoader(['@Bookshelf/bookshelf-layout.html.twig' => '{% block title %}{% endblock %}{% block ogtags %}{% endblock %}{% block body %}{% endblock %}{% block aside %}{% endblock %}']),
            $files,
        ]), ['strict_variables' => true]);
        $twig->addFilter(new TwigFilter('trans', static fn (string $key): string => $key));
        $twig->addFunction(new TwigFunction('path', static fn (): string => '/contents'));
        $twig->addFunction(new TwigFunction('ux_icon', static fn (): string => ''));
        $twig->addFunction(new TwigFunction('csrf_token', static fn (): string => 'csrf'));
        $book = [
            'id' => str_repeat('b', 64), 'title' => 'Book', 'type' => 'book', 'authors' => [],
            'coordinate' => '30040:' . str_repeat('a', 64) . ':volume:one', 'relay' => 'wss://books.example',
            'summary' => null, 'coverImage' => null, 'language' => null, 'source' => null,
            'releaseDate' => null, 'version' => null,
        ];
        $html = $twig->render('bookshelf/read_nested.html.twig', [
            'app' => ['user' => $signedIn ?: null, 'request' => ['uri' => 'https://example.test/bookshelf']],
            'directoryIdentifier' => 'my-book-collection', 'directoryTags' => [], 'directoryCoordinates' => [],
            'book' => $book, 'query' => '', 'contents' => [
                'entries' => [
                    ['position' => 0, 'kind' => 30041, 'title' => 'First', 'available' => true, 'summary' => null, 'html' => '<p>Body one</p>'],
                    ['position' => 1, 'kind' => 30041, 'title' => 'Second', 'available' => true, 'summary' => null, 'html' => '<p>Body two</p>'],
                    ['position' => 2, 'kind' => 30041, 'title' => 'Third', 'available' => true, 'summary' => null, 'html' => '<p>Body three</p>'],
                    ['position' => 3, 'kind' => 30040, 'title' => 'Part', 'invalid' => false],
                    ['position' => 4, 'kind' => 30041, 'title' => 'Missing', 'available' => false],
                ],
                'truncated' => false,
            ],
            'readerId' => $book['id'], 'rootId' => $book['id'], 'path' => [], 'page' => 1, 'indexMetadata' => null,
            'revisions' => [], 'childSignatures' => [3 => 'index-signature'],
            'indexBody' => null,
        ]);
        $crawler = new Crawler($html);
        $picker = $crawler->filter('.bookshelf-directory-action + .bookshelf-picker');
        self::assertCount($signedIn ? 1 : 0, $picker);
        if ($signedIn) {
            self::assertSame($book['coordinate'], $picker->attr('data-ui--bookshelf-picker-coordinate-value'));
            self::assertSame($book['id'], $picker->attr('data-ui--bookshelf-picker-event-id-value'));
            self::assertSame($book['relay'], $picker->attr('data-ui--bookshelf-picker-relay-value'));
        }
        self::assertCount(3, $crawler->filter('.bookshelf-chapter__content'));
        self::assertCount(1, $crawler->filter('.bookshelf-chapter__missing'));
        self::assertCount(5, $crawler->filter('.bookshelf-toc li'));
        self::assertSame('false', $crawler->filter('.bookshelf-toc li a')->first()->attr('data-turbo'));
        self::assertSame('Part', $crawler->filter('.bookshelf-toc li')->eq(3)->text());
        self::assertSame('Part', $crawler->filter('details.bookshelf-reader__index > summary.bookshelf-reader__title--h2')->text());
        self::assertSame(['First', 'Second', 'Third'], $crawler->filter('.bookshelf-chapter > header > h2.bookshelf-reader__title--h2')->each(
            static fn (Crawler $heading): string => $heading->text(),
        ));
        self::assertCount(1, $crawler->filter('details.bookshelf-reader__index:not([open]) turbo-frame[data-deferred-src]:not([src])'));
        $frame = $crawler->filter('turbo-frame#bookshelf-reader-' . $book['id'] . '-root-1');
        self::assertCount(1, $frame);
        self::assertFalse($frame->getNode(0)->hasAttribute('src'));
        self::assertCount(0, $frame->filter('turbo-frame[src]'));
    }

    public function testColdSeventhOccurrenceRemainsUnavailableWhenBooksApiTimesOut(): void
    {
        $pubkey = str_repeat('a', 64);
        $root = $this->event('b', $pubkey, 30040, 'book', [
            ...array_fill(0, 6, ['t', 'topic']),
            ['a', "30040:$pubkey:part", 'wss://public.example'],
        ]);
        $books = $this->createMock(BookshelfIndex::class);
        $books->expects(self::once())->method('getPublicationRevisions')->with([['pubkey' => $pubkey, 'identifier' => 'part']])
            ->willThrowException(new MercuryApiException('Books API timed out'));
        $logger = $this->createStub(LoggerInterface::class);
        $reader = new BookshelfReaderContents(
            $this->events(),
            $this->createStub(ContentAuthorAccessPolicy::class), $this->createStub(HiddenCoordinateRepository::class),
            $logger, $books,
        );

        $revisions = [];
        $source = $reader->indexAtPath((object) $root->toArray(), [7], [], $revisions);

        self::assertNull($source);
        self::assertSame([], $revisions);
    }

    /** @dataProvider rootMisses */
    public function testColdRootMissOrOutageSkipsContentsAndReturnsUnavailable(bool $outage): void
    {
        $id = str_repeat('b', 64);
        $books = $this->createMock(BookshelfIndex::class);
        $books->expects(self::never())->method('getPublicationRevisions');
        $books->expects(self::never())->method('getChapterRevisions');
        $lookup = $books->expects(self::once())->method('getEvent')->with($id);
        if ($outage) {
            $lookup->willThrowException(new MercuryApiException('Books API unavailable'));
        } else {
            $lookup->willReturn(null);
        }
        $logger = $this->createStub(LoggerInterface::class);
        $reader = new BookshelfReaderContents(
            $this->events(), $this->createStub(ContentAuthorAccessPolicy::class),
            $this->createStub(HiddenCoordinateRepository::class), $logger, $books,
        );
        $container = new Container();
        $container->set('security.token_storage', new TokenStorage());
        $twig = $this->createMock(Environment::class);
        $twig->expects(self::once())->method('render')->willReturnCallback(static function (string $template, array $parameters): string {
            self::assertSame('bookshelf/read_unavailable.html.twig', $template);
            self::assertFalse($parameters['available']);
            return 'unavailable';
        });
        $container->set('twig', $twig);
        $controller = new BookshelfReadController();
        $controller->setContainer($container);
        $response = $controller->read(
            $id, new Request(), new BookshelfBookPresentation(), $reader,
            new BookshelfDirectoryService($this->createStub(DirectoryEventStoreInterface::class)),
            $logger, new BookshelfReaderTraversalSigner('test-secret'), $this->createStub(AsciiDocConverter::class),
        );
        self::assertSame(503, $response->getStatusCode());
    }

    public static function rootMisses(): iterable
    {
        yield 'miss' => [false];
        yield 'outage' => [true];
    }

    public function testRootRejectsMismatchedLocalAndBooksApiEventIds(): void
    {
        $id = str_repeat('b', 64);
        $wrong = $this->event('c', str_repeat('a', 64), 30040, 'other');
        $events = $this->createStub(EventRepository::class);
        $events->method('findByIds')->willReturn([$id => $this->entity($wrong)]);
        $books = $this->createMock(BookshelfIndex::class);
        $books->expects(self::once())->method('getEvent')->with($id)->willReturn($wrong);
        $reader = new BookshelfReaderContents(
            $events, $this->createStub(ContentAuthorAccessPolicy::class),
            $this->createStub(HiddenCoordinateRepository::class), $this->createStub(LoggerInterface::class), $books,
        );
        self::assertNull($reader->source($id));
    }

    public function testPartialNestedLevelPreservesOccurrencesAndExactPinsDuringOutage(): void
    {
        $pubkey = str_repeat('a', 64);
        $pin = str_repeat('f', 64);
        $root = (object) $this->event('b', $pubkey, 30040, 'book', [
            ['a', "30040:$pubkey:part"],
        ])->toArray();
        $part = $this->event('c', $pubkey, 30040, 'part', [
            ['a', "30041:$pubkey:chapter"],
            ['a', "30041:$pubkey:missing", '', $pin],
            ['a', "30041:$pubkey:chapter"],
        ]);
        $chapter = $this->event('d', $pubkey, 30041, 'chapter', [], 'Indexed text');
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::never())->method('findPublicationIndexTargets');
        $books = $this->createMock(BookshelfIndex::class);
        $books->expects(self::once())->method('getPublicationRevisions')
            ->with([['pubkey' => $pubkey, 'identifier' => 'part']])->willReturn([$part]);
        $books->expects(self::once())->method('getChapterRevisions')
            ->with([['pubkey' => $pubkey, 'identifier' => 'chapter']])->willReturn([$chapter]);
        $books->expects(self::once())->method('getEventsByIds')->with([$pin])
            ->willThrowException(new MercuryApiException('Books API unavailable'));
        $reader = new BookshelfReaderContents(
            $events, $this->createStub(ContentAuthorAccessPolicy::class),
            $this->createStub(HiddenCoordinateRepository::class), $this->createStub(LoggerInterface::class), $books,
        );
        $revisions = [];
        $nested = $reader->indexAtPath($root, [1], [], $revisions);
        self::assertSame([$part->id], $revisions);
        $entries = $reader->level($nested)['entries'];
        self::assertSame([1, 2, 3], array_column($entries, 'position'));
        self::assertSame([true, false, true], array_column($entries, 'available'));
        self::assertSame(['Indexed text', null, 'Indexed text'], array_column($entries, 'content'));
    }

    public function testLocalRootRemainsReadableWhenNestedIndexesAreMissingFromElasticsearch(): void
    {
        $pubkey = str_repeat('a', 64);
        $root = $this->event('b', $pubkey, 30040, 'book', [['a', "30040:$pubkey:part", 'wss://books.example']]);
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::once())->method('findByIds')->with([$root->id])->willReturn([$root->id => $this->entity($root)]);
        $events->expects(self::never())->method('findPublicationIndexTargets');
        $api = $this->createMock(BookshelfIndex::class);
        $api->expects(self::never())->method('getEvent');
        $api->expects(self::exactly(2))->method('getPublicationRevisions')
            ->with([['pubkey' => $pubkey, 'identifier' => 'part']])->willReturn([]);
        $api->expects(self::never())->method('getChapterRevisions');
        $api->expects(self::never())->method('getPublicationEventsByIds');
        $api->expects(self::never())->method('getEventsByIds');
        $service = new BookshelfReaderContents(
            $events, $this->createStub(ContentAuthorAccessPolicy::class),
            $this->createStub(HiddenCoordinateRepository::class),
            $this->createStub(LoggerInterface::class), $api,
        );

        $source = $service->source($root->id);
        self::assertNotNull($source);
        $result = $service->level($source);
        self::assertSame('part', $result['entries'][0]['title']);
        self::assertFalse($result['entries'][0]['available']);
        self::assertNull($service->indexAtPath($source, [1]));
    }

    public function testOnlyReadableNestedIndexesExposeTheirSignedTitles(): void
    {
        $pubkey = str_repeat('a', 64);
        $root = $this->event('b', $pubkey, 30040, 'book', [
            ['a', "30040:$pubkey:hidden"],
            ['a', "30040:$pubkey:scoped"],
            ['a', "30040:$pubkey:public"],
        ]);
        $scoped = $this->event('c', $pubkey, 30040, 'scoped', [['h', 'private'], ['title', 'Private title']]);
        $public = $this->event('d', $pubkey, 30040, 'public', [['title', 'Public title']]);
        $hidden = $this->createStub(HiddenCoordinateRepository::class);
        $hidden->method('findHiddenCoordinates')->willReturn(["30040:$pubkey:hidden"]);
        $api = $this->createMock(BookshelfIndex::class);
        $api->expects(self::once())->method('getPublicationRevisions')->with([
            ['pubkey' => $pubkey, 'identifier' => 'scoped'],
            ['pubkey' => $pubkey, 'identifier' => 'public'],
        ])->willReturn([$scoped, $public]);
        $service = new BookshelfReaderContents(
            $this->events(), $this->createStub(ContentAuthorAccessPolicy::class), $hidden,
            $this->createStub(LoggerInterface::class), $api,
        );

        $result = $service->level((object) $root->toArray());

        self::assertSame(['hidden', 'scoped', 'Public title'], array_column($result['entries'], 'title'));
        self::assertSame([false, false, true], array_column($result['entries'], 'available'));
    }

    public function testMalformedReferencesRemainVisibleWithoutFetchingThem(): void
    {
        $pubkey = str_repeat('a', 64);
        $root = $this->event('b', $pubkey, 30040, 'book', [['a', '30040:not-a-pubkey:part']]);
        $api = $this->createMock(BookshelfIndex::class);
        $api->expects(self::never())->method('getPublicationRevisions');

        $entries = $this->service($api)->level((object) $root->toArray())['entries'];

        self::assertSame('part', $entries[0]['title']);
        self::assertFalse($entries[0]['available']);
        self::assertTrue($entries[0]['invalid']);
    }

    public function testOtherKindsKeepTheirOccurrencesAndUseOnlyMatchingPublicLocalEvents(): void
    {
        $pubkey = str_repeat('a', 64);
        $pin = str_repeat('c', 64);
        $coordinate = "30050:$pubkey:item";
        $root = $this->event('b', $pubkey, 30040, 'book', [
            ['a', $coordinate], ['a', $coordinate, '', $pin],
            ['a', "30051:$pubkey:missing"], ['a', "30024:$pubkey:draft"],
        ]);
        $event = $this->entity($this->event('c', $pubkey, 30050, 'item', [['title', 'Other event']], 'Event body'));
        $draft = $this->entity($this->event('d', $pubkey, 30024, 'draft', [], 'Private draft'));
        $events = $this->createStub(EventRepository::class);
        $events->method('findByIds')->willReturn([$pin => $event]);
        $events->method('findByCoordinates')->willReturn([$coordinate => $event, "30024:$pubkey:draft" => $draft]);
        $reader = new BookshelfReaderContents(
            $events, $this->createStub(ContentAuthorAccessPolicy::class),
            $this->createStub(HiddenCoordinateRepository::class),
            $this->createStub(LoggerInterface::class), $this->createStub(BookshelfIndex::class),
        );

        $entries = $reader->level((object) $root->toArray())['entries'];

        self::assertSame([30050, 30050, 30051, 30024], array_column($entries, 'kind'));
        self::assertSame([true, true, false, false], array_column($entries, 'available'));
        self::assertSame('Event body', $entries[0]['event']->content);
        self::assertNull($entries[3]['event']);
    }

    public function testFetchedCustomNipUsesSignedOccurrenceAndMarkdownRenderer(): void
    {
        $pubkey = str_repeat('a', 64);
        $coordinate = "30817:$pubkey:citations";
        $target = $this->entity($this->event('c', $pubkey, 30817, 'citations', [['title', 'Citations']], '# Citations'));
        $root = $this->entity($this->event('b', $pubkey, 30040, 'book', [['a', $coordinate, '', $target->getId()]]));
        $events = $this->createStub(EventRepository::class);
        $events->method('findByIds')->willReturnCallback(static fn (array $ids): array =>
            in_array($root->getId(), $ids, true) ? [$root->getId() => $root] : [$target->getId() => $target]);
        $logger = $this->createStub(LoggerInterface::class);
        $reader = new BookshelfReaderContents($events, $this->createStub(ContentAuthorAccessPolicy::class),
            $this->createStub(HiddenCoordinateRepository::class), $logger, $this->createStub(BookshelfIndex::class));
        $signer = new BookshelfReaderTraversalSigner('test-secret');
        $twig = $this->createMock(Environment::class);
        $twig->expects(self::once())->method('render')->willReturnCallback(static function (string $template, array $parameters) use ($pubkey): string {
            self::assertSame('bookshelf/_reader_fetched_entry.html.twig', $template);
            self::assertSame($pubkey, $parameters['entry']['author']);
            self::assertSame('<h1>Citations</h1>', $parameters['entry']['html']);
            return 'formatted';
        });
        $container = new Container();
        $container->set('twig', $twig);
        $controller = new BookshelfReadController();
        $controller->setContainer($container);
        $markdown = $this->createMock(Converter::class);
        $markdown->method('withLocalRendering')->willReturnCallback(static fn (callable $render): string => $render());
        $markdown->expects(self::once())->method('convertToHTML')->with('# Citations', 'markdown', 30817, null, false)->willReturn('<h1>Citations</h1>');
        $request = new Request(['signature' => $signer->signChapter($root->getId(), [], [], 1)]);
        $response = $controller->entry($root->getId(), 1, $request, $reader, $signer,
            $this->createStub(AsciiDocConverter::class), $markdown, $logger);
        self::assertSame('formatted', $response->getContent());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function testFetchedEntryRejectsMismatchedPinnedEvent(): void
    {
        $pubkey = str_repeat('a', 64);
        $root = $this->event('b', $pubkey, 30040, 'book', [['a', "30817:$pubkey:citations", '', str_repeat('c', 64)]]);
        $different = $this->entity($this->event('c', $pubkey, 30817, 'different', [], 'Wrong content'));
        $events = $this->createStub(EventRepository::class);
        $events->method('findByIds')->willReturn([$different->getId() => $different]);
        $reader = new BookshelfReaderContents($events, $this->createStub(ContentAuthorAccessPolicy::class),
            $this->createStub(HiddenCoordinateRepository::class), $this->createStub(LoggerInterface::class),
            $this->createStub(BookshelfIndex::class));

        self::assertFalse($reader->entry((object) $root->toArray(), 1)['available']);
    }

    public function testTraversalStopsAtSixLevels(): void
    {
        $pubkey = str_repeat('a', 64);
        $events = [];
        for ($i = 0; $i <= 7; ++$i) {
            $events[] = $this->event((string) $i, $pubkey, 30040, "part-$i", [
                ['a', "30040:$pubkey:part-" . ($i + 1)],
            ]);
        }
        $api = $this->createMock(BookshelfIndex::class);
        $api->expects(self::exactly(5))->method('getPublicationRevisions')->willReturn($events);
        $reader = $this->service($api);
        $root = (object) $events[0]->toArray();

        self::assertSame($events[5]->id, $reader->indexAtPath($root, array_fill(0, 5, 1))?->id);
        self::assertNull($reader->indexAtPath($root, array_fill(0, 6, 1)));
    }

    private function service(BookshelfIndex $api): BookshelfReaderContents
    {
        return new BookshelfReaderContents(
            $this->events(), $this->createStub(ContentAuthorAccessPolicy::class),
            $this->createStub(HiddenCoordinateRepository::class),
            $this->createStub(LoggerInterface::class), $api,
        );
    }

    private function events(): EventRepository
    {
        return $this->createStub(EventRepository::class);
    }

    private function entity(MercuryEvent $event): Event
    {
        $entity = new Event();
        $entity->setId($event->id);
        $entity->setKind($event->kind);
        $entity->setPubkey($event->pubkey);
        $entity->setCreatedAt($event->createdAt);
        $entity->setTags($event->tags);
        $entity->setContent($event->content);
        return $entity;
    }

    /** @param list<list<string>> $tags */
    private function event(string $id, string $pubkey, int $kind, string $identifier, array $tags = [], string $content = ''): MercuryEvent
    {
        return new MercuryEvent(str_repeat($id, 64), $pubkey, $kind, 1, $content, '', [['d', $identifier], ...$tags]);
    }
}
