<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Dto\UserMetadata;
use App\Repository\EventRepository;
use App\Service\Cache\RedisViewStore;
use App\Entity\Article;
use App\Entity\Event;
use App\Service\Cache\RedisCacheService;
use App\Service\Nostr\NostrKeyService;
use App\Service\Reader\ContentAuthorAccessPolicy;
use App\Service\Nostr\NostrNip19Service;
use App\Service\Reader\FeaturedWritersRecommendations;
use App\Util\ForumTopics;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

final class HomePageTest extends WebTestCase
{
    public function testGuestHomePageProvidesMobileNavigationAndDefersRecentActivity(): void
    {
        $client = static::createClient();

        $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('button.site-header__menu[aria-controls="leftNav"]');
        self::assertSelectorExists('.app-shell[data-controller~="ui--sidebar-toggle"] #leftNav.app-sidebar');
        self::assertSelectorCount(1, '#leftNav');
        self::assertSelectorExists('#home-stream-content .content-stream');
        self::assertSelectorNotExists('#home-stream-content[src]');
        self::assertSelectorNotExists('#home-stream-content [data-stream-key^="highlight:"]');
        self::assertSelectorExists('aside#rightNav turbo-frame#home-recent-activity[loading="lazy"][src="/home/recent-activity"]');
        self::assertSelectorNotExists('.profile-tabs');
        self::assertSelectorTextContains('h1', 'Follow good ideas further.');
    }

    public function testDiscoverHasOnlyOneCanonicalHome(): void
    {
        $client = static::createClient();
        $client->request('GET', '/discover');
        self::assertResponseRedirects('/', 301);
        self::assertSame(86400, $client->getResponse()->getMaxAge());
    }

    public function testDiscoverRecentFrameUsesCachedArticleAndAuthor(): void
    {
        $client = static::createClient();
        $pubkey = str_repeat('a', 64);
        $views = $this->createMock(RedisViewStore::class);
        $views->expects(self::once())->method('fetchLatestArticles')->willReturn([[
            'article' => [
                'id' => 1,
                'pubkey' => $pubkey,
                'kind' => 30023,
                'slug' => 'cached-discover-article',
                'title' => 'Cached Discover article',
                'publishedAt' => '2026-01-01T00:00:00+00:00',
                'createdAt' => '2026-01-01T00:00:00+00:00',
                'summary' => null,
                'image' => null,
            ],
            'author' => ['pubkey' => $pubkey, 'name' => 'Cached Discover writer'],
        ]]);
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::never())->method('findLatestMetadataByPubkeys');
        $authorAccess = $this->createMock(ContentAuthorAccessPolicy::class);
        $authorAccess->expects(self::once())->method('suppressedPubkeys')->with([$pubkey])->willReturn([]);
        static::getContainer()->set(RedisViewStore::class, $views);
        static::getContainer()->set(EventRepository::class, $events);
        static::getContainer()->set(ContentAuthorAccessPolicy::class, $authorAccess);

        $client->request('GET', '/discover/tab/recent', server: ['HTTP_TURBO_FRAME' => 'discover-tab-content']);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('turbo-frame#discover-tab-content .article-card__title-link', 'Cached Discover article');
        self::assertSelectorTextContains('turbo-frame#discover-tab-content .article-card .metadata', 'Cached Discover writer');
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('private'));
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
    }

    public function testPublicationLookupFailureStillServesTheRecentFeed(): void
    {
        $client = static::createClient();
        $pubkey = str_repeat('a', 64);
        $views = $this->createMock(RedisViewStore::class);
        $views->method('fetchLatestArticles')->willReturn([[
            'article' => ['id' => 1, 'pubkey' => $pubkey, 'kind' => 30023, 'slug' => 'available',
                'title' => 'Available article', 'createdAt' => '2026-01-01', 'publishedAt' => '2026-01-01',
                'summary' => null, 'image' => null],
            'author' => ['pubkey' => $pubkey, 'name' => 'Writer'],
        ]]);
        $events = $this->createMock(EventRepository::class);
        $events->method('findRecentPublicationIndexIds')->willThrowException(new \RuntimeException('Unavailable'));
        $events->method('findBy')->willThrowException(new \RuntimeException('Unavailable'));
        $access = $this->createMock(ContentAuthorAccessPolicy::class);
        $access->expects(self::once())->method('suppressedPubkeys')->with([$pubkey])->willReturn([]);
        static::getContainer()->set(RedisViewStore::class, $views);
        static::getContainer()->set(EventRepository::class, $events);
        static::getContainer()->set(ContentAuthorAccessPolicy::class, $access);

        $client->request('GET', '/home/stream');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#home-stream-content [role="status"]');
        self::assertSelectorTextContains('#home-stream-content .article-card__title-link', 'Available article');
    }

    public function testHomeProvidesCompactTopicLinksBelowSearch(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form.stream-search + nav.stream-topics[aria-label="Topics"]');
        self::assertSelectorCount(count(ForumTopics::TOPICS), '.stream-topics a');
        foreach (ForumTopics::TOPICS as $key => $topic) {
            $link = $crawler->filter('.stream-topics a[href="/topics?main=' . $key . '"]');
            self::assertCount(1, $link);
            self::assertSame($topic['name'], trim($link->text()));
        }
    }

    public function testHomePaginationCanReturnJustTheRequestedFrame(): void
    {
        $client = static::createClient();
        $client->request('GET', '/?page=2', server: ['HTTP_TURBO_FRAME' => 'home-stream-content']);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#home-stream-content .content-stream');
        self::assertSelectorNotExists('.stream-masthead');
        self::assertContains('Turbo-Frame', $client->getResponse()->getVary());
    }

    public function testPublicStreamRouteDoesNotResolveAsAVanityProfile(): void
    {
        $client = static::createClient();
        $client->request('GET', '/home/stream');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('turbo-frame#home-stream-content .content-stream');
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('private'));
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
    }

    public function testRecentActivityRequestRendersOnlyTheSidebarFrame(): void
    {
        $client = static::createClient();
        $client->request('GET', '/home/recent-activity', server: ['HTTP_TURBO_FRAME' => 'home-recent-activity']);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('turbo-frame#home-recent-activity');
        self::assertSelectorNotExists('#home-stream-content');
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('private'));
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
    }

    public function testRecentActivityShowsTextReferenceWithoutANostrSourceLink(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $metadata = $this->createMock(RedisCacheService::class);
        $metadata->method('getMetadata')->willReturn(new UserMetadata(name: 'Local reader'));
        $container->set(RedisCacheService::class, $metadata);

        $crawler = new Crawler($container->get(Environment::class)->render('home/_recent_activity.html.twig', [
            'recentHighlight' => [
                'id' => str_repeat('b', 64),
                'pubkey' => str_repeat('a', 64),
                'content' => 'A quoted passage',
                'created_at' => 1300,
                'refs' => \App\Service\Reader\HighlightTags::parse([['r', 'Print edition']]),
            ],
            'recentComment' => null,
        ]));

        self::assertStringContainsString('Print edition', $crawler->filter('.highlight-annotations')->text());
        self::assertCount(0, $crawler->filter('.recent-activity__source, .highlight-annotations a'));
        self::assertCount(1, $crawler->filter('.recent-activity__permalink'));
    }

    /** @dataProvider recentActivitySources */
    public function testRecentActivityRendersExcerptsAndLinksToTheirSources(string $slug, bool $exactSource): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $pubkey = str_repeat('a', 64);
        $nip19 = new NostrNip19Service();
        $sourceId = str_repeat('b', 64);
        $sourceAddress = $nip19->encodeAddr($pubkey, 'source', 30023);
        $author = $this->createMock(RedisCacheService::class);
        $author->expects(self::exactly(2))->method('getMetadata')->with($pubkey, false)
            ->willReturn(new UserMetadata(name: 'Local writer'));
        $container->set(RedisCacheService::class, $author);

        $comment = new Event();
        $comment->setPubkey($pubkey);
        $comment->setContent('Comment text');
        $comment->setCreatedAt(1200);
        $article = (new Article())->setPubkey($pubkey)->setSlug($slug)->setTitle('Discussed article');

        $crawler = new Crawler($container->get(Environment::class)->render('home/_recent_activity.html.twig', [
            'recentHighlight' => [
                'id' => str_repeat('c', 64),
                'pubkey' => $pubkey,
                'content' => 'A <script>quoted passage</script>',
                'created_at' => 1300,
                'event_ref' => $exactSource ? $sourceId : null,
                'naddr' => $sourceAddress,
                'article_title' => 'Source article',
            ],
            'recentComment' => ['event' => $comment, 'article' => $article],
        ]));

        self::assertSame('A <script>quoted passage</script>', $crawler->filter('blockquote')->text());
        self::assertCount(0, $crawler->filter('script'));
        self::assertCount(2, $crawler->filter('time[datetime]'));
        self::assertSame('Local writer', $crawler->filter('.recent-activity__byline a')->first()->text());
        $links = $crawler->filter('a.recent-activity__source[data-turbo-frame="_top"]');
        self::assertCount(2, $links);
        self::assertSame('/e/' . ($exactSource ? $nip19->encodeNote($sourceId) : $sourceAddress), $links->first()->attr('href'));
        self::assertSame($exactSource ? 'View source' : 'Source article View source', $links->first()->text());
        self::assertSame('Discussed article Read the discussion', $links->last()->text());
        $articlePath = $slug === '' ? '/d-empty' : '/d/' . $slug;
        self::assertSame('/p/' . $nip19->encodeNpub($pubkey) . $articlePath . '#article-comments', $links->last()->attr('href'));
    }

    public static function recentActivitySources(): iterable
    {
        yield 'exact highlight source and named article' => ['article', true];
        yield 'addressable highlight source and empty article slug' => ['', false];
    }

    public function testFeaturedPackCardsRenderInsideTheHomeStream(): void
    {
        $client = static::createClient();
        $keys = new NostrKeyService();
        $packNpub = $keys->convertPublicKeyToBech32(str_repeat('a', 64));
        $members = [];
        for ($i = 1; $i <= 8; ++$i) {
            $members[] = [
                'npub' => $keys->convertPublicKeyToBech32(str_pad(dechex($i), 64, '0', STR_PAD_LEFT)),
                'metadata' => new UserMetadata(displayName: 'Writer ' . $i . ($i === 1 ? ' <script>' : ''), about: 'A short biography'),
            ];
        }
        $recommendations = $this->getMockBuilder(FeaturedWritersRecommendations::class)
            ->disableOriginalConstructor()->onlyMethods(['load'])->getMock();
        $recommendations->expects(self::once())->method('load')->willReturn([
            'packNpub' => $packNpub,
            'packDtag' => 'featured',
            'personal' => false,
            'members' => $members,
        ]);
        static::getContainer()->set(FeaturedWritersRecommendations::class, $recommendations);

        $crawler = $client->request('GET', '/home/stream');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#home-stream-content .content-stream .featured-people[data-controller~="ui--carousel"]');
        self::assertSelectorCount(8, '.featured-people__card[data-turbo-frame="_top"]');
        self::assertSelectorTextContains('.featured-people', 'Writers to discover');
        self::assertSelectorNotExists('.featured-people script');
        self::assertSelectorExists('.featured-people__track[tabindex="0"]');
        self::assertSame(
            array_map(static fn (array $member): string => '/p/' . $member['npub'], $members),
            $crawler->filter('a.featured-people__card')->each(static fn (Crawler $card): ?string => $card->attr('href')),
        );
        $rows = $crawler->filter('.content-stream__entry')->count();
        $precedingRows = 0;
        $carousel = $crawler->filter('.featured-people')->first()->getNode(0);
        for ($node = $carousel->previousSibling; $node !== null; $node = $node->previousSibling) {
            if ($node instanceof \DOMElement && str_contains(' ' . $node->getAttribute('class') . ' ', ' content-stream__entry ')) {
                ++$precedingRows;
            }
        }
        self::assertSame(min(5, $rows), $precedingRows);
        self::assertLessThanOrEqual(20, $rows);
    }

    public function testAnEmptyStreamStillRendersSuggestions(): void
    {
        $client = static::createClient();
        $client->request('GET', '/');
        $npub = (new NostrKeyService())->convertPublicKeyToBech32(str_repeat('a', 64));
        $member = ['npub' => $npub, 'metadata' => new UserMetadata(name: 'A writer')];
        $html = static::getContainer()->get(Environment::class)->render('content_stream/_items.html.twig', [
            'rows' => [],
            'feedBreaks' => [0 => [$member]],
            'featuredPeople' => ['packNpub' => $npub, 'packDtag' => 'featured', 'personal' => true],
        ]);
        $crawler = new Crawler($html);
        self::assertCount(1, $crawler->filter('.stream-empty'));
        self::assertCount(1, $crawler->filter('.featured-people__card'));
        self::assertStringContainsString('A writer', $crawler->filter('.featured-people')->text());
        self::assertStringContainsString('From your selected follow pack', $crawler->filter('.featured-people')->text());
    }

    public function testFollowPackRouteSupportsSlashesInTheIdentifier(): void
    {
        self::bootKernel();
        $npub = (new NostrKeyService())->convertPublicKeyToBech32(str_repeat('a', 64));
        $router = static::getContainer()->get('router');
        $url = $router->generate('follow_pack_view', ['npub' => $npub, 'dtag' => 'featured/writers']);
        $route = $router->match(rawurldecode($url));

        self::assertSame('follow_pack_view', $route['_route']);
        self::assertSame($npub, $route['npub']);
        self::assertSame('featured/writers', $route['dtag']);
    }
}
