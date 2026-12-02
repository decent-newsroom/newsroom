<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\AuthorController;
use App\Entity\Article;
use App\Entity\Event;
use App\Repository\ArticleRepository;
use App\Repository\EventRepository;
use App\Service\Nostr\NostrLinkParser;
use App\Service\Nostr\NostrNip19Service;
use App\Service\Reader\ContentAuthorAccessPolicy;
use App\Service\VanityNameService;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class CurationSetLocalReadTest extends TestCase
{
    private const AUTHOR = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const MISSING = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    /** @dataProvider kinds */
    public function testLocalSetKeepsMissingReferencesWithoutStartingWork(int $kind, string $template): void
    {
        $event = $this->event($kind, 'chosen', 20, [
            ['e', self::MISSING, 'wss://hint.example'],
            ['a', '30023:' . self::AUTHOR . ':missing'],
        ]);
        [$controller, $em, $events, $database] = $this->fixtures([$event, $this->event($kind, 'other', 30)]);
        $events->expects(self::once())->method('findBy')->with(['id' => [self::MISSING]])->willReturn([]);
        $events->expects(self::once())->method('findByNaddr')->with(30023, self::AUTHOR, 'missing')->willReturn(null);

        $controller->expects(self::once())->method('render')
            ->willReturnCallback(static function (string $view, array $parameters) use ($template, $event, $kind): Response {
                self::assertSame($template, $view);
                self::assertSame($event, $parameters['curation']);
                self::assertFalse($parameters['hasPendingMediaSync']);
                self::assertSame(2, $parameters['pendingMediaCount']);
                self::assertCount(2, $parameters['items']);
                if ($kind === 30004) {
                    self::assertSame(self::MISSING, $parameters['genericEvents'][0]->id);
                    self::assertTrue($parameters['genericEvents'][0]->notFound);
                    self::assertSame('wss://hint.example', $parameters['genericEvents'][0]->relayHint);
                    self::assertSame('missing', $parameters['articles'][0]->slug);
                } else {
                    self::assertCount(2, $parameters['mediaEvents']);
                    self::assertTrue($parameters['mediaEvents'][0]->notFound);
                    self::assertTrue($parameters['mediaEvents'][1]->notFound);
                }

                return new Response();
            });

        self::assertSame(200, $controller->curationSet($kind, 'chosen', $em, new NullLogger(), $this->npub())->getStatusCode());
        $database->close();
    }

    public static function kinds(): iterable
    {
        yield [30004, 'pages/curation-articles.html.twig'];
        yield [30005, 'pages/curation-videos.html.twig'];
        yield [30006, 'pages/curation-pictures.html.twig'];
    }

    /** @dataProvider kinds */
    public function testPreviouslyMissingReferencesBecomeVisibleWhenAlreadyStored(int $kind, string $template): void
    {
        $set = $this->event($kind, 'chosen', 20, [
            ['e', self::MISSING],
            ['a', '1:' . self::AUTHOR . ':stored'],
        ]);
        $byId = $this->event(1, 'by-id', 10);
        $byId->setId(self::MISSING);
        $byCoordinate = $this->event(1, 'stored', 10);
        [$controller, $em, $events, $database] = $this->fixtures([$set]);
        $events->expects(self::once())->method('findBy')->with(['id' => [self::MISSING]])->willReturn([$byId]);
        $events->expects(self::once())->method('findByNaddr')->with(1, self::AUTHOR, 'stored')->willReturn($byCoordinate);
        $controller->expects(self::once())->method('render')
            ->willReturnCallback(static function (string $view, array $parameters) use ($template, $kind, $byId, $byCoordinate): Response {
                self::assertSame($template, $view);
                self::assertFalse($parameters['hasPendingMediaSync']);
                self::assertSame(0, $parameters['pendingMediaCount']);
                if ($kind === 30004) {
                    self::assertSame([$byCoordinate, $byId], $parameters['genericEvents']);
                } else {
                    self::assertSame([$byId, $byCoordinate], $parameters['mediaEvents']);
                }

                return new Response();
            });

        self::assertSame(200, $controller->curationSet($kind, 'chosen', $em, new NullLogger(), $this->npub())->getStatusCode());
        $database->close();
    }

    public function testLocalMissIsAReal404EvenWhenOtherSlugsExist(): void
    {
        [$controller, $em, $events, $database] = $this->fixtures([$this->event(30004, 'other', 10)]);
        $events->expects(self::never())->method('findBy');
        $controller->expects(self::never())->method('render');

        try {
            $controller->curationSet(30004, 'missing', $em, new NullLogger(), $this->npub());
            self::fail('A missing local set must return 404.');
        } catch (NotFoundHttpException $exception) {
            self::assertSame('Curation set not found', $exception->getMessage());
        } finally {
            $database->close();
        }
    }

    public function testPreviouslyMissingSetRendersOnceItExistsLocally(): void
    {
        $set = $this->event(30004, 'chosen', 20);
        [$controller, $em, $events, $database] = $this->fixtures([$set]);
        $events->expects(self::never())->method('findBy');
        $controller->expects(self::once())->method('render')
            ->willReturnCallback(static function (string $view, array $parameters) use ($set): Response {
                self::assertSame('pages/curation-articles.html.twig', $view);
                self::assertSame($set, $parameters['curation']);
                self::assertSame(0, $parameters['pendingMediaCount']);
                return new Response();
            });

        self::assertSame(200, $controller->curationSet(30004, 'chosen', $em, new NullLogger(), $this->npub())->getStatusCode());
        $database->close();
    }

    public function testInvalidKindStillReturns404BeforeQueryingEvents(): void
    {
        [$controller, $em, , $database] = $this->fixtures([]);
        $em->expects(self::never())->method('getRepository');

        try {
            $controller->curationSet(30023, 'chosen', $em, new NullLogger(), $this->npub());
            self::fail('An invalid kind must return 404.');
        } catch (NotFoundHttpException $exception) {
            self::assertSame('Invalid curation type', $exception->getMessage());
        } finally {
            $database->close();
        }
    }

    public function testSuppressedAuthorIsRejectedBeforeLocalLookup(): void
    {
        [$controller, $em, , $database, $access] = $this->fixtures([]);
        $access->expects(self::once())->method('assertReadable')->with($this->npub())
            ->willThrowException(new NotFoundHttpException('Content not found.'));
        $em->expects(self::never())->method('getRepository');

        try {
            $controller->curationSet(30004, 'chosen', $em, new NullLogger(), $this->npub());
            self::fail('A suppressed author must return 404.');
        } catch (NotFoundHttpException $exception) {
            self::assertSame('Content not found.', $exception->getMessage());
        } finally {
            $database->close();
        }
    }

    private function fixtures(array $seed): array
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('SQLite is required for the local event query.');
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
        foreach ($seed as $event) {
            $database->persist($event);
        }
        $database->flush();

        $events = $this->createMock(EventRepository::class);
        $events->method('createQueryBuilder')->with('e')
            ->willReturn($database->createQueryBuilder()->select('e')->from(Event::class, 'e'));
        $articles = $this->createMock(ArticleRepository::class);
        $articles->method('findOneBy')->willReturn(null);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(static fn (string $class) => match ($class) {
            Event::class => $events,
            Article::class => $articles,
        });
        $em->expects(self::never())->method('persist');
        $em->expects(self::never())->method('flush');
        $access = $this->createMock(ContentAuthorAccessPolicy::class);
        $logger = new NullLogger();
        $controller = $this->getMockBuilder(AuthorController::class)
            ->setConstructorArgs([
                $logger, new NostrLinkParser($logger), $this->createMock(VanityNameService::class),
                $this->createMock(CacheItemPoolInterface::class), $articles, $access,
            ])
            ->onlyMethods(['render'])
            ->getMock();

        return [$controller, $em, $events, $database, $access];
    }

    private function event(int $kind, string $slug, int $createdAt, array $tags = []): Event
    {
        $event = new Event();
        $event->setId(hash('sha256', $kind . $slug));
        $event->setPubkey(self::AUTHOR);
        $event->setKind($kind);
        $event->setCreatedAt($createdAt);
        $event->setContent('');
        $event->setSig(str_repeat('f', 128));
        $event->setTags([['d', $slug], ...$tags]);

        return $event;
    }

    private function npub(): string
    {
        return (new NostrNip19Service())->encodeNpub(self::AUTHOR);
    }
}
