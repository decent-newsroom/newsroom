<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\DefaultController;
use App\Dto\UserMetadata;
use App\Entity\Article;
use App\Entity\Event;
use App\Factory\ArticleFactory;
use App\Repository\ArticleRepository;
use App\Repository\EventRepository;
use App\Repository\FollowPackSourceRepository;
use App\Repository\UserEntityRepository;
use App\Service\BooksChapterLookup;
use App\Service\Cache\RedisCacheService;
use App\Service\FollowPackService;
use App\Service\Magazine\MagazineStructureService;
use App\Service\Nostr\NostrClient;
use App\Service\Nostr\NostrEventParser;
use App\Service\Nostr\NostrNip19Service;
use App\Service\ProfileUpdateDispatcher;
use App\Service\Reader\ContentAuthorAccessPolicy;
use App\Service\Search\ContentSearchService;
use App\Util\CommonMark\Converter;
use AsciiDocConverter;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Twig\Environment;

final class DefaultControllerPassiveMetadataTest extends TestCase
{
    private const AUTHOR = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const MEMBER = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const OTHER = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

    /** @dataProvider viewers */
    public function testFollowPackReadsLocalProfilesWithoutDispatch(bool $signedIn): void
    {
        $controller = new PassiveMetadataCaptureController();
        $container = new Container();
        $token = $signedIn ? new UsernamePasswordToken(new InMemoryUser('reader', null), 'main', []) : null;
        $container->set('security.token_storage', new TokenStorage($token));
        $controller->setContainer($container);

        $event = new Event();
        $event->setPubkey(self::AUTHOR);
        $event->setTags([['title', 'Signed pack'], ['p', self::MEMBER], ['p', self::MEMBER]]);
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::once())->method('findByNaddr')->with(39089, self::AUTHOR, 'pack')->willReturn($event);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->with(Event::class)->willReturn($events);
        $article = $this->article(self::MEMBER);
        $articles = $this->createMock(ArticleRepository::class);
        $articles->expects(self::once())->method('findAllByPubkeysDeduplicated')->with([self::MEMBER])->willReturn([$article]);
        $policy = $this->createMock(ContentAuthorAccessPolicy::class);
        $policy->expects(self::once())->method('assertReadable')->with(self::AUTHOR);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $cache = $this->metadata([self::MEMBER => new UserMetadata(name: 'Local member')]);
        $packs = new FollowPackService($this->createMock(FollowPackSourceRepository::class), $em, $cache, new NullLogger());

        $controller->followPackView((new NostrNip19Service())->encodeNpub(self::AUTHOR), 'pack', new Request(),
            $em, $cache, $articles, $bus, $policy, $packs);

        self::assertSame('Signed pack', $controller->parameters['title']);
        self::assertCount(1, $controller->parameters['members']);
        self::assertSame('Local member', $controller->parameters['members'][0]['displayName']);
        self::assertSame('Local member', $controller->parameters['authorsMetadata'][self::MEMBER]->name);
        self::assertSame(UserMetadata::createDefault(self::AUTHOR)->name, $controller->parameters['authorProfile']->name);
        self::assertSame([$article], $controller->parameters['articles']);
    }

    public static function viewers(): iterable
    {
        yield 'anonymous' => [false];
        yield 'signed in' => [true];
    }

    public function testFollowPackRejectsSuppressedAuthorBeforeReadingEventOrProfiles(): void
    {
        $policy = $this->createMock(ContentAuthorAccessPolicy::class);
        $policy->expects(self::once())->method('assertReadable')->with(self::AUTHOR)
            ->willThrowException(new NotFoundHttpException());
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('getRepository');
        $this->expectException(NotFoundHttpException::class);
        (new PassiveMetadataCaptureController())->followPackView(
            (new NostrNip19Service())->encodeNpub(self::AUTHOR), 'pack', new Request(), $em,
            $this->metadata(), $this->createMock(ArticleRepository::class), $this->createMock(MessageBusInterface::class),
            $policy, $this->createMock(FollowPackService::class),
        );
    }

    public function testFrontArticleUsesSignedCoordinateAndLocalConversion(): void
    {
        $structure = $this->structure([['d', 'book'], ['a', '30023:' . self::AUTHOR . ':story']]);
        $article = $this->article(self::AUTHOR);
        $article->setContent('Body');
        $article->setRaw(['tags' => [['p', self::MEMBER]]]);
        $search = $this->createMock(ContentSearchService::class);
        $search->method('findBySlugs')->with(['story'], 10)->willReturn([$this->article(self::OTHER), $article]);
        $converter = $this->localConverter();
        $converter->expects(self::once())->method('convertToHTML')->with('Body', null, 30023, [['p', self::MEMBER]])->willReturn('<p>Body</p>');
        $controller = new PassiveMetadataCaptureController();
        $controller->magFrontArticleFrame('book', $structure, $converter, $search, $this->metadata());

        self::assertSame($article, $controller->parameters['article']);
        self::assertSame('<p>Body</p>', $controller->parameters['content']);
        self::assertSame(UserMetadata::createDefault(self::AUTHOR)->name, $controller->parameters['author']->name);
    }

    public function testFrontArticleDoesNotReplaceSignedAuthorWithAnotherSlugMatch(): void
    {
        $search = $this->createMock(ContentSearchService::class);
        $search->method('findBySlugs')->willReturn([$this->article(self::OTHER)]);
        $converter = $this->createMock(Converter::class);
        $converter->expects(self::never())->method('withLocalRendering');
        $controller = new PassiveMetadataCaptureController();
        $controller->magFrontArticleFrame('book', $this->structure([['a', '30023:' . self::AUTHOR . ':story']]),
            $converter, $search, $this->metadata());
        self::assertNull($controller->parameters['article']);
    }

    public function testFrontArticleDoesNotRenderDraftCoordinate(): void
    {
        $search = $this->createMock(ContentSearchService::class);
        $search->expects(self::never())->method('findBySlugs');
        $controller = new PassiveMetadataCaptureController();
        $controller->magFrontArticleFrame('book', $this->structure([['a', '30024:' . self::AUTHOR . ':story']]),
            $this->createMock(Converter::class), $search, $this->metadata());
        self::assertNull($controller->parameters['article']);
    }

    public function testRealFrontConversionDoesNotRefreshMetadataFromSignedTags(): void
    {
        $cache = $this->metadata();
        $converter = new Converter($cache, $this->createMock(Environment::class),
            $this->createMock(ArticleFactory::class), new AsciiDocConverter(), $this->createMock(EventRepository::class));
        $article = $this->article(self::AUTHOR)->setContent('A **local** body.');
        $article->setRaw(['tags' => [['p', self::MEMBER]]]);
        $search = $this->createMock(ContentSearchService::class);
        $search->method('findBySlugs')->willReturn([$article]);
        $controller = new PassiveMetadataCaptureController();
        $controller->magFrontArticleFrame('book', $this->structure([['a', '30023:' . self::AUTHOR . ':story']]),
            $converter, $search, $cache);
        self::assertStringContainsString('<strong>local</strong>', $controller->parameters['content']);
        self::assertSame(UserMetadata::createDefault(self::AUTHOR)->name, $controller->parameters['author']->name);
    }

    public function testWikiUsesSignedCoordinateLocalMetadataAndLocalConversion(): void
    {
        $result = $this->createMock(Result::class);
        $result->method('fetchAssociative')->willReturn([
            'id' => 'category', 'kind' => 30040, 'pubkey' => self::AUTHOR, 'content' => '',
            'created_at' => 1, 'sig' => '', 'tags' => json_encode([['a', '30818:' . self::MEMBER . ':wiki']]),
        ]);
        $connection = $this->createMock(Connection::class);
        $connection->method('executeQuery')->willReturn($result);
        $wiki = new Event();
        $wiki->setPubkey(self::MEMBER);
        $wiki->setKind(30818);
        $wiki->setContent('Wiki body');
        $wiki->setTags([['d', 'wiki'], ['p', self::OTHER]]);
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::once())->method('findByNaddr')->with(30818, self::MEMBER, 'wiki')->willReturn($wiki);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $em->method('getRepository')->with(Event::class)->willReturn($events);
        $converter = $this->localConverter();
        $converter->expects(self::once())->method('convertToHTML')->with('Wiki body', null, 30818, $wiki->getTags())->willReturn('<p>Wiki body</p>');
        $controller = new PassiveMetadataCaptureController();
        $controller->magCategoryWiki('book', 'category', 'wiki', $this->metadataWithMagazine(), $em, $converter, new NullLogger());
        self::assertSame($wiki, $controller->parameters['wiki']);
        self::assertSame('<p>Wiki body</p>', $controller->parameters['content']);
        self::assertSame(UserMetadata::createDefault(self::MEMBER)->name, $controller->parameters['author']->name);
    }

    public function testChapterReadConvertsLocallyWithoutCachingViewerDependentHtml(): void
    {
        $chapter = new Event();
        $chapter->setId('chapter-id');
        $chapter->setPubkey(self::MEMBER);
        $chapter->setKind(30041);
        $chapter->setContent('Chapter body');
        $chapter->setTags([['d', 'chapter']]);
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::once())->method('findByNaddr')->with(30041, self::MEMBER, 'chapter')->willReturn($chapter);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $converter = $this->localConverter();
        $converter->expects(self::once())->method('convertAsciiDocToHTML')->with('Chapter body')->willReturn('<p>Chapter body</p>');
        $htmlCache = new ArrayAdapter();
        $controller = new PassiveMetadataCaptureController();
        $controller->magChapter('book', 'chapter', $this->createMock(EntityManagerInterface::class), $events,
            $this->structure([['a', '30041:' . self::MEMBER . ':chapter']]),
            $this->createMock(BooksChapterLookup::class), $bus, $this->metadataWithMagazine(), $converter, $htmlCache, new NullLogger());

        self::assertSame($chapter, $controller->parameters['chapter']);
        self::assertSame('<p>Chapter body</p>', $controller->parameters['content']);
        self::assertSame(UserMetadata::createDefault(self::MEMBER)->name, $controller->parameters['author']->name);
        self::assertFalse($htmlCache->getItem('chapter_chapter-id')->isHit());
    }

    public function testContinuousReaderConvertsLocallyWithoutWritingSharedHtml(): void
    {
        $coordinate = '30041:' . self::MEMBER . ':chapter';
        $chapter = new Event();
        $chapter->setId('chapter-id');
        $chapter->setPubkey(self::MEMBER);
        $chapter->setKind(30041);
        $chapter->setContent('Chapter body');
        $result = $this->createMock(Result::class);
        $result->method('fetchAssociative')->willReturn([
            'id' => 'book', 'kind' => 30040, 'pubkey' => self::AUTHOR, 'tags' => json_encode([['a', $coordinate]]),
        ]);
        $connection = $this->createMock(Connection::class);
        $connection->method('executeQuery')->willReturn($result);
        $events = $this->createMock(EventRepository::class);
        $events->method('getConnection')->willReturn($connection);
        $events->expects(self::once())->method('findByCoordinates')->with([$coordinate])->willReturn([$coordinate => $chapter]);
        $converter = $this->localConverter();
        $converter->expects(self::once())->method('convertAsciiDocToHTML')->with('Chapter body')->willReturn('<p>Chapter body</p>');
        $htmlCache = new ArrayAdapter();
        $controller = new PassiveMetadataCaptureController();
        $controller->magRead('book', new MagazineStructureService($events), $converter, $htmlCache, new NullLogger());
        self::assertSame($chapter, $controller->parameters['chapters'][0]['event']);
        self::assertSame('<p>Chapter body</p>', $controller->parameters['chapters'][0]['content']);
        self::assertFalse($htmlCache->getItem('chapter_chapter-id')->isHit());
    }

    public function testArticleReadConvertsLocallyWithoutCachingViewerDependentHtml(): void
    {
        $article = $this->article(self::MEMBER)->setEventId('event-id')->setContent('Article body');
        $article->setRaw(['tags' => [['p', self::OTHER]]]);
        $articles = $this->createMock(ArticleRepository::class);
        $articles->expects(self::once())->method('findOneBy')->with(['slug' => 'story'], ['createdAt' => 'DESC'])->willReturn($article);
        $events = $this->createMock(EventRepository::class);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(static fn (string $class) => $class === Article::class ? $articles : $events);
        $converter = $this->localConverter();
        $converter->expects(self::once())->method('convertToHTML')->with('Article body', null, 30023, [['p', self::OTHER]])->willReturn('<p>Article body</p>');
        $htmlCache = new ArrayAdapter();
        $controller = new PassiveMetadataCaptureController();
        $controller->magArticle('book', 'category', 'story', $this->metadataWithMagazine(), $htmlCache, $em,
            $converter, new NullLogger(), new NostrEventParser());

        self::assertSame($article, $controller->parameters['article']);
        self::assertSame('<p>Article body</p>', $controller->parameters['content']);
        self::assertSame(UserMetadata::createDefault(self::MEMBER)->name, $controller->parameters['author']->name);
        self::assertFalse($htmlCache->getItem('article_event-id')->isHit());
    }

    public function testMissingMagazineArticleFollowsItsExactPublicAddressAndRelayHint(): void
    {
        $categoryCoordinate = '30040:' . self::AUTHOR . ':category';
        $articleCoordinate = '30023:' . self::MEMBER . ':story';
        $relay = 'wss://hint.example.com';
        $magazine = new Event();
        $magazine->setTags([['a', $categoryCoordinate]]);
        $category = new Event();
        $category->setTags([['a', $articleCoordinate, $relay]]);
        $metadata = $this->createMock(RedisCacheService::class);
        $metadata->method('getMagazineIndexLocally')->with('book')->willReturn($magazine);
        $articles = $this->createMock(ArticleRepository::class);
        $articles->expects(self::once())->method('findOneBy')->with(['pubkey' => self::MEMBER, 'slug' => 'story'])->willReturn(null);
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::once())->method('findByCoordinates')->with([$categoryCoordinate])
            ->willReturn([$categoryCoordinate => $category]);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(static fn (string $class) => $class === Article::class ? $articles : $events);
        $controller = new class extends PassiveMetadataCaptureController {
            protected function generateUrl(string $route, array $parameters = [], int $referenceType = 1): string
            {
                $this->parameters = $parameters;
                return '/' . $route;
            }
        };

        $response = $controller->magArticle('book', 'category', 'story', $metadata, new ArrayAdapter(), $em,
            $this->createMock(Converter::class), new NullLogger(), new NostrEventParser());

        self::assertSame('/article-naddr', $response->headers->get('Location'));
        self::assertSame([
            'pubkey' => self::MEMBER, 'identifier' => 'story', 'kind' => 30023, 'relays' => [$relay],
        ], (new NostrNip19Service())->decode($controller->parameters['naddr']));
    }

    private function metadata(array $cached = [], bool $magazine = false): RedisCacheService
    {
        $pool = new ArrayAdapter();
        foreach ($cached as $pubkey => $value) {
            $item = $pool->getItem('0_' . $pubkey);
            $item->set($value);
            $pool->save($item);
        }
        if ($magazine) {
            $event = new Event();
            $event->setKind(30040);
            $event->setTags([['d', 'book'], ['title', 'Book']]);
            $pool->get('magazine-index-book', static fn () => $event);
        }
        $users = $this->createMock(UserEntityRepository::class);
        $users->method('findByNpubs')->willReturn([]);
        $users->method('findOneBy')->willReturn(null);
        $dispatcher = $this->createMock(ProfileUpdateDispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $dispatcher->expects(self::never())->method('dispatchBatch');
        return new RedisCacheService($this->createMock(NostrClient::class), $pool,
            $this->createMock(EntityManagerInterface::class), new NullLogger(), $dispatcher, $users);
    }

    private function metadataWithMagazine(): RedisCacheService
    {
        return $this->metadata(magazine: true);
    }

    private function localConverter(): Converter
    {
        $converter = $this->createMock(Converter::class);
        $converter->expects(self::once())->method('withLocalRendering')
            ->willReturnCallback(static fn (callable $render): mixed => $render());
        return $converter;
    }

    private function structure(array $tags): MagazineStructureService
    {
        $result = $this->createMock(Result::class);
        $result->method('fetchAssociative')->willReturn([
            'id' => 'index', 'kind' => 30040, 'pubkey' => self::AUTHOR, 'tags' => json_encode($tags),
        ]);
        $connection = $this->createMock(Connection::class);
        $connection->method('executeQuery')->willReturn($result);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $em->method('getClassMetadata')->willReturn(new ClassMetadata(Event::class));
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagerForClass')->with(Event::class)->willReturn($em);
        return new MagazineStructureService(new EventRepository($registry));
    }

    private function article(string $pubkey): Article
    {
        return (new Article())->setPubkey($pubkey)->setSlug('story')->setKind(30023);
    }
}

class PassiveMetadataCaptureController extends DefaultController
{
    public array $parameters = [];

    protected function render(string $view, array $parameters = [], ?Response $response = null): Response
    {
        $this->parameters = $parameters;
        return new Response();
    }

    protected function generateUrl(string $route, array $parameters = [], int $referenceType = 1): string
    {
        return '/article';
    }
}
