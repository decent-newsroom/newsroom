<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\AuthorController;
use App\Dto\UserMetadata;
use App\Entity\Article;
use App\Entity\Event;
use App\Entity\User;
use App\Enum\KindsEnum;
use App\ReadModel\RedisView\RedisViewFactory;
use App\Repository\ArticleRepository;
use App\Repository\EventRepository;
use App\Repository\UserEntityRepository;
use App\Service\Cache\RedisCacheService;
use App\Service\Cache\RedisViewStore;
use App\Service\Nostr\NostrClient;
use App\Service\Nostr\NostrKeyService;
use App\Service\Nostr\NostrLinkParser;
use App\Service\Nostr\NostrNip19Service;
use App\Service\ProfileUpdateDispatcher;
use App\Service\Reader\ContentAuthorAccessPolicy;
use App\Service\Reader\ProfileFeaturedContent;
use App\Service\Reader\PublicationIndexStream;
use App\Service\VanityNameService;
use App\Tests\Unit\Support\HighlightSourceVisibilityFactory;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Profile page and Turbo Frame GETs read local rows and existing profile-tab
 * views only: no relay/profile refresh is queued and no shared view is written.
 */
final class ProfileTabPassiveReadTest extends TestCase
{
    use HighlightSourceVisibilityFactory;

    private const AUTHOR = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const CACHED_MEMBER = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const DB_MEMBER = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';
    private const MISSING_MEMBER = 'dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd';

    private ArrayAdapter $pool;

    /** @dataProvider cachedTabs */
    public function testCachedTabsServeExistingViewsOrLocalRowsWithoutRefreshingOrWriting(
        string $tab,
        string $state,
        string $viewer,
        string $expected,
    ): void {
        $views = $this->views($tab, $state);
        $controller = $this->controller($viewer);

        $response = $this->profileTab($controller, $tab, $views, turbo: true);

        self::assertSame("profile/tabs/_{$tab}.html.twig", $controller->view);
        $key = match ($tab) {
            'media' => 'mediaEvents',
            'highlights' => 'highlights',
            default => 'authorMagazines',
        };
        $ids = array_map(
            static fn (mixed $item): string => is_object($item) ? (string) ($item->id ?? $item->title) : (string) ($item['title'] ?? ''),
            $controller->parameters[$key] ?? [],
        );
        self::assertSame($expected === 'none' ? [] : [$expected], $ids);
        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($this->pool->hasItem('media_all_' . self::AUTHOR), 'Page reads must not memoize media rows.');
    }

    public static function cachedTabs(): iterable
    {
        foreach (['anonymous', 'member', 'owner'] as $viewer) {
            yield "overview warm {$viewer}" => ['overview', 'warm', $viewer, 'cached-overview'];
            yield "overview stale {$viewer}" => ['overview', 'stale', $viewer, 'cached-overview'];
            yield "overview cold {$viewer}" => ['overview', 'cold', $viewer, 'none'];
            yield "overview empty {$viewer}" => ['overview', 'empty', $viewer, 'none'];
            $owner = $viewer === 'owner';
            yield "media warm {$viewer}" => ['media', 'warm', $viewer, $owner ? self::id(1) : 'cached-media'];
            yield "media stale {$viewer}" => ['media', 'stale', $viewer, $owner ? self::id(1) : 'cached-media'];
            yield "media cold {$viewer}" => ['media', 'cold', $viewer, self::id(1)];
            yield "media empty {$viewer}" => ['media', 'empty', $viewer, self::id(1)];
        }
        foreach (['member', 'owner'] as $viewer) {
            $owner = $viewer === 'owner';
            yield "highlights warm {$viewer}" => ['highlights', 'warm', $viewer, $owner ? self::id(2) : 'cached-highlight'];
            yield "highlights stale {$viewer}" => ['highlights', 'stale', $viewer, $owner ? self::id(2) : 'cached-highlight'];
            yield "highlights cold {$viewer}" => ['highlights', 'cold', $viewer, self::id(2)];
        }
    }

    public function testOwnerKeepsCachedViewWhenLocalRowsAreEmpty(): void
    {
        $controller = $this->controller('owner', mediaRows: false);

        $this->profileTab($controller, 'media', $this->views('media', 'stale'), turbo: true);

        self::assertSame(['cached-media'], array_map(static fn (object $item): string => $item->id, $controller->parameters['mediaEvents']));
    }

    /** @dataProvider draftStates */
    public function testDraftsStayOwnerOnlyAndAreReadWithoutRefreshingOrWriting(string $viewer, string $state, array $expected): void
    {
        $views = $viewer === 'owner' ? $this->views('drafts', $state) : $this->untouchedViews();
        $controller = $this->controller($viewer, draftRows: $state !== 'local-empty');

        $this->profileTab($controller, 'drafts', $views, turbo: true);

        self::assertSame('profile/tabs/_drafts.html.twig', $controller->view);
        self::assertSame($viewer === 'owner', $controller->parameters['isOwner']);
        self::assertSame($expected, array_map(static fn (object $draft): string => $draft->slug, $controller->parameters['drafts'] ?? []));
    }

    public static function draftStates(): iterable
    {
        foreach (['anonymous', 'member'] as $viewer) {
            yield "{$viewer} cannot read drafts" => [$viewer, 'warm', []];
        }
        yield 'owner warm prefers local drafts' => ['owner', 'warm', ['secret-draft', 'local-draft']];
        yield 'owner stale prefers local drafts' => ['owner', 'stale', ['secret-draft', 'local-draft']];
        yield 'owner cold reads local drafts' => ['owner', 'cold', ['secret-draft', 'local-draft']];
        yield 'owner keeps cached drafts when local rows are empty' => ['owner', 'local-empty', ['cached-draft']];
    }

    /** @dataProvider viewers */
    public function testArticlesReadPostgresWithoutTouchingTheSharedViewAndKeepPagination(string $viewer): void
    {
        $controller = $this->controller($viewer, articleCount: 25);

        $this->profileTab($controller, 'articles', $this->untouchedViews(), turbo: true, query: ['page' => 2]);

        self::assertCount(5, $controller->parameters['articles']);
        self::assertSame(2, $controller->parameters['pager']->getCurrentPage());
        self::assertSame(25, $controller->parameters['pager']->getNbResults());
        self::assertStringNotContainsString('secret-draft', serialize($controller->parameters['articles']));
    }

    /** @dataProvider streamStates */
    public function testStreamAndFollowPackSidebarReadLocalDataWithoutRefreshingOrWriting(string $viewer, string $state): void
    {
        $views = $this->createMock(RedisViewStore::class);
        $views->expects(self::once())->method('fetchProfileTabData')->with(self::AUTHOR, 'overview')
            ->willReturn($this->state($state, ['authorMagazines' => []]));
        $views->expects(self::never())->method(self::logicalNot(self::equalTo('fetchProfileTabData')));
        $controller = $this->controller($viewer, followPack: true);

        $response = $this->profileTab($controller, 'stream', $views, turbo: false);

        $parameters = $controller->parameters;
        self::assertSame('profile/author-tabs.html.twig', $controller->view);
        self::assertSame(in_array($state, ['cold', 'stale'], true), $parameters['editorialPending']);
        self::assertCount(3, $parameters['followPackMembers']);
        self::assertSame(['Cached member', 'Database member'], array_values(array_intersect(
            $this->sortedNames($parameters['followPackMembers']), ['Cached member', 'Database member'],
        )));
        self::assertSame($viewer === 'owner', in_array('draft', array_column($parameters['rows'], 'type'), true));
        if ($viewer === 'owner') {
            // Members without local metadata keep the existing short-npub fallback.
            self::assertCount(3, $parameters['followsProfiles']);
            self::assertSame(['Cached member', 'Database member'], array_values(array_intersect(
                $this->sortedNames($parameters['followsProfiles']), ['Cached member', 'Database member'],
            )));
            self::assertSame('people', $parameters['existingPackDtag']);
            self::assertCount(3, $parameters['existingPackMembers']);
        } else {
            self::assertSame([], $parameters['followsProfiles']);
            self::assertSame([], $parameters['existingPackMembers']);
        }
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public static function streamStates(): iterable
    {
        foreach (['anonymous', 'member', 'owner'] as $viewer) {
            foreach (['warm', 'stale', 'cold'] as $state) {
                yield "{$viewer} {$state}" => [$viewer, $state];
            }
        }
    }

    public static function viewers(): iterable
    {
        yield 'anonymous' => ['anonymous'];
        yield 'member' => ['member'];
        yield 'owner' => ['owner'];
    }

    public function testMediaLoadMoreReadsWithoutMemoizing(): void
    {
        $controller = $this->controller('anonymous');
        $controller->setContainer(new Container());

        $response = $controller->mediaLoadMore(
            Request::create('/load-more', 'GET', ['page' => 1]), $controller->metadataCache,
            (new NostrNip19Service())->encodeNpub(self::AUTHOR),
        );

        self::assertSame([self::id(1)], array_column(json_decode((string) $response->getContent(), true)['events'], 'id'));
        self::assertFalse($this->pool->hasItem('media_all_' . self::AUTHOR));
    }

    private function profileTab(AuthorController $controller, string $tab, RedisViewStore $views, bool $turbo, array $query = []): Response
    {
        $request = Request::create('/profile/' . $tab, 'GET', $query);
        if ($turbo) {
            $request->headers->set('Turbo-Frame', 'profile-tab-content');
        }
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($controller->viewer);
        $access = $this->makeHighlightPreviewAccess($security);
        $emptyEvents = $this->createMock(EventRepository::class);

        return $controller->profileTab(
            $tab, $request, $controller->metadataCache, $views, new RedisViewFactory($controller->metadataCache, new NullLogger()),
            $controller->entityManager,
            new PublicationIndexStream($emptyEvents, $access, $security, new NostrKeyService(), new ArrayAdapter()),
            new ProfileFeaturedContent($emptyEvents, $access, $security, new NostrKeyService()),
            $this->makeHighlightVisibility($emptyEvents, security: $security),
            (new NostrNip19Service())->encodeNpub(self::AUTHOR),
        );
    }

    private function views(string $tab, string $state): RedisViewStore
    {
        $payload = match ($tab) {
            'media' => ['mediaEvents' => [['id' => 'cached-media', 'tags' => []]], 'hasMore' => false, 'total' => 1],
            'highlights' => ['highlights' => [['id' => 'cached-highlight', 'content' => 'cached']]],
            'drafts' => ['drafts' => [['slug' => 'cached-draft', 'title' => 'Cached draft']]],
            default => ['authorMagazines' => [['title' => 'cached-overview', 'pubkey' => self::AUTHOR]]],
        };
        $empty = array_map(static fn (mixed $value): mixed => is_array($value) ? [] : $value, $payload);
        $views = $this->createMock(RedisViewStore::class);
        $views->expects(self::once())->method('fetchProfileTabData')->with(self::AUTHOR, $tab)
            ->willReturn($this->state($state === 'local-empty' ? 'warm' : $state, $state === 'empty' ? $empty : $payload));
        $views->expects(self::never())->method(self::logicalNot(self::equalTo('fetchProfileTabData')));

        return $views;
    }

    private function untouchedViews(): RedisViewStore
    {
        $views = $this->createMock(RedisViewStore::class);
        $views->expects(self::never())->method(self::anything());

        return $views;
    }

    private function state(string $state, array $payload): array
    {
        return match ($state) {
            'cold' => ['data' => null, 'isStale' => true, 'isCached' => false],
            'stale' => ['data' => $payload, 'isStale' => true, 'isCached' => true],
            default => ['data' => $payload, 'isStale' => false, 'isCached' => true],
        };
    }

    private function controller(
        string $viewer,
        bool $mediaRows = true,
        bool $draftRows = true,
        int $articleCount = 1,
        bool $followPack = false,
    ): ProfileTabPassiveReadController {
        $this->pool = new ArrayAdapter();
        $cachedMember = new UserMetadata(name: 'Cached member', displayName: 'Cached member');
        $this->pool->save($this->pool->getItem('0_' . self::CACHED_MEMBER)->set($cachedMember));

        $dbMember = new User();
        $dbMember->setNpub((new NostrNip19Service())->encodeNpub(self::DB_MEMBER));
        $dbMember->setName('Database member');
        $dbMember->setDisplayName('Database member');
        $users = $this->createMock(UserEntityRepository::class);
        $users->method('findOneBy')->willReturnCallback(static function (array $criteria) use ($dbMember, $followPack): ?User {
            if (($criteria['npub'] ?? null) === $dbMember->getNpub()) {
                return $dbMember;
            }
            if ($followPack && ($criteria['npub'] ?? null) === (new NostrNip19Service())->encodeNpub(self::AUTHOR)) {
                $author = new User();
                $author->setNpub($criteria['npub']);
                $author->setFollowPackCoordinate('39089:' . self::AUTHOR . ':people');
                return $author;
            }
            return null;
        });
        $users->method('findByNpubs')->willReturnCallback(static fn (array $npubs): array =>
            in_array($dbMember->getNpub(), $npubs, true) ? [$dbMember] : []);

        $members = [self::CACHED_MEMBER, self::DB_MEMBER, self::MISSING_MEMBER];
        $pack = $this->event(self::id(9), KindsEnum::FOLLOW_PACK->value, [
            ['d', 'people'], ['title', 'People'], ...array_map(static fn (string $member): array => ['p', $member], $members),
        ]);
        $follows = $this->event(self::id(8), KindsEnum::FOLLOWS->value, array_map(static fn (string $member): array => ['p', $member], $members));
        $media = $this->event(self::id(1), 20, [['imeta', 'url https://example.com/a.jpg']]);
        $highlight = $this->event(self::id(2), KindsEnum::HIGHLIGHTS->value, [['context', 'local']]);

        $query = $this->createMock(Query::class);
        $query->method('getResult')->willReturn([$pack]);
        $builder = $this->createMock(QueryBuilder::class);
        foreach (['where', 'andWhere', 'setParameter', 'orderBy', 'setMaxResults'] as $method) {
            $builder->method($method)->willReturnSelf();
        }
        $builder->method('getQuery')->willReturn($query);

        $events = $this->createMock(EventRepository::class);
        $events->method('findMediaEventsByPubkey')->willReturn($mediaRows ? [$media] : []);
        $events->method('findBy')->willReturnCallback(static fn (array $criteria): array =>
            ($criteria['kind'] ?? null) === KindsEnum::HIGHLIGHTS->value ? [$highlight] : []);
        $events->method('findByNaddr')->willReturn($followPack ? $pack : null);
        $events->method('findLatestByPubkeyAndKind')->willReturn($follows);
        $events->method('createQueryBuilder')->willReturn($builder);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(static fn (string $class): object =>
            $class === User::class ? $users : $events);

        $dispatcher = $this->createMock(ProfileUpdateDispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $dispatcher->expects(self::never())->method('dispatchBatch');
        $cache = new RedisCacheService($this->createMock(NostrClient::class), $this->pool, $em, new NullLogger(), $dispatcher, $users);

        $articles = $this->createMock(ArticleRepository::class);
        $rows = [];
        for ($number = 1; $number <= $articleCount; ++$number) {
            $rows[] = (new Article())->setPubkey(self::AUTHOR)->setSlug('essay-' . $number)->setTitle('Essay ' . $number)
                ->setKind(KindsEnum::LONGFORM)->setCreatedAt(new \DateTimeImmutable('@' . (1000 + $number)));
        }
        $rows[] = (new Article())->setPubkey(self::AUTHOR)->setSlug('secret-draft')->setTitle('Secret draft')
            ->setKind(KindsEnum::LONGFORM_DRAFT)->setCreatedAt(new \DateTimeImmutable('@5000'));
        if ($draftRows) {
            $rows[] = (new Article())->setPubkey(self::AUTHOR)->setSlug('local-draft')->setTitle('Local draft')
                ->setKind(KindsEnum::LONGFORM_DRAFT)->setCreatedAt(new \DateTimeImmutable('@6000'));
        }
        if (!$draftRows) {
            $rows = array_values(array_filter($rows, static fn (Article $article): bool => $article->getKind() !== KindsEnum::LONGFORM_DRAFT));
        }
        $articles->method('findByPubkey')->willReturn($rows);

        $logger = new NullLogger();
        $controller = new ProfileTabPassiveReadController(
            $logger, new NostrLinkParser($logger), $this->createMock(VanityNameService::class),
            $this->createMock(CacheItemPoolInterface::class), $articles, $this->createMock(ContentAuthorAccessPolicy::class),
        );
        $controller->metadataCache = $cache;
        $controller->entityManager = $em;
        if ($viewer !== 'anonymous') {
            $user = $this->createMock(UserInterface::class);
            $user->method('getUserIdentifier')->willReturn($viewer === 'owner'
                ? (new NostrNip19Service())->encodeNpub(self::AUTHOR) : (new NostrNip19Service())->encodeNpub(str_repeat('f', 64)));
            $controller->viewer = $user;
        }

        return $controller;
    }

    private function sortedNames(array $profiles): array
    {
        $names = array_values(array_filter(array_column($profiles, 'displayName')));
        sort($names);

        return $names;
    }

    private function event(string $id, int $kind, array $tags): Event
    {
        $event = new Event();
        $event->setId($id);
        $event->setPubkey(self::AUTHOR);
        $event->setKind($kind);
        $event->setTags($tags);
        $event->setContent('');
        $event->setCreatedAt(100);
        $event->setSig(str_repeat('0', 128));

        return $event;
    }

    private static function id(int $number): string
    {
        return str_pad(dechex($number), 64, '0', STR_PAD_LEFT);
    }
}

class ProfileTabPassiveReadController extends AuthorController
{
    public RedisCacheService $metadataCache;
    public EntityManagerInterface $entityManager;
    public ?UserInterface $viewer = null;
    public string $view = '';
    public array $parameters = [];

    public function render(string $view, array $parameters = [], ?Response $response = null): Response
    {
        // Nested components read metadata while the page renders; that must stay local.
        $this->metadataCache->getMetadata('eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee');
        $this->metadataCache->getMultipleMetadata(['eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee']);
        $this->view = $view;
        $this->parameters = $parameters;

        return $response ?? new Response();
    }

    protected function getUser(): ?UserInterface
    {
        return $this->viewer;
    }

    protected function getParameter(string $name): array|bool|string|int|float|\UnitEnum|null
    {
        return '';
    }
}
