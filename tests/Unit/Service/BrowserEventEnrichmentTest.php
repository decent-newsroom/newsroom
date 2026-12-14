<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\Event;
use App\Controller\Api\EventEnrichmentController;
use App\Enum\KindsEnum;
use App\Exception\BannedAuthorEvent;
use App\Repository\DeletedEventRepository;
use App\Repository\EventRepository;
use App\Service\ArticlePublicationIndexer;
use App\Service\BrowserArticleProjector;
use App\Service\BrowserEventEnrichment;
use App\Service\EventDeletionService;
use App\Service\GenericEventProjector;
use App\Service\Graph\EventIngestionListener;
use App\Service\Graph\RecordIdentityService;
use App\Service\HighlightProjector;
use App\Service\Nostr\AuthorIngestionGate;
use App\Service\Nostr\NostrEventIngressGuard;
use App\Service\Nostr\NostrEventVerifier;
use App\Service\Nostr\NostrSigner;
use App\Service\Nostr\Projector\RelayDiscoveryEventProjector;
use App\Service\ReplaceableEventCleanupService;
use App\Service\UserRolePromoter;
use DecentNewsroom\NostrKernelBundle\Contract\Event\EventNormalizerInterface;
use DecentNewsroom\NostrKernelBundle\Domain\Event\EventKind;
use DecentNewsroom\NostrKernelBundle\Domain\Event\EventTags;
use DecentNewsroom\NostrKernelBundle\Domain\Event\NostrEvent;
use DecentNewsroom\NostrKernelBundle\Domain\Identity\Pubkey;
use Innis\Nostr\Core\Infrastructure\Adapter\Secp256k1SignatureAdapter;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\MessageBusInterface;

final class BrowserEventEnrichmentTest extends TestCase
{
    private NostrSigner $signer;
    private AuthorIngestionGate $authors;
    private DeletedEventRepository $deletions;
    private EventRepository $events;
    private GenericEventProjector $projector;
    private EventIngestionListener $graph;
    private BrowserArticleProjector $articles;
    private BrowserEventEnrichment $service;

    protected function setUp(): void
    {
        $this->signer = new NostrSigner(Secp256k1SignatureAdapter::create());
        $normalizer = $this->createMock(EventNormalizerInterface::class);
        $normalizer->method('normalize')->willReturn(new NostrEvent(
            new EventKind(1), new Pubkey(str_repeat('a', 64)), EventTags::fromRaw([]),
        ));
        $this->authors = $this->createMock(AuthorIngestionGate::class);
        $this->deletions = $this->createMock(DeletedEventRepository::class);
        $this->events = $this->createMock(EventRepository::class);
        $this->projector = $this->createMock(GenericEventProjector::class);
        $this->graph = $this->createMock(EventIngestionListener::class);
        $this->articles = $this->createMock(BrowserArticleProjector::class);
        $this->service = new BrowserEventEnrichment(
            new NostrEventIngressGuard($normalizer), new NostrEventVerifier($this->signer),
            $this->authors, $this->deletions, $this->events, $this->projector, $this->graph,
            $this->articles, new NullLogger(),
        );
    }

    public function testRealSignatureAndIdAreVerifiedBeforeProjection(): void
    {
        $event = $this->signed();
        $this->projector->expects(self::never())->method('projectEventFromNostrEvent');
        $badId = $event;
        $badId['id'] = str_repeat('0', 64);
        $badSignature = $event;
        $badSignature['sig'] = str_repeat('0', 128);
        $badContent = $event;
        $badContent['content'] = 'tampered';
        foreach ([$badId, $badSignature, $badContent, array_diff_key($event, ['sig' => true])] as $bad) {
            self::assertSame('invalid', $this->service->enrich($bad)['status']);
        }
    }

    public function testSupportedEventIsStoredAndDuplicateIsIdempotent(): void
    {
        $event = $this->signed();
        $entity = new Event();
        $entity->setId($event['id']);
        $this->events->expects(self::exactly(4))->method('find')->willReturnOnConsecutiveCalls(null, $entity, $entity, $entity);
        $this->projector->expects(self::exactly(2))->method('projectEventFromNostrEvent')->willReturn($entity);
        self::assertSame('saved', $this->service->enrich($event)['status']);
        self::assertSame('duplicate', $this->service->enrich($event)['status']);
    }

    public function testExistingArticleStillGetsProjected(): void
    {
        $event = $this->signed(30023);
        $entity = new Event();
        $entity->setId($event['id']);
        $this->events->method('find')->willReturn($entity);
        $this->projector->method('projectEventFromNostrEvent')->willReturn($entity);
        $this->graph->expects(self::once())->method('processEvent')->with($entity);
        $this->articles->expects(self::once())->method('project')->with((object) $event);
        self::assertSame(['id' => $event['id'], 'status' => 'duplicate', 'graph' => 'processed', 'article' => 'processed'], $this->service->enrich($event));
    }

    public function testUnsupportedAndMalformedEventsDoNotReachProjector(): void
    {
        $this->projector->expects(self::never())->method('projectEventFromNostrEvent');
        foreach ([5, 27235, 30078, 30024, 9999] as $kind) {
            self::assertSame('unsupported', $this->service->enrich($this->signed($kind))['status']);
        }
        $event = $this->signed();
        $event['tags'] = [['e', 123]];
        self::assertSame('invalid', $this->service->enrich($event)['status']);
    }

    public function testProtectedArticleCannotBeStoredThroughBrowserEnrichment(): void
    {
        $event = $this->signer->signWithPrivateKey(
            KindsEnum::LONGFORM->value, [['d', 'slug'], ['-']], 'protected', str_repeat('0', 63) . '1',
        )->toArray();
        $this->events->expects(self::never())->method('find');
        $this->projector->expects(self::never())->method('projectEventFromNostrEvent');
        $this->articles->expects(self::never())->method('project');

        self::assertSame(['id' => $event['id'], 'status' => 'unsupported'], $this->service->enrich($event));
    }

    public function testPublicKindAllowlistAndExcludedKindsAreExplicit(): void
    {
        $allowed = EventEnrichmentController::SUPPORTED_KINDS;
        self::assertCount(count(array_unique($allowed)), $allowed);
        foreach (KindsEnum::cases() as $kind) {
            if (in_array($kind, [KindsEnum::DELETION_REQUEST, KindsEnum::HTTP_AUTH, KindsEnum::LONGFORM_DRAFT, KindsEnum::APP_DATA], true)) {
                self::assertNotContains($kind->value, $allowed);
            } else {
                self::assertContains($kind->value, $allowed);
            }
        }
    }

    /** @dataProvider publicContextKinds */
    public function testSignedUserContextKindsAreStored(int $kind): void
    {
        $event = $this->signed($kind);
        $entity = new Event();
        $entity->setId($event['id']);
        $this->events->method('find')->willReturnOnConsecutiveCalls(null, $entity);
        $this->projector->expects(self::once())->method('projectEventFromNostrEvent')
            ->with((object) $event, 'browser-enrichment')->willReturn($entity);
        self::assertSame('saved', $this->service->enrich($event)['status']);
    }

    public static function publicContextKinds(): array
    {
        return [[0], [3], [10000], [10001], [10002], [10003], [10015], [10020], [10063], [10133], [30015]];
    }

    public function testTombstonedAndBannedAuthorsAreNotProjected(): void
    {
        $event = $this->signed(30023);
        $this->deletions->expects(self::once())->method('isSuppressed')
            ->with($event['id'], 30023, $event['pubkey'], 'slug', $event['created_at'])
            ->willReturn(true);
        $this->projector->expects(self::never())->method('projectEventFromNostrEvent');
        $this->articles->expects(self::never())->method('project');
        self::assertSame('suppressed', $this->service->enrich($event)['status']);

        $this->authors->method('assertAllowed')->willThrowException(new BannedAuthorEvent());
        self::assertSame('suppressed', $this->service->enrich($event)['status']);
    }

    public function testStorageFailureAndUnstoredStubAreNotReportedAsSaved(): void
    {
        $event = $this->signed(30023);
        $entity = new Event();
        $entity->setId($event['id']);
        $this->events->method('find')->willReturn(null);
        $this->projector->method('projectEventFromNostrEvent')
            ->willReturnOnConsecutiveCalls($entity, self::throwException(new \RuntimeException('database unavailable')));
        $this->articles->expects(self::never())->method('project');
        self::assertSame('not_stored', $this->service->enrich($event)['status']);
        self::assertSame('failed', $this->service->enrich($event)['status']);
    }

    public function testArticleFailureIsReportedWithoutLosingRawSuccess(): void
    {
        $event = $this->signed(30023);
        $entity = new Event();
        $entity->setId($event['id']);
        $this->events->method('find')->willReturnOnConsecutiveCalls(null, $entity);
        $this->projector->method('projectEventFromNostrEvent')->willReturn($entity);
        $this->articles->method('project')->willThrowException(new \RuntimeException('article failed'));
        self::assertSame(['id' => $event['id'], 'status' => 'saved', 'article' => 'failed'], $this->service->enrich($event));
    }

    public function testSharedProjectorFlushesRawEventBeforeGraphProjection(): void
    {
        $event = $this->signed();
        $normalizer = $this->createMock(EventNormalizerInterface::class);
        $normalizer->method('normalize')->willReturn(new NostrEvent(
            new EventKind(1), new Pubkey(str_repeat('a', 64)), EventTags::fromRaw([]),
        ));
        $guard = new NostrEventIngressGuard($normalizer);
        $stored = null;
        $pending = null;
        $this->events->method('find')->willReturnCallback(static function () use (&$stored) { return $stored; });
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('isOpen')->willReturn(true);
        $em->expects(self::once())->method('persist')->willReturnCallback(static function ($entity) use (&$pending) { $pending = $entity; });
        $em->expects(self::once())->method('flush')->willReturnCallback(static function () use (&$stored, &$pending) { $stored = $pending; });
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($em);
        $graph = $this->createMock(EventIngestionListener::class);
        $graph->expects(self::exactly(2))->method('processEvent')->willReturnCallback(
            static function (Event $entity) use (&$stored, $event): void {
                self::assertSame($stored, $entity);
                self::assertSame($event['id'], $entity->getId());
                self::assertSame($event['tags'], $entity->getTags());
            },
        );
        $projector = new GenericEventProjector(
            $registry, $this->events, new NullLogger(), $graph,
            $this->createMock(UserRolePromoter::class), new RecordIdentityService(),
            $this->createMock(ReplaceableEventCleanupService::class), $this->deletions,
            $this->createMock(EventDeletionService::class), $this->createMock(MessageBusInterface::class),
            $this->createMock(RelayDiscoveryEventProjector::class),
            $this->createMock(ArticlePublicationIndexer::class), $this->createMock(HighlightProjector::class),
            $guard, $this->authors,
        );
        $service = new BrowserEventEnrichment(
            $guard, new NostrEventVerifier($this->signer), $this->authors, $this->deletions,
            $this->events, $projector, $graph, $this->articles, new NullLogger(),
        );
        self::assertSame('saved', $service->enrich($event)['status']);
        self::assertSame('duplicate', $service->enrich($event)['status']);
    }

    private function signed(int $kind = 1): array
    {
        return $this->signer->signWithPrivateKey($kind, [['d', 'slug']], 'hello', str_repeat('0', 63) . '1')->toArray();
    }
}
