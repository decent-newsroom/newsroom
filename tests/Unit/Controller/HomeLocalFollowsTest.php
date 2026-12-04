<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\Reader\HomeFeedController;
use App\Dto\UserMetadata;
use App\Entity\Article;
use App\Entity\Event;
use App\Entity\User;
use App\Enum\KindsEnum;
use App\Repository\ArticleRepository;
use App\Repository\EventRepository;
use App\Service\Cache\RedisCacheService;
use App\Service\MutedPubkeysService;
use App\Service\LatestArticles\LatestArticlesExclusionPolicy;
use App\Service\Nostr\UserProfileService;
use App\Service\Reader\ContentStreamBuilder;
use App\Service\Search\ArticleSearchFactory;
use App\Service\UserMuteListService;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\User\UserInterface;

final class HomeLocalFollowsTest extends TestCase
{
    private const READER = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const AUTHOR = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const MUTED = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

    /** @dataProvider unavailableLists */
    public function testUnavailableListStaysEmptyWithoutFallback(?Event $event, bool $fails): void
    {
        $events = $this->createMock(EventRepository::class);
        $lookup = $events->expects(self::once())->method('findLatestByPubkeyAndKind')
            ->with(self::READER, KindsEnum::FOLLOWS->value);
        if ($fails) {
            $lookup->willThrowException(new \RuntimeException('Local store unavailable'));
        } else {
            $lookup->willReturn($event);
        }
        $events->expects(self::never())->method('findMediaEventsByPubkeys');
        $articles = $this->createMock(ArticleRepository::class);
        $articles->expects(self::never())->method('findLatestByPubkeys');
        $controller = $this->controller();

        $this->call($controller, 'followsTab', $articles, $events, $this->createMock(RedisCacheService::class), new NullLogger());
        self::assertSame([], $controller->parameters['articles']);
        self::assertSame(0, $controller->parameters['followCount']);
        self::assertSame([], $this->call($controller, 'followedActivityData', $events, new NullLogger(), []));
    }

    public static function unavailableLists(): array
    {
        return [
            'absent' => [null, false],
            'empty replacement' => [self::event([]), false],
            'local failure' => [null, true],
        ];
    }

    public function testLocalFollowTagsKeepOrderDuplicatesAndExistingFiltering(): void
    {
        $list = self::event([
            ['p', self::AUTHOR, 'wss://hint'], ['t', 'ignore'], ['p'], ['p', null],
            ['p', self::MUTED], ['p', self::AUTHOR], 'malformed',
        ]);
        $pubkeys = [self::AUTHOR, self::MUTED, self::AUTHOR];
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::once())->method('findLatestByPubkeyAndKind')
            ->with(self::READER, KindsEnum::FOLLOWS->value)->willReturn($list);
        $articles = $this->createMock(ArticleRepository::class);
        $articles->expects(self::once())->method('findLatestByPubkeys')->with($pubkeys, 50)->willReturn([]);
        $controller = $this->controller();

        $this->call($controller, 'followsTab', $articles, $events, $this->createMock(RedisCacheService::class), new NullLogger());

        self::assertSame(3, $controller->parameters['followCount']);
        self::assertSame([], $controller->parameters['articles']);
    }

    public function testArticleTabsReadAuthorMetadataLocally(): void
    {
        $article = new Article();
        $article->setPubkey(self::AUTHOR);
        $article->setSlug('local');
        $events = $this->createMock(EventRepository::class);
        $events->method('findLatestByPubkeyAndKind')->willReturn(self::event([['p', self::AUTHOR]]));
        $articles = $this->createMock(ArticleRepository::class);
        $articles->method('findLatestByPubkeys')->willReturn([$article]);
        $articles->method('findArticlesWithComments')->willReturn(['articles' => [$article], 'commentCounts' => []]);
        $cache = $this->createMock(RedisCacheService::class);
        $cache->expects(self::exactly(3))->method('getMultipleMetadata')
            ->with([self::AUTHOR], false)
            ->willReturn([self::AUTHOR => UserMetadata::createDefault(self::AUTHOR)]);
        $mutes = $this->createMock(UserMuteListService::class);
        $mutes->method('getMutedPubkeys')->willReturn([]);
        $excluded = $this->createMock(LatestArticlesExclusionPolicy::class);
        $excluded->method('getAllExcludedPubkeys')->willReturn([]);
        $profiles = $this->createMock(UserProfileService::class);
        $profiles->method('getInterests')->willReturn([]);
        $controller = $this->controller();

        $this->call($controller, 'followsTab', $articles, $events, $cache, new NullLogger());
        self::assertArrayHasKey(self::AUTHOR, $controller->parameters['authorsMetadata']);
        $this->call($controller, 'discussedTab', $articles, $cache, $excluded, $mutes);
        self::assertArrayHasKey(self::AUTHOR, $controller->parameters['authorsMetadata']);
        $personal = $this->call(
            $controller, 'personalArticlesData', $articles, $profiles, $cache,
            $this->createMock(ArticleSearchFactory::class), new NullLogger(), self::READER, [self::AUTHOR], [],
        );
        self::assertArrayHasKey(self::AUTHOR, $personal['authorsMetadata']);
    }

    public function testLocalActivityRemainsNewestFirst(): void
    {
        $events = $this->createMock(EventRepository::class);
        $old = self::event([]);
        $old->setId('old');
        $old->setPubkey(self::AUTHOR);
        $old->setCreatedAt(10);
        $new = self::event([]);
        $new->setId('new');
        $new->setPubkey(self::AUTHOR);
        $new->setCreatedAt(20);
        $events->expects(self::exactly(2))->method('findMediaEventsByPubkeys')
            ->willReturnCallback(static function (array $pubkeys, array $kinds, int $limit) use ($old, $new): array {
                self::assertSame([self::AUTHOR], $pubkeys);
                self::assertSame(100, $limit);
                return $kinds === [KindsEnum::HIGHLIGHTS->value] ? [$old, $new] : [];
            });

        $data = $this->call($this->controller(), 'followedActivityData', $events, new NullLogger(), [self::AUTHOR]);

        self::assertSame(['new', 'old'], array_column($data, 'id'));
    }

    public function testMediaKeepsMuteExclusionsAndNeverCallsFollowService(): void
    {
        $events = $this->createMock(EventRepository::class);
        $events->method('findLatestByPubkeyAndKind')->with(self::READER, KindsEnum::FOLLOWS->value)
            ->willReturn(self::event([['p', self::AUTHOR], ['p', self::MUTED]]));
        $events->expects(self::once())->method('findNonNSFWMediaEventsByPubkeys')
            ->with([self::AUTHOR], [20, 21, 22, 34235, 34236], 42)->willReturn([]);
        $profiles = $this->createMock(UserProfileService::class);
        $profiles->expects(self::never())->method('getFollows');
        $profiles->expects(self::never())->method('fetchUserContext');
        $profiles->method('getInterests')->with(self::READER)->willReturn([]);
        $adminMutes = $this->createMock(MutedPubkeysService::class);
        $adminMutes->method('getMutedPubkeys')->willReturn([]);
        $userMutes = $this->createMock(UserMuteListService::class);
        $userMutes->method('getMutedPubkeys')->with(self::READER)->willReturn([self::MUTED]);
        $controller = $this->controller();

        $this->call($controller, 'mediaTab', $events, $profiles, $adminMutes, $userMutes, new NullLogger());

        self::assertSame([], $controller->parameters['mediaEvents']);
    }

    public function testFollowedHighlightKeepsItsReferenceTitleAfterMerging(): void
    {
        $reference = '30023:' . self::AUTHOR . ':article';
        $event = self::event([['title', 'Followed article']]);
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::once())->method('findByCoordinates')->with([$reference])->willReturn([$reference => $event]);
        $rows = (new ContentStreamBuilder())->build([
            ['type' => 'activity', 'items' => [['type' => 'highlight', 'id' => 'followed', 'article_ref' => $reference]]],
            ['type' => 'highlight', 'items' => [['id' => 'public', 'article_ref' => $reference, 'article_title' => 'Cached title']]],
        ]);

        $rows = $this->call($this->controller(), 'preparePageRows', $rows, $events, new NullLogger());

        self::assertSame(['Followed article', 'Cached title'], array_column(array_column($rows, 'item'), 'article_title'));
    }

    private function controller(): HomeFeedController
    {
        $user = new User();
        $user->setNpub(PublicKey::fromHex(self::READER)->toBech32());
        return new class($user) extends HomeFeedController {
            public array $parameters = [];
            public function __construct(private User $reader) {}
            protected function getUser(): ?UserInterface { return $this->reader; }
            public function render(string $view, array $parameters = [], ?Response $response = null): Response
            {
                $this->parameters = $parameters;
                return $response ?? new Response();
            }
        };
    }

    private function call(HomeFeedController $controller, string $method, mixed ...$arguments): mixed
    {
        return (new \ReflectionMethod(HomeFeedController::class, $method))->invoke($controller, ...$arguments);
    }

    private static function event(array $tags): Event
    {
        $event = new Event();
        $event->setTags($tags);
        return $event;
    }
}
