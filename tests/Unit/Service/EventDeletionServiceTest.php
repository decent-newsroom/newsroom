<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\Article;
use App\Entity\DeletedEvent;
use App\Entity\Event;
use App\Entity\Magazine;
use App\Entity\SubscriptionChange;
use App\Entity\Update;
use App\Entity\UpdateSubscription;
use App\Entity\User;
use App\Enum\KindsEnum;
use App\Repository\DeletedEventRepository;
use App\Repository\EventRepository;
use App\Repository\MagazineRepository;
use App\Service\EventDeletionService;
use Doctrine\Bundle\DoctrineBundle\Repository\ContainerRepositoryFactory;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ServiceLocator;

class EventDeletionServiceTest extends TestCase
{
    public function testArticleCoordinateDeletionKeepsDraftAndNewerRevision(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Requires pdo_sqlite.');
        }

        $registry = $this->createMock(ManagerRegistry::class);
        $config = ORMSetup::createAttributeMetadataConfig([dirname(__DIR__, 3) . '/src/Entity'], true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER));
        if (PHP_VERSION_ID >= 80400) {
            $config->enableNativeLazyObjects(true);
        } else {
            $config->setProxyDir(sys_get_temp_dir());
            $config->setProxyNamespace('Tests\\DoctrineProxies');
        }
        $config->setRepositoryFactory(new ContainerRepositoryFactory(new ServiceLocator([
            DeletedEventRepository::class => static fn () => new DeletedEventRepository($registry),
            EventRepository::class => static fn () => new EventRepository($registry),
        ])));
        $em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), $config);
        $registry->method('getManagerForClass')->willReturn($em);
        $entities = [Article::class, DeletedEvent::class, Event::class, SubscriptionChange::class,
            Update::class, UpdateSubscription::class, User::class];
        (new SchemaTool($em))->createSchema(array_map($em->getClassMetadata(...), $entities));

        $pubkey = str_repeat('a', 64);
        foreach (['published' => [30023, 100], 'draft' => [30024, 100], 'newer' => [30023, 300]] as $id => [$kind, $timestamp]) {
            $em->persist((new Article())->setEventId($id)->setPubkey($pubkey)->setKind($kind)
                ->setSlug('my-slug')->setCreatedAt($timestamp)->setSig('')->setCurrentPlaces([]));
        }
        $em->flush();

        $deletionRequest = new Event();
        $deletionRequest->setId(str_repeat('b', 64));
        $deletionRequest->setKind(KindsEnum::DELETION_REQUEST->value);
        $deletionRequest->setPubkey($pubkey);
        $deletionRequest->setCreatedAt(200);
        $deletionRequest->setTags([['a', '30023:' . $pubkey . ':my-slug']]);

        $result = (new EventDeletionService($registry, new NullLogger()))->processDeletionRequest($deletionRequest);

        self::assertSame(['processed' => 1, 'suppressed' => 0, 'skipped' => 0], $result);
        self::assertSame(['draft', 'newer'], $em->getConnection()->fetchFirstColumn('SELECT event_id FROM article ORDER BY event_id'));
    }

    public function testFlushesAndClearsLargeDeletionRequestsInChunks(): void
    {
        $deletionRequest = new Event();
        $deletionRequest->setId('delete-request');
        $deletionRequest->setKind(KindsEnum::DELETION_REQUEST->value);
        $deletionRequest->setPubkey('pubkey-1');
        $deletionRequest->setCreatedAt(123);
        $deletionRequest->setContent('cleanup');
        $deletionRequest->setTags(array_map(
            static fn (int $i): array => ['e', sprintf('event-%02d', $i)],
            range(1, 51),
        ));

        $eventRepository = $this->createMock(EventRepository::class);
        $eventRepository->expects($this->exactly(51))
            ->method('find')
            ->willReturn(null);

        $deletedEventRepository = $this->createMock(DeletedEventRepository::class);
        $deletedEventRepository->expects($this->exactly(51))
            ->method('findByTargetRef')
            ->willReturn(null);

        $magazineRepository = $this->createMock(MagazineRepository::class);
        $magazineRepository->expects($this->never())->method('findBySlug');

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('isOpen')->willReturn(true);
        $entityManager->method('getRepository')->willReturnCallback(
            static function (string $className) use ($eventRepository, $deletedEventRepository, $magazineRepository) {
                return match ($className) {
                    Event::class => $eventRepository,
                    DeletedEvent::class => $deletedEventRepository,
                    Magazine::class => $magazineRepository,
                    default => throw new \InvalidArgumentException('Unexpected repository: ' . $className),
                };
            }
        );
        $entityManager->expects($this->exactly(51))
            ->method('persist')
            ->with($this->isInstanceOf(DeletedEvent::class));
        $entityManager->expects($this->exactly(2))->method('flush');
        $entityManager->expects($this->exactly(2))->method('clear');

        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagerForClass')->with(DeletedEvent::class)->willReturn($entityManager);
        $registry->expects($this->never())->method('resetManager');

        $service = new EventDeletionService($registry, new NullLogger());

        $result = $service->processDeletionRequest($deletionRequest);

        self::assertSame([
            'processed' => 0,
            'suppressed' => 51,
            'skipped' => 0,
        ], $result);
    }

    public function testContinuesAfterSingleTargetFailureWithinSameRequest(): void
    {
        $deletionRequest = new Event();
        $deletionRequest->setId('delete-request');
        $deletionRequest->setKind(KindsEnum::DELETION_REQUEST->value);
        $deletionRequest->setPubkey('pubkey-1');
        $deletionRequest->setCreatedAt(456);
        $deletionRequest->setTags([
            ['e', 'broken-event'],
            ['e', 'ok-event'],
        ]);

        $eventRepository = $this->createMock(EventRepository::class);
        $eventRepository->expects($this->exactly(2))
            ->method('find')
            ->willReturn(null);

        $deletedEventRepository = $this->createMock(DeletedEventRepository::class);
        $deletedEventRepository->expects($this->exactly(2))
            ->method('findByTargetRef')
            ->willReturnOnConsecutiveCalls(
                $this->throwException(new \RuntimeException('broken tombstone write')),
                null,
            );

        $magazineRepository = $this->createMock(MagazineRepository::class);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('isOpen')->willReturn(true);
        $entityManager->method('getRepository')->willReturnCallback(
            static function (string $className) use ($eventRepository, $deletedEventRepository, $magazineRepository) {
                return match ($className) {
                    Event::class => $eventRepository,
                    DeletedEvent::class => $deletedEventRepository,
                    Magazine::class => $magazineRepository,
                    default => throw new \InvalidArgumentException('Unexpected repository: ' . $className),
                };
            }
        );
        $entityManager->expects($this->once())
            ->method('persist')
            ->with($this->isInstanceOf(DeletedEvent::class));
        $entityManager->expects($this->once())->method('flush');
        $entityManager->expects($this->exactly(2))->method('clear');

        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagerForClass')->with(DeletedEvent::class)->willReturn($entityManager);
        $registry->expects($this->never())->method('resetManager');

        $service = new EventDeletionService($registry, new NullLogger());

        $result = $service->processDeletionRequest($deletionRequest);

        self::assertSame([
            'processed' => 0,
            'suppressed' => 1,
            'skipped' => 1,
        ], $result);
    }

    public function testDuplicateTargetRefsInSingleRequestDoNotInsertDuplicateTombstones(): void
    {
        $deletionRequest = new Event();
        $deletionRequest->setId('delete-request');
        $deletionRequest->setKind(KindsEnum::DELETION_REQUEST->value);
        $deletionRequest->setPubkey('pubkey-1');
        $deletionRequest->setCreatedAt(789);
        $deletionRequest->setTags([
            ['e', 'same-event-id'],
            ['e', 'same-event-id'],
        ]);

        $eventRepository = $this->createMock(EventRepository::class);
        $eventRepository->expects($this->exactly(2))
            ->method('find')
            ->willReturn(null);

        $deletedEventRepository = $this->createMock(DeletedEventRepository::class);
        $deletedEventRepository->expects($this->once())
            ->method('findByTargetRef')
            ->with('same-event-id')
            ->willReturn(null);

        $magazineRepository = $this->createMock(MagazineRepository::class);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('isOpen')->willReturn(true);
        $entityManager->method('getRepository')->willReturnCallback(
            static function (string $className) use ($eventRepository, $deletedEventRepository, $magazineRepository) {
                return match ($className) {
                    Event::class => $eventRepository,
                    DeletedEvent::class => $deletedEventRepository,
                    Magazine::class => $magazineRepository,
                    default => throw new \InvalidArgumentException('Unexpected repository: ' . $className),
                };
            }
        );
        $entityManager->expects($this->once())
            ->method('persist')
            ->with($this->isInstanceOf(DeletedEvent::class));
        $entityManager->expects($this->once())->method('flush');
        $entityManager->expects($this->once())->method('clear');

        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagerForClass')->with(DeletedEvent::class)->willReturn($entityManager);
        $registry->expects($this->never())->method('resetManager');

        $service = new EventDeletionService($registry, new NullLogger());

        $result = $service->processDeletionRequest($deletionRequest);

        self::assertSame([
            'processed' => 0,
            'suppressed' => 2,
            'skipped' => 0,
        ], $result);
    }
}

