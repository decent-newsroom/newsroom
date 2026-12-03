<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\Reader\ForumController;
use App\Controller\Reader\HomeFeedController;
use App\Entity\Article;
use App\Entity\Event;
use App\Entity\User;
use App\Enum\KindsEnum;
use App\Repository\ArticleRepository;
use App\Repository\EventRepository;
use App\Repository\SubscriptionChangeRepository;
use App\Repository\UpdateRepository;
use App\Repository\UpdateSubscriptionRepository;
use App\Repository\UserEntityRepository;
use App\Service\Cache\RedisCacheService;
use App\Service\Cache\RedisViewStore;
use App\Service\FollowPackService;
use App\Service\HighlightFeedService;
use App\Service\LatestArticles\LatestArticlesExclusionPolicy;
use App\Service\Nostr\NostrRequestExecutor;
use App\Service\Nostr\NostrKeyService;
use App\Service\Nostr\NostrNip19Service;
use App\Service\Nostr\RelaySetFactory;
use App\Service\Nostr\UserProfileService;
use App\Service\Nostr\UserRelayListService;
use App\Service\Search\ArticleSearchFactory;
use App\Service\Search\ArticleSearchInterface;
use App\Service\Search\ContentSearchService;
use App\Service\Reader\ContentAuthorAccessPolicy;
use App\Service\Reader\ContentStreamBuilder;
use App\Service\Reader\FeaturedWritersFeed;
use App\Service\Reader\FeaturedWritersRecommendations;
use App\Service\Reader\PublicationIndexStream;
use App\Service\Update\SubscriptionFeed;
use App\Service\Update\SubscriptionSource;
use App\Service\Update\UpdateMatcher;
use App\Service\UserMuteListService;
use App\Tests\Unit\Support\HighlightSourceVisibilityFactory;
use Doctrine\ORM\EntityManagerInterface;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\User\UserInterface;

final class LocalInterestReadsTest extends TestCase
{
    use HighlightSourceVisibilityFactory;

    private const PUBKEY = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const OTHER = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    public function testMyInterestsUsesLocalListAndReferencedAndOwnedSets(): void
    {
        $list = $this->event([
            ['t', ' #Bitcoin '], ['a', '30015:' . self::OTHER . ':followed:part', 'wss://hint'],
            ['t', 'NEWS'], ['alt', 'preserve me'],
        ]);
        $followed = $this->event([['d', 'followed:part'], ['title', 'Followed'], ['t', 'Space']]);
        $own = $this->event([['d', 'mine'], ['title', 'Mine'], ['t', 'Books']])->setDTag('mine');
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::exactly(2))->method('findLatestByPubkeyAndKind')
            ->with(self::PUBKEY, KindsEnum::INTERESTS->value)->willReturn($list);
        $events->expects(self::once())->method('findByNaddr')
            ->with(KindsEnum::INTEREST_SETS->value, self::OTHER, 'followed:part')->willReturn($followed);
        $events->expects(self::once())->method('findAllByPubkeyAndKind')
            ->with(self::PUBKEY, KindsEnum::INTEREST_SETS->value)->willReturn([$own]);
        $search = $this->createMock(ContentSearchService::class);
        $search->expects(self::once())->method('searchByTopics')
            ->with(['space', 'books', 'bitcoin', 'news'], 200)->willReturn([]);
        $controller = $this->forum($this->user());

        $controller->myInterests($search, $this->profiles($events), Request::create('/my-interests'));

        self::assertSame(['bitcoin', 'news'], $controller->parameters['currentInterestTags']);
        $sets = $controller->parameters['userInterests']['isets']['subcategories'];
        self::assertTrue($sets[self::OTHER . ':followed:part']['followed']);
        self::assertFalse($sets[self::OTHER . ':followed:part']['owned']);
        self::assertTrue($sets[self::PUBKEY . ':mine']['owned']);
        self::assertFalse($sets[self::PUBKEY . ':mine']['followed']);
        self::assertSame('preserve me', $list->getTags()[3][1]);
    }

    public function testInterestSetViewRestrictsAuthorToLocallyRelevantSets(): void
    {
        $list = $this->event([['a', '30015:' . self::OTHER . ':shared']]);
        $shared = $this->event([['d', 'shared'], ['t', 'Science']]);
        $events = $this->createMock(EventRepository::class);
        $events->method('findLatestByPubkeyAndKind')->with(self::PUBKEY, KindsEnum::INTERESTS->value)->willReturn($list);
        $events->method('findByNaddr')->with(KindsEnum::INTEREST_SETS->value, self::OTHER, 'shared')->willReturn($shared);
        $events->method('findAllByPubkeyAndKind')->willReturn([]);
        $search = $this->createMock(ContentSearchService::class);
        $search->expects(self::once())->method('searchByTopics')->with(['science'], 200)->willReturn([]);
        $controller = $this->forum($this->user());
        $profile = $this->profiles($events);

        $controller->interestSetView('shared', $search, $profile, Request::create('/my-interests/set/shared?author=' . self::OTHER));
        self::assertSame(self::OTHER, $controller->parameters['set']['pubkey']);
        self::assertTrue($controller->parameters['set']['followed']);

        $this->expectException(NotFoundHttpException::class);
        $controller->interestSetView('shared', $search, $profile, Request::create('/my-interests/set/shared?author=' . self::PUBKEY));
    }

    public function testMissingInterestListDoesNotSearchOrFetch(): void
    {
        $events = $this->createMock(EventRepository::class);
        $events->method('findLatestByPubkeyAndKind')->willReturn(null);
        $events->method('findAllByPubkeyAndKind')->willReturn([]);
        $search = $this->createMock(ContentSearchService::class);
        $search->expects(self::never())->method('searchByTopics');
        $controller = $this->forum($this->user());

        $controller->myInterests($search, $this->profiles($events), Request::create('/my-interests'));

        self::assertSame([], $controller->parameters['currentInterestTags']);
        self::assertNull($controller->parameters['userInterests']);
    }

    public function testCurrentTagsEndpointPreservesAllRawTags(): void
    {
        $tags = [['t', '#Bitcoin', 'extra'], ['a', '30015:' . self::OTHER . ':set', 'wss://hint'], ['alt', 'description']];
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::once())->method('findLatestByPubkeyAndKind')
            ->with(self::PUBKEY, KindsEnum::INTERESTS->value)->willReturn($this->event($tags));

        $response = $this->forum($this->user())->currentInterestTags($events);

        self::assertSame(['tags' => $tags], json_decode($response->getContent(), true));
    }

    public function testInvalidLocalIdentityDoesNotFetchInterests(): void
    {
        $user = new User();
        $user->setLocalIdentifier('local-only');
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::never())->method('findLatestByPubkeyAndKind');
        $events->expects(self::never())->method('findAllByPubkeyAndKind');
        $search = $this->createMock(ContentSearchService::class);
        $search->expects(self::never())->method('searchByTopics');
        $controller = $this->forum($user);

        $controller->myInterests($search, $this->profiles($events), Request::create('/my-interests'));

        self::assertSame([], $controller->parameters['currentInterestTags']);
        self::assertNull($controller->parameters['userInterests']);
    }

    public function testPersonalArticleInterestsUseLocalTagsAndKeepMutedAuthorsExcluded(): void
    {
        $list = $this->event([['t', ' #Bitcoin '], ['t', 'NEWS'], ['a', '30015:' . self::OTHER . ':set']]);
        $follows = $this->event([]);
        $events = $this->createMock(EventRepository::class);
        $events->method('findLatestByPubkeyAndKind')->willReturnCallback(
            static fn (string $pubkey, int $kind) => $pubkey === self::PUBKEY
                ? match ($kind) {
                    KindsEnum::FOLLOWS->value => $follows,
                    KindsEnum::INTERESTS->value => $list,
                    default => null,
                } : null,
        );
        $muted = $this->createMock(UserMuteListService::class);
        $muted->method('getMutedPubkeys')->with(self::PUBKEY)->willReturn([self::OTHER]);
        $article = $this->createMock(Article::class);
        $article->method('getPubkey')->willReturn(self::OTHER);
        $article->method('getSlug')->willReturn('muted');
        $search = $this->createMock(ArticleSearchInterface::class);
        $search->method('isAvailable')->willReturn(true);
        $search->expects(self::once())->method('findByTopics')->with(['bitcoin', 'news'], 50, 0)->willReturn([$article]);
        $factory = $this->createMock(ArticleSearchFactory::class);
        $factory->method('create')->willReturn($search);
        $articles = $this->createMock(ArticleRepository::class);
        $articles->method('findArticlesWithComments')->willReturn(['articles' => [], 'commentCounts' => []]);
        $controller = new class($this->user()) extends HomeFeedController {
            public function __construct(private User $user) {}
            protected function getUser(): ?UserInterface { return $this->user; }
        };
        $method = new \ReflectionMethod(HomeFeedController::class, 'personalArticlesData');

        $data = $method->invoke(
            $controller, $articles, $events, $this->profiles($events),
            $this->createMock(RedisCacheService::class), $this->createMock(LatestArticlesExclusionPolicy::class),
            $factory, $muted, new NullLogger(),
        );

        self::assertSame([], $data['articles']);
        self::assertSame([], $data['sourceLabels']);
    }

    /** @dataProvider localFollowsAvailability */
    public function testSignedInStreamRouteReadsInterestsFromLocalEvent(bool $hasFollows): void
    {
        $list = $this->event([['t', '#News']]);
        $follows = $hasFollows ? $this->event([]) : null;
        $events = $this->createMock(EventRepository::class);
        $events->method('findLatestByPubkeyAndKind')->willReturnCallback(
            static fn (string $pubkey, int $kind) => $pubkey === self::PUBKEY
                ? match ($kind) {
                    KindsEnum::FOLLOWS->value => $follows,
                    KindsEnum::INTERESTS->value => $list,
                    default => null,
                } : null,
        );
        $articles = $this->createMock(ArticleRepository::class);
        $articles->method('findArticlesWithComments')->willReturn(['articles' => [], 'commentCounts' => []]);
        $search = $this->createMock(ArticleSearchInterface::class);
        $search->method('isAvailable')->willReturn(true);
        $search->expects(self::once())->method('findByTopics')->with(['news'], 50, 0)->willReturn([]);
        $factory = $this->createMock(ArticleSearchFactory::class);
        $factory->method('create')->willReturn($search);
        $views = $this->createMock(RedisViewStore::class);
        $views->method('fetchLatestArticles')->willReturn([]);
        $cache = $this->createMock(RedisCacheService::class);
        $security = $this->createMock(Security::class);
        $access = $this->makeHighlightPreviewAccess($security);
        $updates = $this->createMock(UpdateRepository::class);
        $subscriptions = $this->createMock(UpdateSubscriptionRepository::class);
        $nip19 = new NostrNip19Service();
        $subscriptionFeed = new SubscriptionFeed(
            $updates, $events, $articles, $this->createMock(SubscriptionChangeRepository::class),
            new SubscriptionSource($nip19, $events), $access, $this->createMock(UpdateMatcher::class), $nip19,
        );
        $controller = new class($subscriptionFeed, $this->user()) extends HomeFeedController {
            public array $parameters = [];
            public function __construct(SubscriptionFeed $feed, private User $user) { parent::__construct($feed); }
            protected function getUser(): ?UserInterface { return $this->user; }
            public function render(string $view, array $parameters = [], ?Response $response = null): Response
            {
                $this->parameters = $parameters;
                return $response ?? new Response();
            }
        };
        $feed = $this->createMock(HighlightFeedService::class);
        $feed->method('loadLatestHighlights')->willReturn(['highlights' => []]);
        $featured = new FeaturedWritersFeed($this->createMock(UserEntityRepository::class), $articles, $cache);
        $index = new PublicationIndexStream($this->createMock(EventRepository::class), $access, $security, new NostrKeyService());

        $response = $controller->contentStream(
            Request::create('/home/stream'), $cache, $views, $this->createMock(LatestArticlesExclusionPolicy::class),
            $factory, $articles, $events, $this->profiles($events), $this->createMock(UserMuteListService::class),
            $this->createMock(FollowPackService::class), $updates, $subscriptions, new NullLogger(),
            $this->createMock(ContentSearchService::class), $feed, $featured,
            $this->createMock(FeaturedWritersRecommendations::class), new ContentStreamBuilder(),
            $this->createMock(ContentAuthorAccessPolicy::class), $index, $this->makeHighlightVisibility($events, security: $security),
        );

        self::assertSame([], $controller->parameters['rows']);
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function testActualHomeRoutesAndForumRoutesAreBoundAsExpected(): void
    {
        $stream = (new \ReflectionMethod(HomeFeedController::class, 'contentStream'))->getAttributes(Route::class)[0]->newInstance();
        $tab = (new \ReflectionMethod(HomeFeedController::class, 'tab'))->getAttributes(Route::class)[0]->newInstance();
        $interests = (new \ReflectionMethod(ForumController::class, 'myInterests'))->getAttributes(Route::class)[0]->newInstance();
        self::assertSame('/home/stream', $stream->path);
        self::assertSame(['GET'], $stream->methods);
        self::assertSame('/home/tab/{tab}', $tab->path);
        self::assertSame('/my-interests', $interests->path);
    }

    public static function localFollowsAvailability(): array
    {
        return ['empty local list' => [true], 'missing local list' => [false]];
    }

    private function profiles(EventRepository $events): UserProfileService
    {
        $executor = $this->createMock(NostrRequestExecutor::class);
        $executor->expects(self::never())->method('fetch');
        return new UserProfileService(
            $executor, $this->createMock(RelaySetFactory::class), $this->createMock(UserRelayListService::class),
            $events, $this->createMock(EntityManagerInterface::class), $this->createMock(CacheItemPoolInterface::class),
            new NullLogger(),
        );
    }

    private function event(array $tags): Event
    {
        $event = new Event();
        $event->setTags($tags);
        return $event;
    }

    private function user(): User
    {
        $user = new User();
        $user->setNpub('nostr:' . PublicKey::fromHex(self::PUBKEY)->toBech32());
        return $user;
    }

    private function forum(User $user): ForumController
    {
        return new class($user) extends ForumController {
            public array $parameters = [];
            public function __construct(private User $user) {}
            protected function getUser(): ?UserInterface { return $this->user; }
            public function render(string $view, array $parameters = [], ?Response $response = null): Response
            {
                $this->parameters = $parameters;
                return $response ?? new Response();
            }
        };
    }
}
