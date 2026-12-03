<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\Reader\BookmarksController;
use App\Entity\Event;
use App\Entity\User;
use App\Repository\EventRepository;
use App\Service\Nostr\NostrEventVerifier;
use App\Service\Nostr\NostrSigner;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;
use Innis\Nostr\Core\Domain\Service\SignatureServiceInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Twig\Environment;

final class BookmarksLocalReadTest extends TestCase
{
    private const OWNER = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const OTHER = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    public function testWarmPageAndCurrentReadOnlyOwnedNewestEventsWithoutMutation(): void
    {
        $tags = [['title', 'latest'], ['t', 'news'], ['t', 'news'], ['x', 'unchanged']];
        $events = [
            $this->event('1', self::OWNER, 10003, 10, [['t', 'old']]),
            $this->event('2', self::OWNER, 10003, 30, $tags),
            $this->event('3', self::OWNER, 30003, 20, [['d', 'a'], ['t', 'set-old']]),
            $this->event('4', self::OWNER, 30003, 40, [['d', 'a'], ['t', 'set-new']]),
            $this->event('5', self::OWNER, 30003, 25, [['d', 'b'], ['t', 'other-set']]),
            $this->event('6', self::OTHER, 10003, 50, [['t', 'private-other']]),
        ];
        $database = $this->database($events);
        $captured = null;
        $controller = $this->controller(self::OWNER, $captured);
        $targets = $this->createMock(EventRepository::class);
        $targets->expects(self::never())->method('findByIds');

        try {
            $controller->index($database, $targets);
            self::assertSame([str_repeat('4', 64), str_repeat('2', 64), str_repeat('5', 64)], array_column($captured['bookmarks'], 'id'));
            self::assertSame($tags, $captured['bookmarks'][1]->tags);
            self::assertSame('signed content', $captured['bookmarks'][1]->content);
            self::assertSame(['news', 'news'], array_column($captured['bookmarks'][1]->items, 'value'));
            self::assertArrayNotHasKey('syncing', $captured);
            $current = json_decode($controller->currentBookmarks($database)->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['tags' => $tags, 'eventExists' => true], $current);
            $database->clear();
            $stored = $database->getRepository(Event::class)->findAll();
            self::assertCount(6, $stored);
            $latest = $database->find(Event::class, str_repeat('2', 64));
            self::assertSame($tags, $latest->getTags());
            self::assertSame('signature', $latest->getSig());
            self::assertSame('signed content', $latest->getContent());
        } finally {
            $database->close();
        }
    }

    public function testColdPageAndCurrentDoNotSyncAndDoNotExposeAnotherOwner(): void
    {
        $database = $this->database([$this->event('6', self::OTHER, 10003, 50, [['t', 'other']])]);
        $captured = null;
        $controller = $this->controller(self::OWNER, $captured);
        $targets = $this->createMock(EventRepository::class);
        $targets->expects(self::never())->method('findByIds');

        try {
            $controller->index($database, $targets);
            self::assertSame([], $captured['bookmarks']);
            self::assertArrayNotHasKey('syncing', $captured);
            self::assertSame(
                ['tags' => [], 'eventExists' => false],
                json_decode($controller->currentBookmarks($database)->getContent(), true, flags: JSON_THROW_ON_ERROR),
            );
            $database->clear();
            self::assertCount(1, $database->getRepository(Event::class)->findAll());
        } finally {
            $database->close();
        }
    }

    public function testAnonymousCurrentReadDoesNotQueryDatabase(): void
    {
        $captured = null;
        $controller = $this->controller(null, $captured);
        $em = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class);
        $em->expects(self::never())->method('getRepository');
        self::assertSame(401, $controller->currentBookmarks($em)->getStatusCode());
    }

    public function testAnonymousPageRedirectsBeforeReading(): void
    {
        $captured = null;
        $controller = $this->controller(null, $captured);
        $em = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class);
        $em->expects(self::never())->method('getRepository');
        $targets = $this->createMock(EventRepository::class);
        $targets->expects(self::never())->method('findByIds');
        self::assertSame('/', $controller->index($em, $targets)->getTargetUrl());
    }

    public function testEventReferencesAreBatchResolvedWithoutChangingSignedTagsOrOrder(): void
    {
        $first = str_repeat('c', 64);
        $second = str_repeat('d', 64);
        $tags = [['e', $first, 'wss://one'], ['e', $second], ['e', $first, 'wss://two']];
        $database = $this->database([$this->event('1', self::OWNER, 10003, 10, $tags)]);
        $captured = null;
        $targets = $this->createMock(EventRepository::class);
        $targets->expects(self::once())->method('findByIds')->with([$first, $second])->willReturn([]);
        try {
            $this->controller(self::OWNER, $captured)->index($database, $targets);
            self::assertSame($tags, $captured['bookmarks'][0]->tags);
            self::assertSame([$first, $second, $first], array_column($captured['bookmarks'][0]->items, 'value'));
            self::assertSame(['wss://one', null, 'wss://two'], array_column($captured['bookmarks'][0]->items, 'relay'));
        } finally {
            $database->close();
        }
    }

    public function testPageHasLocalAbsenceAndNoImplicitListPolling(): void
    {
        $template = file_get_contents(dirname(__DIR__, 3) . '/templates/pages/my-bookmarks.html.twig');
        $client = file_get_contents(dirname(__DIR__, 3) . '/assets/controllers/ui/bookmark_list_controller.js');
        self::assertStringContainsString("'local_content.not_available'|trans", $template);
        self::assertStringNotContainsString('noBookmarksHint', $template);
        self::assertStringNotContainsString('syncing', $template);
        self::assertStringNotContainsString('setTimeout', $template . $client);
        self::assertStringNotContainsString('setInterval', $template . $client);
        self::assertStringNotContainsString('location.reload', $template . $client);
    }

    private function controller(?string $owner, ?array &$captured): BookmarksController
    {
        $controller = new BookmarksController(new NostrEventVerifier(new NostrSigner($this->createMock(SignatureServiceInterface::class))));
        $container = new Container();
        $storage = new TokenStorage();
        if ($owner !== null) {
            $user = new User();
            $user->setNpub(PublicKey::fromHex($owner)->toBech32());
            $storage->setToken(new UsernamePasswordToken($user, 'main', ['ROLE_USER']));
        }
        $container->set('security.token_storage', $storage);
        $router = $this->createMock(UrlGeneratorInterface::class);
        $router->method('generate')->willReturn('/');
        $container->set('router', $router);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $container->set('messenger.default_bus', $bus);
        $twig = $this->createMock(Environment::class);
        $twig->method('render')->willReturnCallback(static function (string $template, array $parameters) use (&$captured): string {
            self::assertSame('pages/my-bookmarks.html.twig', $template);
            $captured = $parameters;
            return 'bookmarks';
        });
        $container->set('twig', $twig);
        $controller->setContainer($container);
        return $controller;
    }

    private function event(string $id, string $owner, int $kind, int $createdAt, array $tags): Event
    {
        $event = new Event();
        $event->setId(str_repeat($id, 64));
        $event->setPubkey($owner);
        $event->setKind($kind);
        $event->setCreatedAt($createdAt);
        $event->setTags($tags);
        $event->setContent('signed content');
        $event->setSig('signature');
        $event->extractAndSetDTag();
        return $event;
    }

    /** @param list<Event> $events */
    private function database(array $events): EntityManager
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('SQLite is required for the local bookmark read test.');
        }
        $config = ORMSetup::createAttributeMetadataConfig([dirname(__DIR__, 3) . '/src/Entity'], true);
        if (PHP_VERSION_ID >= 80400) {
            $config->enableNativeLazyObjects(true);
        } else {
            $config->setProxyDir(dirname(__DIR__, 3) . '/var/cache/test/doctrine');
            $config->setProxyNamespace('Tests\DoctrineProxies');
        }
        $database = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), $config);
        $database->getClassMetadata(Event::class)->setCustomRepositoryClass(\Doctrine\ORM\EntityRepository::class);
        (new SchemaTool($database))->createSchema([$database->getClassMetadata(Event::class)]);
        foreach ($events as $event) {
            $database->persist($event);
        }
        $database->flush();
        $database->clear();
        return $database;
    }
}
