<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\Media\MediaDiscoveryController;
use App\Entity\Event;
use App\Entity\User;
use App\Repository\EventRepository;
use App\Repository\UserEntityRepository;
use App\Service\Cache\RedisCacheService;
use App\Service\MutedPubkeysService;
use App\Service\Nostr\NostrClient;
use App\Service\Nostr\NostrNip19Service;
use App\Service\ProfileUpdateDispatcher;
use App\Twig\Components\Molecules\UserFromNpub;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Cache\CacheInterface;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class MediaDiscoveryControllerTest extends TestCase
{
    private const OWNER = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const ALICE = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const BOB = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';
    private const KINDS = [20, 21, 22, 34235, 34236];

    /** @dataProvider personalTabs */
    public function testSignedOutDoesNotReadEvents(string $tab): void
    {
        $repository = $this->createMock(EventRepository::class);
        $repository->expects(self::never())->method('findLatestByPubkeyAndKind');
        $muted = $this->createMock(MutedPubkeysService::class);
        $muted->expects(self::never())->method('getMutedPubkeys');
        [$view, $data] = $this->request($tab, null, $repository, $muted);
        self::assertSame("media/tabs/_{$tab}.html.twig", $view);
        self::assertFalse($data['isLoggedIn']);
    }

    public static function personalTabs(): iterable
    {
        yield ['follows'];
        yield ['interests'];
    }

    public function testDiscoveryPageSuppressesNestedMetadataRefreshOnlyDuringRender(): void
    {
        $item = $this->createMock(CacheItemInterface::class);
        $item->method('isHit')->willReturn(false);
        $pool = $this->createMock(CacheItemPoolInterface::class);
        $pool->method('getItem')->willReturn($item);
        $users = $this->createMock(UserEntityRepository::class);
        $users->method('findOneBy')->willReturn(null);
        $dispatcher = $this->createMock(ProfileUpdateDispatcher::class);
        $dispatcher->expects(self::once())->method('dispatch')->with(self::OWNER)->willReturn(true);
        $metadata = new RedisCacheService(
            $this->createMock(NostrClient::class), $pool, $this->createMock(EntityManagerInterface::class),
            new NullLogger(), $dispatcher, $users,
        );
        $controller = $this->getMockBuilder(MediaDiscoveryController::class)->onlyMethods(['getUser', 'render'])->getMock();
        $controller->method('getUser')->willReturn($this->user());
        $controller->expects(self::once())->method('render')->willReturnCallback(
            static function (string $view, array $data) use ($metadata): Response {
                self::assertSame('pages/media-discovery.html.twig', $view);
                self::assertTrue($data['isLoggedIn']);
                (new UserFromNpub($metadata))->mount(self::OWNER);
                return new Response();
            }
        );
        $controller->discover($metadata);
        $metadata->getMetadata(self::OWNER);
    }

    public function testMediaFollowsTakePrecedenceAndKeepOrderDuplicatesAndMutes(): void
    {
        $repository = $this->createMock(EventRepository::class);
        $repository->expects(self::once())->method('findLatestByPubkeyAndKind')
            ->with(self::OWNER, 10020)
            ->willReturn($this->event(10020, [['p', self::BOB], ['p', self::ALICE], ['p', self::BOB], ['x', 'ignored']]));
        $media = [$this->event(20, [], 30), $this->event(21, [], 20)];
        $repository->expects(self::once())->method('findNonNSFWMediaEventsByPubkeys')
            ->with([self::BOB, self::BOB], self::KINDS, 42)->willReturn($media);
        $muted = $this->muted([self::ALICE]);

        [$view, $data] = $this->request('follows', $this->user(), $repository, $muted);
        self::assertSame('media/tabs/_follows.html.twig', $view);
        self::assertTrue($data['isMediaFollows']);
        self::assertSame(3, $data['followCount']);
        self::assertSame([$media[0]->getId(), $media[1]->getId()], array_column($data['mediaEvents'], 'id'));
        self::assertSame((new NostrNip19Service())->encodeNote($media[0]->getId()), $data['mediaEvents'][0]->noteId);
    }

    /** @dataProvider missingOrEmptyMediaFollows */
    public function testFallsBackToPersistedKindThree(?Event $mediaFollows): void
    {
        $repository = $this->createMock(EventRepository::class);
        $repository->expects(self::exactly(2))->method('findLatestByPubkeyAndKind')
            ->willReturnCallback(static function (string $owner, int $kind) use ($mediaFollows): ?Event {
                self::assertSame(self::OWNER, $owner);
                return match ($kind) {
                    10020 => $mediaFollows,
                    3 => self::event(3, [['p', self::ALICE], ['p', self::BOB]]),
                    default => throw new \LogicException('Unexpected event kind'),
                };
            });
        $repository->expects(self::once())->method('findNonNSFWMediaEventsByPubkeys')
            ->with([self::ALICE], self::KINDS, 42)->willReturn([]);
        [, $data] = $this->request('follows', $this->user(), $repository, $this->muted([self::BOB]));
        self::assertFalse($data['isMediaFollows']);
        self::assertSame(2, $data['followCount']);
    }

    public static function missingOrEmptyMediaFollows(): iterable
    {
        yield [null];
        yield [self::event(10020, [])];
        yield [self::event(10020, [['t', 'not a follow']])];
    }

    /** @dataProvider emptyOrMissingList */
    public function testEmptyAndUnavailableFollowsAreDistinct(?Event $follow, bool $unavailable): void
    {
        $repository = $this->createMock(EventRepository::class);
        $repository->method('findLatestByPubkeyAndKind')->willReturnCallback(
            static fn (string $owner, int $kind) => $kind === 10020 ? null : $follow
        );
        $repository->expects(self::never())->method('findNonNSFWMediaEventsByPubkeys');
        [, $data] = $this->request('follows', $this->user(), $repository, $this->muted());
        if ($unavailable) {
            self::assertSame('media.follows.local_unavailable', $data['errorKey']);
            self::assertArrayNotHasKey('followCount', $data);
        } else {
            self::assertSame(0, $data['followCount']);
            self::assertArrayNotHasKey('errorKey', $data);
        }
    }

    public static function emptyOrMissingList(): iterable
    {
        yield [null, true];
        yield [self::event(3, []), false];
    }

    public function testInterestsNormalizeAndFilterWhilePreservingOrdering(): void
    {
        $repository = $this->createMock(EventRepository::class);
        $repository->expects(self::once())->method('findLatestByPubkeyAndKind')
            ->with(self::OWNER, 10015)->willReturn(self::event(10015, [
                ['t', ' #Photo '], ['t', '##Art'], ['t', '#'], ['t', 'PHOTO'], ['x', 'ignored'],
            ]));
        $events = [];
        for ($i = 0; $i < 45; ++$i) {
            $events[] = self::event(20, $i === 0 ? [['content-warning', 'nsfw']] : [], 100 - $i);
        }
        $repository->expects(self::once())->method('findMediaEventsByHashtags')
            ->with(['photo', 'art', 'photo'], self::KINDS, [self::BOB], 500)->willReturn($events);
        [$view, $data] = $this->request('interests', $this->user(), $repository, $this->muted([self::BOB]));
        self::assertSame('media/tabs/_interests.html.twig', $view);
        self::assertSame(['photo', 'art', 'photo'], $data['interestTags']);
        self::assertCount(42, $data['mediaEvents']);
        self::assertSame($events[1]->getId(), $data['mediaEvents'][0]->id);
        self::assertSame($events[42]->getId(), $data['mediaEvents'][41]->id);
    }

    public function testEmptyInterestsAreNotUnavailable(): void
    {
        $repository = $this->createMock(EventRepository::class);
        $repository->method('findLatestByPubkeyAndKind')->willReturn(self::event(10015, [['t', '#']]));
        $repository->expects(self::never())->method('findMediaEventsByHashtags');
        [$view, $data] = $this->request('interests', $this->user(), $repository, $this->muted());
        self::assertSame('media/tabs/_interests.html.twig', $view);
        self::assertSame([], $data['interestTags']);
    }

    public function testMalformedInterestValuesAreIgnoredWithoutDisruptingValidValues(): void
    {
        $repository = $this->createMock(EventRepository::class);
        $repository->method('findLatestByPubkeyAndKind')->willReturn(self::event(10015, [
            ['t', ['wrong']], ['t', null], ['t', 12], ['t', false], ['t'], 'not a tag',
            ['t', ' #Photo '], (object) [0 => 't', 1 => 'Art'],
        ]));
        $repository->expects(self::once())->method('findMediaEventsByHashtags')
            ->with(['photo', 'art'], self::KINDS, [], 500)->willReturn([]);
        [, $data] = $this->request('interests', $this->user(), $repository, $this->muted());
        self::assertSame(['photo', 'art'], $data['interestTags']);
        self::assertArrayNotHasKey('errorKey', $data);
    }

    public function testMalformedMediaFollowsFallBackToValidRegularFollows(): void
    {
        $repository = $this->createMock(EventRepository::class);
        $repository->method('findLatestByPubkeyAndKind')->willReturnCallback(
            static fn (string $owner, int $kind) => $kind === 10020
                ? self::event(10020, [['p', []], ['p', null], ['p', 12], ['p', ''], ['p', 'not-hex']])
                : self::event(3, [['p', self::ALICE], ['p', []], ['p', self::BOB]])
        );
        $repository->expects(self::once())->method('findNonNSFWMediaEventsByPubkeys')
            ->with([self::ALICE, self::BOB], self::KINDS, 42)->willReturn([]);
        [, $data] = $this->request('follows', $this->user(), $repository, $this->muted());
        self::assertFalse($data['isMediaFollows']);
        self::assertSame(2, $data['followCount']);
    }

    public function testMalformedMediaFollowsDoNotDiscardValidValues(): void
    {
        $repository = $this->createMock(EventRepository::class);
        $repository->expects(self::once())->method('findLatestByPubkeyAndKind')
            ->with(self::OWNER, 10020)
            ->willReturn(self::event(10020, [['p', []], ['p', self::ALICE], ['p', false]]));
        $repository->expects(self::once())->method('findNonNSFWMediaEventsByPubkeys')
            ->with([self::ALICE], self::KINDS, 42)->willReturn([]);
        [, $data] = $this->request('follows', $this->user(), $repository, $this->muted());
        self::assertTrue($data['isMediaFollows']);
        self::assertSame(1, $data['followCount']);
    }

    /** @dataProvider personalTabs */
    public function testLocalReadFailuresShowAnErrorNotAnEmptyList(string $tab): void
    {
        $repository = $this->createMock(EventRepository::class);
        $repository->method('findLatestByPubkeyAndKind')->willThrowException(new \RuntimeException('database unavailable'));
        [$view, $data] = $this->request($tab, $this->user(), $repository, $this->muted());
        self::assertSame("media/tabs/_{$tab}.html.twig", $view);
        self::assertSame("media.{$tab}.local_load_failed", $data['errorKey']);
    }

    public function testMissingInterestsShowUnavailable(): void
    {
        $repository = $this->createMock(EventRepository::class);
        $repository->method('findLatestByPubkeyAndKind')->willReturn(null);
        [$view, $data] = $this->request('interests', $this->user(), $repository, $this->muted());
        self::assertSame('media/tabs/_interests.html.twig', $view);
        self::assertSame('media.interests.local_unavailable', $data['errorKey']);
    }

    public function testEmptyMediaFollowsWithNoRegularListAreUnavailable(): void
    {
        $repository = $this->createMock(EventRepository::class);
        $repository->method('findLatestByPubkeyAndKind')->willReturnCallback(
            static fn (string $owner, int $kind) => $kind === 10020 ? self::event(10020, []) : null
        );
        [, $data] = $this->request('follows', $this->user(), $repository, $this->muted());
        self::assertSame('media.follows.local_unavailable', $data['errorKey']);
        self::assertArrayNotHasKey('followCount', $data);
    }

    public function testAllMutedFollowedAuthorsDoNotReturnOtherMedia(): void
    {
        $repository = $this->createMock(EventRepository::class);
        $repository->method('findLatestByPubkeyAndKind')->willReturn(self::event(10020, [['p', self::ALICE]]));
        $repository->expects(self::once())->method('findNonNSFWMediaEventsByPubkeys')
            ->with([], self::KINDS, 42)->willReturn([]);
        [, $data] = $this->request('follows', $this->user(), $repository, $this->muted([self::ALICE]));
        self::assertSame(1, $data['followCount']);
        self::assertSame([], $data['mediaEvents']);
    }

    /** @dataProvider personalTabs */
    public function testInvalidIdentityDoesNotReadEvents(string $tab): void
    {
        $user = new User();
        $user->setNpub('invalid');
        $repository = $this->createMock(EventRepository::class);
        $repository->expects(self::never())->method('findLatestByPubkeyAndKind');
        [, $data] = $this->request($tab, $user, $repository, $this->muted());
        self::assertSame($tab === 'follows' ? 'media.local.credentials_unavailable' : 'media.interests.local_load_failed', $data['errorKey']);
    }

    /** @dataProvider personalTabs */
    public function testMediaQueryFailureDoesNotMasqueradeAsEmpty(string $tab): void
    {
        $repository = $this->createMock(EventRepository::class);
        $repository->method('findLatestByPubkeyAndKind')->willReturn(
            $tab === 'follows' ? self::event(10020, [['p', self::ALICE]]) : self::event(10015, [['t', 'photo']])
        );
        $repository->method($tab === 'follows' ? 'findNonNSFWMediaEventsByPubkeys' : 'findMediaEventsByHashtags')
            ->willThrowException(new \RuntimeException('media query failed'));
        [, $data] = $this->request($tab, $this->user(), $repository, $this->muted());
        self::assertSame("media.{$tab}.local_load_failed", $data['errorKey']);
    }

    /** @dataProvider personalTabs */
    public function testUnavailableStateRendersInTurboFrame(string $tab): void
    {
        $repository = $this->createMock(EventRepository::class);
        $repository->method('findLatestByPubkeyAndKind')->willReturn(null);
        [$view, $data] = $this->request($tab, $this->user(), $repository, $this->muted());
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 3) . '/templates'));
        $twig->addFilter(new \Twig\TwigFilter('trans', static fn (string $message) => 'TRANSLATED:' . $message));
        $twig->addFunction(new \Twig\TwigFunction('path', static fn (string $route) => '/' . $route));
        $html = $twig->render($view, $data);
        self::assertStringContainsString('<turbo-frame id="media-tab-content">', $html);
        self::assertStringContainsString("TRANSLATED:media.{$tab}.local_unavailable", $html);
    }

    /** @dataProvider personalTabs */
    public function testSignedOutAndKnownEmptyListsRenderTheirOwnStates(string $tab): void
    {
        $repository = $this->createMock(EventRepository::class);
        $repository->method('findLatestByPubkeyAndKind')->willReturnCallback(
            static fn (string $owner, int $kind) => $kind === 10020 ? null : self::event($kind, [])
        );
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 3) . '/templates'));
        $twig->addFilter(new \Twig\TwigFilter('trans', static fn (string $message) => 'TRANSLATED:' . $message));
        $twig->addFunction(new \Twig\TwigFunction('path', static fn (string $route) => '/' . $route));
        [$view, $anonymous] = $this->request($tab, null, $repository, $this->muted());
        self::assertStringContainsString("TRANSLATED:media.{$tab}.signInRequired", $twig->render($view, $anonymous));
        [$view, $empty] = $this->request($tab, $this->user(), $repository, $this->muted());
        $emptyKey = $tab === 'follows' ? 'noFollows' : 'noInterests';
        self::assertStringContainsString("TRANSLATED:media.{$tab}.{$emptyKey}", $twig->render($view, $empty));
    }

    public function testRepositorySelectsNewestWithNostrIdTieBreak(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('SQLite is required.');
        }
        $config = ORMSetup::createAttributeMetadataConfig([dirname(__DIR__, 3) . '/src/Entity'], true);
        if (PHP_VERSION_ID >= 80400) {
            $config->enableNativeLazyObjects(true);
        } else {
            $config->setProxyDir(dirname(__DIR__, 3) . '/var/cache/test/doctrine');
            $config->setProxyNamespace('Tests\DoctrineProxies');
        }
        $em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), $config);
        $em->getClassMetadata(Event::class)->setCustomRepositoryClass(\Doctrine\ORM\EntityRepository::class);
        (new SchemaTool($em))->createSchema([$em->getClassMetadata(Event::class)]);
        $old = self::event(10020, [['p', 'old']], 1);
        $new = self::event(10020, [['p', 'new']], 2);
        $tied = self::event(10020, [['p', 'tie']], 2);
        $new->setId(str_repeat('1', 64));
        $tied->setId(str_repeat('2', 64));
        foreach ([$old, $new, $tied] as $event) {
            $em->persist($event);
        }
        $em->flush();
        $repository = $this->getMockBuilder(EventRepository::class)->disableOriginalConstructor()
            ->onlyMethods(['createQueryBuilder'])->getMock();
        $repository->method('createQueryBuilder')->willReturnCallback(
            static fn () => $em->createQueryBuilder()->select('e')->from(Event::class, 'e')
        );
        self::assertSame($new, $repository->findLatestByPubkeyAndKind(self::OWNER, 10020));
        self::assertNull($repository->findLatestByPubkeyAndKind(self::OWNER, 10015));
        $em->close();
    }

    private function request(string $tab, ?User $user, EventRepository $repository, MutedPubkeysService $muted): array
    {
        $controller = $this->getMockBuilder(MediaDiscoveryController::class)->onlyMethods(['getUser', 'render'])->getMock();
        $controller->method('getUser')->willReturn($user);
        $result = [];
        $controller->expects(self::once())->method('render')->willReturnCallback(
            static function (string $view, array $data) use (&$result): Response {
                $result = [$view, $data];
                return new Response();
            }
        );
        $controller->tab($tab, $this->createMock(CacheInterface::class), $this->createMock(ParameterBagInterface::class), $repository, $muted, new NullLogger());
        return $result;
    }

    private function user(): User
    {
        $user = new User();
        $user->setNpub((new NostrNip19Service())->encodeNpub(self::OWNER));
        return $user;
    }

    private function muted(array $pubkeys = []): MutedPubkeysService
    {
        $muted = $this->createMock(MutedPubkeysService::class);
        $muted->method('getMutedPubkeys')->willReturn($pubkeys);
        return $muted;
    }

    private static function event(int $kind, array $tags, int $createdAt = 1): Event
    {
        $event = new Event();
        $event->setId(hash('sha256', $kind . ':' . $createdAt . ':' . json_encode($tags)));
        $event->setPubkey(self::OWNER);
        $event->setKind($kind);
        $event->setCreatedAt($createdAt);
        $event->setTags($tags);
        $event->setContent('');
        $event->setSig(str_repeat('f', 128));
        return $event;
    }
}
