<?php

declare(strict_types=1);

namespace App\Tests\Unit\MessageHandler;

use App\Message\SyncUserEventsMessage;
use App\MessageHandler\SyncUserEventsHandler;
use App\Service\Nostr\NostrRelayPool;
use App\Service\Nostr\RelayGatewayClient;
use App\Service\Nostr\RelayRegistry;
use App\Service\Nostr\UserRelayListService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class SyncUserEventsForwardingTest extends TestCase
{
    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testGatewayResultsAreFilteredAndForwardedToTheLocalRelay(): void
    {
        class_alias(ForwardingTestRelay::class, 'swentel\\nostr\\Relay\\Relay');
        $pubkey = str_repeat('a', 64);
        $event = ['id' => str_repeat('b', 64), 'pubkey' => $pubkey, 'kind' => 3];
        $other = ['id' => str_repeat('c', 64), 'pubkey' => str_repeat('d', 64), 'kind' => 3];

        $gateway = $this->createMock(RelayGatewayClient::class);
        $gateway->method('query')->willReturn(['events' => [$event, $event, $other], 'errors' => []]);
        $registry = $this->createMock(RelayRegistry::class);
        $registry->method('getLocalRelay')->willReturn('ws://local.test');
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));

        $handler = new SyncUserEventsHandler(
            $gateway, $this->createMock(NostrRelayPool::class), $registry,
            $this->createMock(UserRelayListService::class), $bus,
            $this->createMock(LoggerInterface::class), true,
        );
        $handler(new SyncUserEventsMessage($pubkey, ['wss://remote.test']));

        self::assertSame('ws://local.test', ForwardingTestRelay::$url);
        self::assertSame([['EVENT', $event]], ForwardingTestClient::$messages);
        self::assertTrue(ForwardingTestClient::$disconnected);
    }
}

final class ForwardingTestRelay
{
    public static string $url;

    public function __construct(string $url)
    {
        self::$url = $url;
    }

    public function getClient(): ForwardingTestClient
    {
        return new ForwardingTestClient();
    }
}

final class ForwardingTestClient
{
    public static array $messages = [];
    public static bool $disconnected = false;

    public function setTimeout(int $timeout): void {}

    public function text(string $message): void
    {
        self::$messages[] = json_decode($message, true, 512, JSON_THROW_ON_ERROR);
    }

    public function disconnect(): void
    {
        self::$disconnected = true;
    }
}
