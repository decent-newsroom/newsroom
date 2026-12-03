<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\User\SettingsController;
use App\Dto\UserMetadata;
use App\Entity\Event;
use App\Entity\User;
use App\Enum\KindBundles;
use App\Message\UpdateRelayListMessage;
use App\Repository\EventRepository;
use App\Repository\UserEntityRepository;
use App\Service\Cache\RedisCacheService;
use App\Service\Nostr\NostrClient;
use App\Service\Nostr\PaymentTargetService;
use App\Service\Nostr\RelayRegistry;
use App\Service\Nostr\RelayUserActivityStore;
use App\Service\PublicationSubdomainService;
use App\Service\ProfileUpdateDispatcher;
use App\Service\VanityNameService;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class SettingsFollowPackControllerTest extends TestCase
{
    /** @dataProvider localStates */
    public function testSettingsAndFollowPackReadsStayLocal(bool $warm): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('The isolated follow-pack query requires pdo_sqlite.');
        }
        $config = ORMSetup::createAttributeMetadataConfig([dirname(__DIR__, 3) . '/src/Entity'], true);
        if (PHP_VERSION_ID >= 80400) {
            $config->enableNativeLazyObjects(true);
        } else {
            $config->setProxyDir(dirname(__DIR__, 3) . '/var/cache/test/proxies');
            $config->setProxyNamespace('Tests\DoctrineProxies');
        }
        $database = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), $config);
        $database->getClassMetadata(Event::class)->setCustomRepositoryClass(\Doctrine\ORM\EntityRepository::class);
        (new SchemaTool($database))->createSchema([$database->getClassMetadata(Event::class)]);
        $owner = str_repeat('a', 64);
        $other = str_repeat('b', 64);
        foreach ([
            [$owner, 'writers', 20, 'Latest'], [$owner, 'writers', 10, 'Old'],
            [$owner, 'another', 15, 'Another'], [$other, 'foreign', 30, 'Foreign'],
        ] as $i => [$author, $slug, $created, $title]) {
            if (!$warm && $author === $owner) {
                continue;
            }
            $pack = new Event();
            $pack->setId(str_pad(dechex($i + 1), 64, '0', STR_PAD_LEFT));
            $pack->setPubkey($author);
            $pack->setKind(39089);
            $pack->setCreatedAt($created);
            $pack->setDTag($slug);
            $pack->setTags([['d', $slug], ['title', $title]]);
            $database->persist($pack);
        }
        $database->flush();
        $follows = new Event();
        $follows->setTags([['p', $other]]);
        $repository = $this->createMock(EventRepository::class);
        $repository->expects(self::exactly(count(KindBundles::USER_CONTEXT) + 1))
            ->method('findLatestByPubkeyAndKind')->willReturnCallback(
                static function (string $pubkey, int $kind) use ($owner, $warm, $follows): ?Event {
                    self::assertSame($owner, $pubkey);
                    return $warm && $kind === 3 ? $follows : null;
                },
            );
        $repository->expects(self::exactly(3))->method('createQueryBuilder')->with('e')
            ->willReturnCallback(fn() => $database->createQueryBuilder()->select('e')->from(Event::class, 'e'));
        $user = new User();
        $user->setNpub(PublicKey::fromHex($owner)->toBech32());
        $user->setFollowPackCoordinate('39089:' . $owner . ':writers');
        $pool = new ArrayAdapter();
        $pool->save($pool->getItem('pubkey_meta_' . $owner)->set((object) [
            'id' => 'cached', 'kind' => 0, 'pubkey' => $owner, 'content' => '{"name":"Cached"}',
        ]));
        $relay = $this->createMock(NostrClient::class);
        $relay->expects(self::never())->method('fetchUserContext');
        $relay->expects(self::never())->method('getPubkeyMetadata');
        $relay->expects(self::never())->method('getMetadataForPubkeys');
        $dispatcher = $this->createMock(ProfileUpdateDispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $dispatcher->expects(self::never())->method('dispatchBatch');
        $cache = new RedisCacheService($relay, new ArrayAdapter(), $database, new NullLogger(), $dispatcher, $this->createMock(UserEntityRepository::class));
        $controller = $this->getMockBuilder(SettingsController::class)->setConstructorArgs([
            $repository, $database, $pool, $this->createMock(VanityNameService::class),
            $this->createMock(PublicationSubdomainService::class), $cache,
            $this->createMock(RelayRegistry::class), new NullLogger(),
            $this->createMock(RelayUserActivityStore::class), new PaymentTargetService($repository),
        ])->onlyMethods(['getUser', 'render', 'getParameter'])->getMock();
        $controller->method('getUser')->willReturn($user);
        $controller->method('getParameter')->with('kernel.enabled_locales')->willReturn(['en']);
        $controller->expects(self::exactly(2))->method('render')->willReturnCallback(
            static function (string $view, array $parameters) use ($warm, $owner): Response {
                if ($view === 'settings/index.html.twig') {
                    self::assertSame('cached', $parameters['rawProfileEvent']['id']);
                    self::assertSame(['name' => 'Cached'], $parameters['existingContent']);
                    self::assertSame($warm ? ['writers', 'another'] : [], array_map(
                        static fn(Event $event): string => $event->getSlug(),
                        $parameters['events']['follow_packs'],
                    ));
                    self::assertSame($warm, $parameters['events'][3] !== null);
                } else {
                    self::assertSame('settings/follow-pack.html.twig', $view);
                    self::assertSame($owner, $parameters['pubkey']);
                    self::assertSame(!$warm, $parameters['selectedFollowPackMissing']);
                    self::assertSame($warm ? ['Latest', 'Another'] : [], array_column($parameters['existingFollowPacks'], 'title'));
                }
                return new Response();
            },
        );
        $controller->index();
        $controller->followPackSetup(new Request());
        $api = json_decode($controller->getFollowPack()->getContent(), true);
        self::assertSame($warm ? ['Latest', 'Another'] : [], array_column($api['packs'], 'title'));
        self::assertSame('39089:' . $owner . ':writers', $api['selectedCoordinate']);
        $database->close();
    }

    public static function localStates(): iterable
    {
        yield 'local miss' => [false];
        yield 'local data' => [true];
    }

    public function testProtectedRoutesAndCrossOwnerMutation(): void
    {
        foreach (['index', 'followPackSetup', 'getFollowPack', 'setFollowPack'] as $method) {
            $attributes = (new \ReflectionMethod(SettingsController::class, $method))->getAttributes(IsGranted::class);
            self::assertCount(1, $attributes);
            self::assertSame('ROLE_USER', $attributes[0]->newInstance()->attribute);
        }
        $repository = $this->createMock(EventRepository::class);
        $database = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class);
        $database->expects(self::never())->method('flush');
        $controller = $this->getMockBuilder(SettingsController::class)->setConstructorArgs([
            $repository, $database, new ArrayAdapter(), $this->createMock(VanityNameService::class),
            $this->createMock(PublicationSubdomainService::class), $this->createMock(RedisCacheService::class),
            $this->createMock(RelayRegistry::class), new NullLogger(),
            $this->createMock(RelayUserActivityStore::class), new PaymentTargetService($repository),
        ])->onlyMethods(['getUser'])->getMock();
        $user = new User();
        $user->setNpub(PublicKey::fromHex(str_repeat('a', 64))->toBech32());
        $controller->method('getUser')->willReturn($user);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $request = new Request(content: json_encode(['coordinate' => '39089:' . str_repeat('b', 64) . ':writers']));
        self::assertSame(403, $controller->setFollowPack($request, $bus)->getStatusCode());
        self::assertNull($user->getFollowPackCoordinate());
    }

    public function testExplicitRelaySyncStillDispatchesFullSync(): void
    {
        $owner = str_repeat('a', 64);
        $user = new User();
        $user->setNpub(PublicKey::fromHex($owner)->toBech32());
        $repository = $this->createMock(EventRepository::class);
        $controller = $this->getMockBuilder(SettingsController::class)
            ->setConstructorArgs([
                $repository, $this->createMock(\Doctrine\ORM\EntityManagerInterface::class),
                $this->createMock(CacheItemPoolInterface::class),
                $this->createMock(VanityNameService::class),
                $this->createMock(PublicationSubdomainService::class),
                $this->createMock(RedisCacheService::class),
                $this->createMock(RelayRegistry::class), new NullLogger(),
                $this->createMock(RelayUserActivityStore::class), new PaymentTargetService($repository),
            ])
            ->onlyMethods(['getUser'])->getMock();
        $controller->method('getUser')->willReturn($user);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturnCallback(
            static function (object $message) use ($owner): Envelope {
                self::assertInstanceOf(UpdateRelayListMessage::class, $message);
                self::assertSame($owner, $message->pubkeyHex);
                self::assertTrue($message->fullSync);
                return new Envelope($message);
            },
        );

        $response = $controller->syncFromRelays($bus);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['success' => true], json_decode($response->getContent(), true));
    }

    /** @return iterable<string, array{bool}> */
    public static function creationModes(): iterable
    {
        foreach (['missing', 'cached', 'database'] as $source) {
            yield "normal entry edits selected pack: $source" => [false, $source];
            yield "new shortcut starts an empty pack: $source" => [true, $source];
        }
    }

    /** @dataProvider creationModes */
    public function testNewPackDoesNotOverwriteSelectedPack(bool $new, string $source): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('The isolated follow-pack query requires pdo_sqlite.');
        }
        $config = ORMSetup::createAttributeMetadataConfig([dirname(__DIR__, 3) . '/src/Entity'], true);
        if (PHP_VERSION_ID >= 80400) {
            $config->enableNativeLazyObjects(true);
        } else {
            $config->setProxyDir(sys_get_temp_dir());
            $config->setProxyNamespace('Tests\DoctrineProxies');
        }
        $database = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), $config);
        $database->getClassMetadata(Event::class)->setCustomRepositoryClass(\Doctrine\ORM\EntityRepository::class);
        (new SchemaTool($database))->createSchema([$database->getClassMetadata(Event::class)]);
        $owner = str_repeat('a', 64);
        $member = str_repeat('b', 64);
        $coordinate = '39089:' . $owner . ':writers';
        $pack = new Event();
        $pack->setId(str_repeat('c', 64));
        $pack->setPubkey($owner);
        $pack->setKind(39089);
        $pack->setCreatedAt(123);
        $pack->setTags([
            ['d', 'writers'], ['title', 'My writers'], ['image', 'https://example.com/pack.jpg'],
            ['description', 'Recommended writers'], ['p', $member],
        ]);
        $pack->setDTag('writers');
        $database->persist($pack);
        $database->flush();

        $repository = $this->createMock(EventRepository::class);
        $follows = new Event();
        $follows->setTags([['p', $member]]);
        $repository->method('findLatestByPubkeyAndKind')->willReturn($follows);
        $repository->expects(self::once())->method('createQueryBuilder')->with('e')
            ->willReturn($database->createQueryBuilder()->select('e')->from(Event::class, 'e'));
        $pool = new ArrayAdapter();
        $localUser = new User();
        $localUser->setNpub(PublicKey::fromHex($member)->toBech32());
        $localUser->setName('Writer');
        $users = $this->createMock(UserEntityRepository::class);
        $users->method('findOneBy')->willReturn($source === 'database' ? $localUser : null);
        if ($source === 'cached') {
            $pool->save($pool->getItem('0_' . $member)->set(new UserMetadata(name: 'Writer')));
        }
        $dispatcher = $this->createMock(ProfileUpdateDispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $dispatcher->expects(self::never())->method('dispatchBatch');
        $cache = new RedisCacheService(
            $this->createMock(NostrClient::class), $pool, $database, new NullLogger(), $dispatcher, $users,
        );
        $controller = $this->getMockBuilder(SettingsController::class)
            ->setConstructorArgs([
                $repository, $database, $this->createMock(CacheItemPoolInterface::class),
                $this->createMock(VanityNameService::class),
                $this->createMock(PublicationSubdomainService::class),
                $cache, $this->createMock(RelayRegistry::class),
                new NullLogger(), $this->createMock(RelayUserActivityStore::class),
                new PaymentTargetService($repository),
            ])
            ->onlyMethods(['getUser', 'render'])
            ->getMock();
        $user = new User();
        $user->setNpub(PublicKey::fromHex($owner)->toBech32());
        $user->setFollowPackCoordinate($coordinate);
        $controller->method('getUser')->willReturn($user);
        $controller->expects(self::once())->method('render')
            ->willReturnCallback(static function (string $template, array $parameters) use ($new, $coordinate, $member, $source): Response {
                self::assertSame('settings/follow-pack.html.twig', $template);
                self::assertSame($coordinate, $parameters['selectedFollowPackCoordinate']);
                self::assertFalse($parameters['selectedFollowPackMissing']);
                self::assertCount(1, $parameters['existingFollowPacks']);
                self::assertSame($new ? '' : 'writers', $parameters['existingPackDtag']);
                self::assertSame($new ? '' : 'My writers', $parameters['existingPackTitle']);
                self::assertSame($new ? '' : 'https://example.com/pack.jpg', $parameters['existingPackImage']);
                self::assertSame($new ? '' : 'Recommended writers', $parameters['existingPackDescription']);
                self::assertCount($new ? 0 : 1, $parameters['existingPackMembers']);
                $expectedName = $source === 'missing' ? UserMetadata::createDefault($member)->name : 'Writer';
                self::assertCount(1, $parameters['followsProfiles']);
                self::assertSame($expectedName, $parameters['followsProfiles'][0]['name']);
                if (!$new) {
                    self::assertSame($expectedName, $parameters['existingPackMembers'][0]['name']);
                    self::assertSame(PublicKey::fromHex($member)->toBech32(), $parameters['existingPackMembers'][0]['npub']);
                }

                return new Response();
            });

        self::assertSame(200, $controller->followPackSetup(new Request($new ? ['new' => '1'] : []))->getStatusCode());
        self::assertSame($coordinate, $user->getFollowPackCoordinate());
        $database->close();
    }
}
