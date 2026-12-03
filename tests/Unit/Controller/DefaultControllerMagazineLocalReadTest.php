<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\DefaultController;
use App\Entity\Article;
use App\Entity\Event;
use App\Repository\ArticleRepository;
use App\Repository\EventRepository;
use App\Service\BooksChapterLookup;
use App\Service\Cache\RedisCacheService;
use App\Service\Magazine\MagazineStructureService;
use App\Service\Search\ContentSearchService;
use App\Util\CommonMark\Converter;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class DefaultControllerMagazineLocalReadTest extends TestCase
{
    private const AUTHOR = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** @dataProvider chapterSources */
    public function testChapterReadDoesNotDispatchOrSubstituteAnotherAuthor(string $source): void
    {
        $controller = new MagazineCaptureController();
        $connection = $this->createMock(Connection::class);
        $result = $this->createMock(Result::class);
        $result->method('fetchAssociative')->willReturn([
            'id' => 'index', 'kind' => 30040, 'pubkey' => self::AUTHOR,
            'tags' => json_encode([['d', 'book'], ['a', '30041:' . self::AUTHOR . ':chapter', 'wss://relay.example']]),
        ]);
        $connection->expects(self::once())->method('executeQuery')->willReturn($result);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $em->method('getClassMetadata')->willReturn(new ClassMetadata(Event::class));
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagerForClass')->with(Event::class)->willReturn($em);
        $structureRepo = new EventRepository($registry);
        $repo = $this->createMock(EventRepository::class);
        $event = $this->chapter();
        $repo->expects(self::once())->method('findByNaddr')->with(30041, self::AUTHOR, 'chapter')
            ->willReturn($source === 'local' ? $event : null);
        $books = $this->createMock(BooksChapterLookup::class);
        $books->expects(self::never())->method('findLocally');
        $books->expects($source === 'local' ? self::never() : self::once())->method('findCached')
            ->willReturn($source === 'books' ? $event : null);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $cache = $this->createMock(CacheItemPoolInterface::class);
        $item = $this->createMock(CacheItemInterface::class);
        $item->method('isHit')->willReturn(true);
        $item->method('get')->willReturn('<p>Local chapter</p>');
        $cache->method('getItem')->willReturn($item);
        $controller->magChapter('book', 'chapter', $em, $repo, new MagazineStructureService($structureRepo), $books, $bus,
            $this->createMock(RedisCacheService::class), $this->createMock(Converter::class), $cache, new NullLogger());

        self::assertSame($source === 'missing' ? 'magazine/chapter_loading.html.twig' : 'magazine/chapter.html.twig', $controller->template);
        if ($source === 'missing') {
            self::assertSame('30041:' . self::AUTHOR . ':chapter', $controller->parameters['coordinate']);
            self::assertSame(['wss://relay.example'], $controller->parameters['relayHints']);
        } else {
            self::assertSame($event, $controller->parameters['chapter']);
        }
    }

    public static function chapterSources(): iterable
    {
        yield ['missing'];
        yield ['local'];
        yield ['books'];
    }

    public function testCategoryKeepsMissingAndPresentWikiOccurrencesInSignedOrderWithoutDispatch(): void
    {
        $missing = '30818:' . self::AUTHOR . ':missing';
        $present = '30818:' . self::AUTHOR . ':present';
        $articleCoordinate = '30023:' . self::AUTHOR . ':article';
        $result = $this->createMock(Result::class);
        $result->method('fetchAssociative')->willReturn(['tags' => json_encode([
            ['title', 'Category'], ['a', $missing], ['a', $articleCoordinate], ['a', $present], ['a', $missing],
        ])]);
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('executeQuery')->willReturn($result);
        $article = new Article();
        $articles = $this->createMock(ArticleRepository::class);
        $articles->method('findByCoordinates')->willReturn([$articleCoordinate => $article]);
        $wiki = new Event();
        $wiki->setKind(30818);
        $wiki->setPubkey(self::AUTHOR);
        $wiki->setCreatedAt(1);
        $wiki->setTags([['d', 'present'], ['title', 'Wiki title']]);
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::exactly(3))->method('findByNaddr')->willReturnCallback(
            static fn (int $kind, string $pubkey, string $slug) => $slug === 'present' ? $wiki : null
        );
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $em->method('getRepository')->willReturnCallback(
            static fn (string $class) => $class === Article::class ? $articles : $events
        );
        $search = $this->createMock(ContentSearchService::class);
        $search->method('findBySlugs')->willReturn([]);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $controller = new MagazineCaptureController();
        $controller->magCategory('book', 'category', $em, new MagazineStructureService($events),
            $this->createMock(RedisCacheService::class), new NullLogger(), $search, $bus);

        self::assertSame('pages/category.html.twig', $controller->template);
        $list = $controller->parameters['list'];
        self::assertCount(4, $list);
        self::assertSame($missing, $list[0]->coordinate);
        self::assertTrue($list[0]->isMissingWiki);
        self::assertSame($article, $list[1]);
        self::assertTrue($list[2]->isMagazineWiki);
        self::assertSame($missing, $list[3]->coordinate);
    }

    /** @dataProvider categoryTemplateItems */
    public function testCategoryTemplateShowsMissingReferencesAndValidStructuredData(array $list, int $count, ?object $magazine): void
    {
        $twig = new Environment(new ArrayLoader([
            'category' => file_get_contents(dirname(__DIR__, 3) . '/templates/pages/category.html.twig'),
            'layout.html.twig' => '{% block ogtags %}{% endblock %}{% block body %}{% endblock %}',
            'macros/jsonld.html.twig' => '{% macro breadcrumbs(items) %}[]{% endmacro %}{% macro articleListItem(item, position, flag) %}{"position":{{ position }}}{% endmacro %}',
        ]), ['autoescape' => 'html']);
        $twig->addFilter(new TwigFilter('trans', static fn (string $key): string => $key));
        $twig->addFunction(new TwigFunction('url', static fn (): string => 'https://example.test/'));
        $html = $twig->render('category', [
            'mag' => 'book', 'magazine' => $magazine,
            'category' => ['title' => 'Category'], 'index' => [], 'list' => $list,
            'app' => (object) ['request' => (object) ['uri' => 'https://example.test/']],
        ]);
        self::assertStringContainsString('30818:author:missing&lt;script&gt;', $html);
        self::assertStringNotContainsString('30818:author:missing<script>', $html);
        preg_match_all('~<script type="application/ld\\+json">\\s*(.*?)\\s*</script>~s', $html, $matches);
        self::assertCount(2, $matches[1]);
        $structuredData = json_decode($matches[1][1], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($count, $structuredData['mainEntity']['numberOfItems'] ?? 0);
    }

    public static function categoryTemplateItems(): iterable
    {
        $missing = (object) ['isMissingWiki' => true, 'coordinate' => '30818:author:missing<script>'];
        yield 'only missing' => [[$missing], 0, (object) ['title' => 'Book']];
        yield 'mixed' => [[$missing, (object) ['slug' => 'present', 'title' => 'Present'], $missing], 1, (object) ['title' => 'Book']];
        yield 'missing magazine' => [[$missing], 0, null];
    }

    private function chapter(): Event
    {
        $event = new Event();
        $event->setId('chapter-id');
        $event->setPubkey(self::AUTHOR);
        $event->setKind(30041);
        $event->setTags([['d', 'chapter']]);
        return $event;
    }
}

class MagazineCaptureController extends DefaultController
{
    public string $template;
    public array $parameters;

    protected function render(string $view, array $parameters = [], ?Response $response = null): Response
    {
        $this->template = $view;
        $this->parameters = $parameters;
        return new Response();
    }
}
