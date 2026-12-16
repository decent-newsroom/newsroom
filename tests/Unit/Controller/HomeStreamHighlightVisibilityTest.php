<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\Reader\HomeFeedController;
use App\Entity\Article;
use App\Entity\Event;
use App\Entity\Highlight;
use App\Enum\KindsEnum;
use App\Repository\ArticleRepository;
use App\Repository\EventRepository;
use App\Repository\HighlightRepository;
use App\Service\Cache\RedisViewStore;
use App\Service\LatestArticles\LatestArticlesExclusionPolicy;
use App\Service\LatestArticles\RecentArticlesFeed;
use App\Service\Reader\ContentAuthorAccessPolicy;
use App\Service\UserMuteListService;
use App\Tests\Unit\Support\HighlightSourceVisibilityFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\User\UserInterface;

final class HomeStreamHighlightVisibilityTest extends TestCase
{
    use HighlightSourceVisibilityFactory;

    private const AUTHOR = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const MUTED_AUTHOR = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const UNKNOWN_AUTHOR = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

    public static function activityAges(): iterable
    {
        yield 'both fresh' => [60, 120, true, true];
        yield 'only a fresh highlight' => [60, 172800, true, false];
        yield 'only a fresh comment' => [172800, 120, false, true];
        yield 'both stale' => [172800, 172800, false, false];
        yield 'future events' => [-3600, -3600, false, false];
    }

    /** @dataProvider activityAges */
    public function testRecentActivitySelectsOneHighlightAndCommentWithVisibleSources(
        int $highlightAge, int $commentAge, bool $showHighlight, bool $showComment,
    ): void
    {
        $now = time();
        $items = $highlights = $sources = [];
        for ($number = 1; $number <= 3; ++$number) {
            $id = self::id($number);
            $sourceId = self::id(100 + $number);
            $highlight = $this->event($id, 9802, [['e', $sourceId]]);
            $highlight->setContent('passage ' . $number);
            $highlight->setCreatedAt($now - $highlightAge - $number);
            $items[] = (new Highlight())->setEventId($id)->setPubkey(self::AUTHOR)
                ->setContent($highlight->getContent())->setCreatedAt($highlight->getCreatedAt())
                ->setRawEvent(['tags' => $highlight->getTags()]);
            $highlights[$id] = $highlight;
            if ($number > 1) {
                $sources[$sourceId] = $this->event($sourceId, 1, []);
            }
        }

        $publicCoordinate = '30023:' . self::AUTHOR . ':public';
        $exclusiveCoordinate = '30023:' . self::AUTHOR . ':exclusive';
        $publicArticle = (new Article())->setKind(KindsEnum::LONGFORM)->setPubkey(self::AUTHOR)
            ->setSlug('public')->setEventId(self::id(201))->setCreatedAt(801);
        $publicArticle->setRaw(['tags' => [['d', 'public']]]);
        $exclusiveArticle = (new Article())->setKind(KindsEnum::LONGFORM)->setPubkey(self::AUTHOR)
            ->setSlug('exclusive')->setEventId(self::id(202))->setCreatedAt(802)->setEssayistExclusive(true);
        $exclusiveArticle->setRaw(['tags' => [['d', 'exclusive']]]);
        $articles = $this->createMock(ArticleRepository::class);
        $articles->expects(self::exactly((int) $showComment))->method('findByCoordinates')->willReturn([
            $publicCoordinate => $publicArticle,
            $exclusiveCoordinate => $exclusiveArticle,
        ]);

        $comments = [];
        foreach ([$exclusiveCoordinate, $publicCoordinate, $publicCoordinate] as $index => $coordinate) {
            $comment = $this->event(self::id(301 + $index), KindsEnum::COMMENTS->value, [
                ['A', $coordinate], ['K', '30023'], ['a', $coordinate], ['k', '30023'],
            ]);
            $comment->setContent('comment ' . $index);
            $comment->setCreatedAt($now - $commentAge - $index);
            $comments[] = $comment;
        }

        $events = $this->createMock(EventRepository::class);
        $events->method('findByIds')->willReturn($highlights);
        $events->expects(self::once())->method('findRecentArticleComments')
            ->with(self::greaterThanOrEqual($now - 86400), self::greaterThanOrEqual($now), 30)
            ->willReturn($comments);
        $events->expects(self::exactly((int) $showHighlight))->method('findHighlightSourceTargets')
            ->willReturn(['eventIds' => $sources, 'coordinates' => []]);
        $feed = $this->createMock(HighlightRepository::class);
        $feed->expects(self::once())->method('findRecent')
            ->with(self::greaterThanOrEqual($now - 86400), self::greaterThanOrEqual($now), 30)
            ->willReturn($items);
        $security = $this->createMock(Security::class);
        $access = $this->makeHighlightPreviewAccess($security);
        $controller = new class extends HomeFeedController {
            public array $parameters = [];
            public string $view;

            public function render(string $view, array $parameters = [], ?Response $response = null): Response
            {
                $this->view = $view;
                $this->parameters = $parameters;
                return $response ?? new Response();
            }

            protected function getUser(): ?UserInterface
            {
                return null;
            }
        };

        $response = $controller->recentActivity(
            $feed,
            $this->makeHighlightVisibility($events, security: $security, access: $access),
            $events,
            $articles,
            $access,
            $this->createMock(UserMuteListService::class),
            $this->createMock(ContentAuthorAccessPolicy::class),
            $this->createMock(LatestArticlesExclusionPolicy::class),
            new NullLogger(),
        );

        self::assertSame('home/_recent_activity.html.twig', $controller->view);
        if ($showHighlight) {
            self::assertSame(self::id(2), $controller->parameters['recentHighlight']['id']);
            self::assertSame(self::id(102), $controller->parameters['recentHighlight']['event_ref']);
        } else {
            self::assertNull($controller->parameters['recentHighlight']);
        }
        self::assertSame($showComment ? ['event' => $comments[1], 'article' => $publicArticle] : null, $controller->parameters['recentComment']);
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function testCachedLatestArticlesUseTheirProfileWithoutQueryingTheDatabase(): void
    {
        $article = ['pubkey' => self::AUTHOR, 'slug' => 'article', 'title' => 'Cached article'];
        $profile = ['pubkey' => self::AUTHOR, 'name' => 'Cached writer', 'display_name' => 'Cached writer'];
        $views = $this->createMock(RedisViewStore::class);
        $views->expects(self::once())->method('fetchLatestArticles')->willReturn([[
            'article' => $article,
            'author' => null,
            'profiles' => [self::AUTHOR => $profile],
        ]]);
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::never())->method('findLatestMetadataByPubkeys');
        $articles = $this->createMock(ArticleRepository::class);
        $articles->expects(self::never())->method('findLatestForRecentFeed');
        $exclusionPolicy = $this->createMock(LatestArticlesExclusionPolicy::class);
        $exclusionPolicy->expects(self::once())->method('shouldExcludeArticleData')
            ->with($article, self::callback(static function (\stdClass $metadata): bool {
                return $metadata->name === 'Cached writer' && $metadata->display_name === 'Cached writer';
            }))
            ->willReturn(false);
        $feed = new RecentArticlesFeed($views, $exclusionPolicy, $articles, $events);

        $result = $feed->load([]);

        self::assertCount(1, $result['articles']);
        self::assertEquals((object) $article, $result['articles'][0]);
        self::assertSame('Cached writer', $result['authorsMetadata'][self::AUTHOR]->name);
    }

    /** @dataProvider unavailableArticleViews */
    public function testLatestArticlesUseLocalCandidatesWhenTheCacheHasNoUsableArticles(?array $cachedView): void
    {
        $views = $this->createMock(RedisViewStore::class);
        $views->expects(self::once())->method('fetchLatestArticles')->willReturn($cachedView);

        $article = (new Article())->setPubkey(self::AUTHOR)->setSlug('local')->setTitle('Local article');
        $missingProfile = (new Article())->setPubkey(self::UNKNOWN_AUTHOR)->setSlug('other')->setTitle('Unknown writer');
        $articles = $this->createMock(ArticleRepository::class);
        $articles->expects(self::once())->method('findLatestForRecentFeed')
            ->with(50, [self::MUTED_AUTHOR])->willReturn([$article, $missingProfile]);

        $metadata = $this->event(self::id(1), 0, []);
        $metadata->setContent('{"name":"Local writer"}');
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::once())->method('findLatestMetadataByPubkeys')
            ->with([self::AUTHOR, self::UNKNOWN_AUTHOR])->willReturn([self::AUTHOR => $metadata]);
        $feed = new RecentArticlesFeed($views, $this->createMock(LatestArticlesExclusionPolicy::class), $articles, $events);

        $result = $feed->load([self::MUTED_AUTHOR]);

        self::assertSame([$article], $result['articles']);
        self::assertSame('Local writer', $result['authorsMetadata'][self::AUTHOR]->name);
    }

    public static function unavailableArticleViews(): iterable
    {
        yield 'cache miss' => [null];
        yield 'empty cache' => [[]];
        yield 'all cached authors muted' => [[[
            'article' => ['pubkey' => self::MUTED_AUTHOR, 'slug' => 'muted', 'title' => 'Muted article'],
        ]]];
    }

    private function event(string $id, int $kind, array $tags): Event
    {
        $event = new Event();
        $event->setId($id);
        $event->setPubkey(self::AUTHOR);
        $event->setKind($kind);
        $event->setTags($tags);
        return $event;
    }

    private static function id(int $number): string
    {
        return str_pad(dechex($number), 64, '0', STR_PAD_LEFT);
    }
}
