<?php

declare(strict_types=1);

namespace App\Tests\Unit\Bookshelf;

use App\Bookshelf\BookshelfRemoteRevision;
use App\Entity\Event;
use App\Repository\EventRepository;
use App\Service\GenericEventProjector;
use App\Service\Nostr\NostrEventVerifier;
use App\Service\Nostr\NostrRequestExecutor;
use App\Service\Nostr\NostrSigner;
use App\Service\Nostr\RelayEndpoint;
use App\Service\Nostr\RelayPoolInterface;
use App\Service\Nostr\RelayQueryRequest;
use App\Service\Nostr\RelayQueryResult;
use App\Service\Nostr\RelaySet;
use App\Service\Nostr\RelaySetFactory;
use App\Service\Nostr\UserRelayListService;
use Innis\Nostr\Core\Domain\Entity\Event as CoreEvent;
use Innis\Nostr\Core\Infrastructure\Adapter\Secp256k1SignatureAdapter;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class BookshelfRemoteRevisionTest extends TestCase
{
    private const OWNER_KEY = '1111111111111111111111111111111111111111111111111111111111111111';
    private const OTHER_KEY = '2222222222222222222222222222222222222222222222222222222222222222';
    private const NAME = ' Poésie: 随筆 ';

    private ?Event $local = null;
    /** @var list<object> */
    private array $projected = [];
    /** @var list<RelayQueryRequest> */
    private array $requests = [];

    public function testUnsyncedShelfIsStoredAndReported(): void
    {
        $remote = $this->signed(200, [['title', 'Fuller shelf']]);
        self::assertTrue($this->service([$this->signed(100), $remote])->syncNewer($this->owner(), self::NAME, null));
        self::assertSame([$remote->getId()->toHex()], array_column($this->projected, 'id'));
        self::assertSame($remote->toArray()['tags'], $this->projected[0]->tags);
        self::assertCount(1, $this->requests);
        self::assertSame(
            [['authors' => [$this->owner()], '#d' => [self::NAME], 'kinds' => [30045]]],
            $this->requests[0]->getFilters(),
        );
        self::assertSame($this->owner(), $this->requests[0]->getRequestedBy());
        self::assertLessThanOrEqual(5, $this->requests[0]->getDirectBudget() + $this->requests[0]->getGatewayTimeout());
    }

    public function testKnownAndOlderRevisionsAreNotConflicts(): void
    {
        $remote = $this->signed(200);
        self::assertFalse($this->service([$remote])->syncNewer($this->owner(), self::NAME, $remote->getId()->toHex()));
        $this->local = $this->entity($this->signed(300));
        self::assertFalse($this->service([$remote])->syncNewer($this->owner(), self::NAME, $this->local->getId()));
        self::assertFalse($this->service([])->syncNewer($this->owner(), self::NAME, null));
        self::assertSame([], $this->projected);
    }

    public function testNewerRemoteReplacesTheRevisionTheClientEdited(): void
    {
        $this->local = $this->entity($this->signed(100));
        self::assertTrue($this->service([$this->signed(200)])->syncNewer($this->owner(), self::NAME, $this->local->getId()));
    }

    public function testEqualTimestampsUseTheLowestId(): void
    {
        $events = [$this->signed(200, [['title', 'One']]), $this->signed(200, [['title', 'Two']])];
        usort($events, static fn (CoreEvent $a, CoreEvent $b): int => strcmp($a->getId()->toHex(), $b->getId()->toHex()));
        [$lowest, $highest] = $events;

        $this->local = $this->entity($lowest);
        self::assertFalse($this->service([$highest])->syncNewer($this->owner(), self::NAME, $this->local->getId()));
        self::assertSame([], $this->projected);

        $this->local = $this->entity($highest);
        self::assertTrue($this->service([$highest, $lowest])->syncNewer($this->owner(), self::NAME, $this->local->getId()));
        self::assertSame([$lowest->getId()->toHex()], array_column($this->projected, 'id'));
    }

    public function testMismatchedAndUnsignedEventsAreIgnored(): void
    {
        $forged = CoreEvent::fromArray(['content' => 'changed'] + $this->signed(900)->toArray());
        self::assertFalse($this->service([
            $forged,
            $this->signed(900, key: self::OTHER_KEY),
            $this->signed(900, name: trim(self::NAME)),
            $this->signed(900, kind: 30003),
        ])->syncNewer($this->owner(), self::NAME, null));
        self::assertSame([], $this->projected);
    }

    /** @dataProvider refusals */
    public function testRefusedProjectionDoesNotBlockTheWrite(bool $throws): void
    {
        $service = $this->service([$this->signed(200)], static function () use ($throws): void {
            if ($throws) {
                throw new \RuntimeException('blocked author');
            }
        });
        self::assertFalse($service->syncNewer($this->owner(), self::NAME, null));
        self::assertFalse($service->syncNewer($this->owner(), self::NAME, null));
        self::assertCount(2, $this->projected);
    }

    /** @return iterable<string, array{bool}> */
    public static function refusals(): iterable
    {
        yield 'tombstoned' => [false];
        yield 'ingestion gate' => [true];
    }

    public function testLookupFailureIsLoggedAndIgnored(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');
        $service = $this->service([], logger: $logger, failure: new \RuntimeException('offline'));
        self::assertFalse($service->syncNewer($this->owner(), self::NAME, null));
    }

    public function testDirectLookupsShareOneDeadline(): void
    {
        $remote = $this->signed(200);
        self::assertTrue($this->service([$remote], gateway: false)->syncNewer($this->owner(), self::NAME, null));
        self::assertSame(
            [['ws://local.example'], ['wss://author.example']],
            array_map(static fn (RelayQueryRequest $request): array => $request->getRelaySet()->getUrls(), $this->requests),
        );
        foreach ($this->requests as $request) {
            self::assertSame(2, $request->getDirectBudget());
        }
    }

    /** @param list<CoreEvent> $remote */
    private function service(
        array $remote,
        ?\Closure $project = null,
        ?LoggerInterface $logger = null,
        bool $gateway = true,
        ?\Throwable $failure = null,
    ): BookshelfRemoteRevision {
        $logger ??= new NullLogger();
        $relayLists = $this->createMock(UserRelayListService::class);
        $relayLists->method('getRelaysForPublishing')->with($this->owner())
            ->willReturn(['ws://local.example', 'wss://author.example']);
        $relaySets = $this->createMock(RelaySetFactory::class);
        $relaySets->method('fromUrls')->willReturnCallback(static fn (array $urls): RelaySet => new RelaySet(
            array_map(static fn (string $url): RelayEndpoint => new RelayEndpoint($url), $urls),
        ));
        $pool = $this->createMock(RelayPoolInterface::class);
        $pool->method('isGatewayEnabled')->willReturn($gateway);
        $pool->method('executeRequest')->willReturnCallback(function (RelayQueryRequest $request) use ($remote, $failure): array {
            $this->requests[] = $request;
            if ($failure !== null) {
                throw $failure;
            }

            return ['wss://author.example' => new RelayQueryResult('wss://author.example', $remote, true)];
        });
        $events = $this->createMock(EventRepository::class);
        $events->method('findLatestBySignedCoordinate')->with(30045, $this->owner(), self::NAME)
            ->willReturnCallback(fn (): ?Event => $this->local);
        $project ??= function (object $raw): void {
            $this->local = $this->entity(CoreEvent::fromArray((array) $raw));
        };
        $projector = $this->createMock(GenericEventProjector::class);
        $projector->method('projectEventFromNostrEvent')->willReturnCallback(function (object $raw) use ($project): Event {
            $this->projected[] = $raw;
            $project($raw);

            return new Event();
        });

        return new BookshelfRemoteRevision(
            $relayLists, $relaySets, new NostrRequestExecutor($pool, $relaySets, $logger), $pool,
            new NostrEventVerifier($this->signer()), $events, $projector, $logger,
        );
    }

    /** @param list<list<string>> $tags */
    private function signed(
        int $createdAt,
        array $tags = [],
        string $key = self::OWNER_KEY,
        string $name = self::NAME,
        int $kind = 30045,
    ): CoreEvent {
        return $this->signer()->signWithPrivateKey($kind, [['d', $name], ...$tags], '', $key, $createdAt);
    }

    private function owner(): string
    {
        return $this->signed(1)->getPubkey()->toHex();
    }

    private function signer(): NostrSigner
    {
        return new NostrSigner(Secp256k1SignatureAdapter::create());
    }

    private function entity(CoreEvent $event): Event
    {
        $entity = new Event();
        $entity->setId($event->getId()->toHex());
        $entity->setCreatedAt($event->toArray()['created_at']);

        return $entity;
    }
}
