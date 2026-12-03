<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\DefaultController;
use App\Entity\Article;
use App\Entity\Event;
use App\Repository\ArticleRepository;
use App\Repository\EventRepository;
use App\Repository\HiddenCoordinateRepository;
use App\Service\Magazine\MagazineStructureService;
use App\Service\Magazine\PublicationIndexClassifier;
use App\Service\Cache\RedisCacheService;
use App\Service\Search\ContentSearchService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\MessageBusInterface;

final class DefaultControllerMagazineCacheReadTest extends TestCase
{
    private const AUTHOR = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const CATEGORY = '30040:' . self::AUTHOR . ':category';
    private const CHAPTER = '30041:' . self::AUTHOR . ':chapter';
    private const ARTICLE = '30023:' . self::AUTHOR . ':story';

    public function testColdChapterFramePreservesSignedOrderAndDoesNotSave(): void
    {
        $chapter = $this->event('chapter-id', 30041, 'chapter', 'Chapter');
        $structure = $this->structure(
            [['a', self::CHAPTER], ['a', '30041:' . self::AUTHOR . ':missing'], ['a', self::CHAPTER]],
            [self::CHAPTER => $chapter],
        );
        $cache = new ArrayAdapter();
        $controller = new MagazineCacheCaptureController();
        $response = $controller->magChaptersFrame('book', $structure, $cache);
        self::assertSame('rendered-frame', $response->getContent());
        self::assertSame([true, false, true], array_column($controller->parameters['chapters'], 'fetched'));
        self::assertSame([self::CHAPTER, '30041:' . self::AUTHOR . ':missing', self::CHAPTER],
            array_column($controller->parameters['chapters'], 'coordinate'));
        self::assertFalse($cache->getItem('magazine_chapters_frame_book')->isHit());
    }

    public function testColdCategoryFrameReturnsLocalPreviewAndDoesNotSave(): void
    {
        $category = $this->event('category-id', 30040, 'category', 'Category');
        $category->setTags([['d', 'category'], ['title', 'Category'], ['a', self::ARTICLE]]);
        $article = (new Article())->setPubkey(self::AUTHOR)->setSlug('story')->setKind(30023);
        $articles = $this->createMock(ArticleRepository::class);
        $articles->expects(self::once())->method('findByCoordinates')->willReturn([self::ARTICLE => $article]);
        $em = $this->entityManager($articles);
        $cache = new ArrayAdapter();
        $controller = new MagazineCacheCaptureController();
        $controller->magCategoriesFrame('book', $em, $this->structure([['a', self::CATEGORY]], [self::CATEGORY => $category]), $cache);
        self::assertSame([['categorySlug' => 'category', 'categoryTitle' => 'Category', 'article' => $article]], $controller->parameters['previews']);
        self::assertFalse($cache->getItem('magazine_category_previews_book-id')->isHit());
    }

    public function testColdMagazineManifestPreservesLocalContentWithoutSaving(): void
    {
        $chapter = $this->event('chapter-id', 30041, 'chapter', 'Chapter');
        $chapter->setContent('Chapter content');
        $category = $this->event('category-id', 30040, 'category', 'Category');
        $category->setTags([['d', 'category'], ['title', 'Category'], ['a', self::ARTICLE]]);
        $article = (new Article())->setPubkey(self::AUTHOR)->setSlug('story')->setKind(30023)->setTitle('Story')->setContent('Article content');
        $events = $this->events([['a', self::CATEGORY], ['a', self::CHAPTER]],
            [self::CATEGORY => $category, self::CHAPTER => $chapter]);
        $articles = $this->createMock(ArticleRepository::class);
        $articles->method('findByCoordinates')->willReturn([self::ARTICLE => $article]);
        $em = $this->entityManager($articles, $events);
        $cache = new ArrayAdapter();
        $response = (new MagazineCacheCaptureController())->magManifest('book', $em, new MagazineStructureService($events), new NullLogger(), $cache);
        $data = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Article content', $data['categories'][0]['articles'][0]['content']);
        self::assertSame('Chapter content', $data['chapters'][0]['content']);
        self::assertSame(['totalCategories' => 1, 'totalArticles' => 1, 'totalChapters' => 1], $data['stats']);
        self::assertFalse($cache->getItem('magazine_manifest_v1_book-id_10')->isHit());
    }

    public function testColdGlobalManifestFiltersAndDoesNotSave(): void
    {
        $event = $this->event('book-id', 30040, 'book', 'Magazine');
        $hidden = $this->event('hidden-id', 30040, 'hidden', 'Hidden');
        $event->setTags([['d', 'book'], ['title', 'Magazine'], ['a', self::CATEGORY]]);
        $hidden->setTags([['d', 'hidden'], ['title', 'Hidden'], ['a', self::CATEGORY]]);
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::once())->method('findBy')->willReturn([$event, $hidden]);
        $em = $this->entityManager($this->createMock(ArticleRepository::class), $events);
        $hiddenRepo = $this->createMock(HiddenCoordinateRepository::class);
        $hiddenRepo->method('findAllCoordinates')->willReturn(['30040:' . self::AUTHOR . ':hidden']);
        $cache = new ArrayAdapter();
        $response = (new MagazineCacheCaptureController())->magazinesManifest($em, $hiddenRepo, new NullLogger(), $cache, new PublicationIndexClassifier());
        $data = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['book'], array_column($data['dataset'], 'slug'));
        self::assertSame(1, $data['stats']['totalMagazines']);
        self::assertFalse($cache->getItem('magazines_manifest_v2')->isHit());
    }

    public function testWarmFrameAndManifestsUseExistingValuesWithoutRebuilding(): void
    {
        $cache = new ArrayAdapter();
        foreach (['magazine_chapters_frame_book' => 'cached-frame', 'magazines_manifest_v2' => ['cached' => 'global'],
            'magazine_manifest_v1_book-id_10' => ['cached' => 'book']] as $key => $value) {
            $item = $cache->getItem($key);
            $item->set($value);
            $cache->save($item);
        }
        $events = $this->events([], []);
        $events->expects(self::never())->method('findByCoordinates');
        $em = $this->entityManager($this->createMock(ArticleRepository::class), $events);
        $controller = new MagazineCacheCaptureController();
        self::assertSame('cached-frame', $controller->magChaptersFrame('book', new MagazineStructureService($events), $cache)->getContent());
        self::assertSame(['cached' => 'book'], json_decode($controller->magManifest('book', $em, new MagazineStructureService($events), new NullLogger(), $cache)->getContent(), true));
        self::assertSame(['cached' => 'global'], json_decode($controller->magazinesManifest($em, $this->createMock(HiddenCoordinateRepository::class), new NullLogger(), $cache, new PublicationIndexClassifier())->getContent(), true));
    }

    public function testWarmCategoryPreviewReusesCachedPayloadWithoutRebuilding(): void
    {
        $cache = new ArrayAdapter();
        $item = $cache->getItem('magazine_category_previews_book-id');
        $item->set([['categorySlug' => 'cached', 'categoryTitle' => 'Cached category', 'articleCoordinate' => null]]);
        $cache->save($item);
        $events = $this->events([['a', self::CATEGORY]], []);
        $events->expects(self::never())->method('findByCoordinates');
        $controller = new MagazineCacheCaptureController();
        $controller->magCategoriesFrame('book', $this->entityManager($this->createMock(ArticleRepository::class), $events),
            new MagazineStructureService($events), $cache);
        self::assertSame([['categorySlug' => 'cached', 'categoryTitle' => 'Cached category', 'article' => null]], $controller->parameters['previews']);
    }

    public function testMissingMagazineManifestReturns404WithoutCacheWrite(): void
    {
        $result = $this->createMock(Result::class);
        $result->method('fetchAssociative')->willReturn(false);
        $connection = $this->createMock(Connection::class);
        $connection->method('executeQuery')->willReturn($result);
        $events = $this->createMock(EventRepository::class);
        $events->method('getConnection')->willReturn($connection);
        $cache = new ArrayAdapter();
        $response = (new MagazineCacheCaptureController())->magManifest('missing',
            $this->entityManager($this->createMock(ArticleRepository::class), $events), new MagazineStructureService($events), new NullLogger(), $cache);
        self::assertSame(404, $response->getStatusCode());
        self::assertSame(['error' => 'Magazine not found'], json_decode($response->getContent(), true));
    }

    public function testMissingCategoryReturns404InsteadOfServerError(): void
    {
        $result = $this->createMock(Result::class);
        $result->method('fetchAssociative')->willReturn(false);
        $connection = $this->createMock(Connection::class);
        $connection->method('executeQuery')->willReturn($result);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $cache = $this->createMock(RedisCacheService::class);
        $cache->expects(self::once())->method('getMagazineIndexLocally')->with('book')->willReturn(null);
        $this->expectException(NotFoundHttpException::class);
        (new MagazineCacheCaptureController())->magCategory('book', 'missing', $em,
            $this->structure([], []), $cache, new NullLogger(), $this->createMock(ContentSearchService::class),
            $this->createMock(MessageBusInterface::class));
    }

    private function structure(array $tags, array $map): MagazineStructureService
    {
        return new MagazineStructureService($this->events($tags, $map));
    }

    private function events(array $tags, array $map): EventRepository
    {
        $result = $this->createMock(Result::class);
        $result->method('fetchAssociative')->willReturn([
            'id' => 'book-id', 'kind' => 30040, 'pubkey' => self::AUTHOR, 'created_at' => 10,
            'tags' => json_encode([['d', 'book'], ['title', 'Book'], ...$tags]),
        ]);
        $connection = $this->createMock(Connection::class);
        $connection->method('executeQuery')->willReturn($result);
        $events = $this->createMock(EventRepository::class);
        $events->method('getConnection')->willReturn($connection);
        $events->method('findByCoordinates')->willReturnCallback(static function (array $coordinates) use ($map): array {
            return array_intersect_key($map, array_flip($coordinates));
        });
        return $events;
    }

    private function entityManager(ArticleRepository $articles, ?EventRepository $events = null): EntityManagerInterface
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(static fn (string $class) => $class === Article::class ? $articles : $events);
        $em->expects(self::never())->method('persist');
        $em->expects(self::never())->method('flush');
        return $em;
    }

    private function event(string $id, int $kind, string $slug, string $title): Event
    {
        $event = new Event();
        $event->setId($id);
        $event->setKind($kind);
        $event->setPubkey(self::AUTHOR);
        $event->setCreatedAt(10);
        $event->setTags([['d', $slug], ['title', $title]]);
        return $event;
    }
}

class MagazineCacheCaptureController extends DefaultController
{
    public array $parameters = [];

    protected function renderView(string $view, array $parameters = []): string
    {
        $this->parameters = $parameters;
        return 'rendered-frame';
    }

    protected function render(string $view, array $parameters = [], ?Response $response = null): Response
    {
        $this->parameters = $parameters;
        return new Response('rendered-frame');
    }

    protected function generateUrl(string $route, array $parameters = [], int $referenceType = 1): string
    {
        return '/' . $route;
    }
}
