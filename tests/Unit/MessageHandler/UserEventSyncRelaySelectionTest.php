<?php

declare(strict_types=1);

namespace App\Tests\Unit\MessageHandler;

use App\Message\SyncUserEventsMessage;
use App\Message\UpdateRelayListMessage;
use App\MessageHandler\SyncUserEventsHandler;
use App\MessageHandler\UpdateRelayListHandler;
use App\Service\Nostr\NostrRelayPool;
use App\Service\Nostr\RelayGatewayClient;
use App\Service\Nostr\RelayQueryRequest;
use App\Service\Nostr\RelayRegistry;
use App\Service\Nostr\UserRelayListService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class UserEventSyncRelaySelectionTest extends TestCase
{
    /** @dataProvider syncModes */
    public function testDispatchUsesWriteRelays(bool $fullSync): void
    {
        $pubkey = str_repeat('a', 64);
        $writeRelays = ['wss://write.example', 'wss://shared.example'];
        $service = $this->createMock(UserRelayListService::class);
        $service->expects(self::once())->method('revalidate')->with($pubkey);
        $service->method('getRelayList')->with($pubkey)->willReturn([
            'read' => ['wss://read.example', 'wss://shared.example'],
            'write' => $writeRelays,
            'all' => ['wss://read.example', ...$writeRelays],
            'created_at' => null,
        ]);
        $before = time();
        $dispatched = null;
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')
            ->willReturnCallback(static function (object $message) use (&$dispatched): Envelope {
                $dispatched = $message;
                return new Envelope($message);
            });

        $handler = new UpdateRelayListHandler($service, $this->createMock(RelayRegistry::class), $bus, $this->createMock(LoggerInterface::class));
        $handler(new UpdateRelayListMessage($pubkey, $fullSync));
        self::assertInstanceOf(SyncUserEventsMessage::class, $dispatched);
        self::assertSame($pubkey, $dispatched->pubkeyHex);
        self::assertSame($writeRelays, $dispatched->relayUrls);
        if ($fullSync) {
            self::assertSame(0, $dispatched->since);
        } else {
            self::assertGreaterThanOrEqual($before - 86400, $dispatched->since);
            self::assertLessThanOrEqual(time() - 86400, $dispatched->since);
        }
    }

    public static function syncModes(): array
    {
        return ['login' => [false], 'manual' => [true]];
    }

    public function testEmptyListFallsBackToAuthorContentRelays(): void
    {
        $pubkey = str_repeat('b', 64);
        $relays = ['wss://author.example'];
        $service = $this->createMock(UserRelayListService::class);
        $service->expects(self::once())->method('getRelaysForAuthorContent')->with($pubkey)->willReturn($relays);
        $service->expects(self::never())->method('getRelaysForFetching');
        $pool = $this->createMock(NostrRelayPool::class);
        $pool->expects(self::once())->method('executeRequest')
            ->with(self::callback(static function (RelayQueryRequest $request) use ($pubkey, $relays): bool {
                self::assertSame($relays, $request->getRelaySet()->getUrls());
                self::assertSame([$pubkey], $request->getFilters()[0]['authors']);
                return true;
            }))->willReturn([]);
        $handler = new SyncUserEventsHandler(
            $this->createMock(RelayGatewayClient::class), $pool,
            $this->createMock(RelayRegistry::class), $service,
            $this->createMock(MessageBusInterface::class), $this->createMock(LoggerInterface::class),
        );
        $handler(new SyncUserEventsMessage($pubkey, []));
    }
}
