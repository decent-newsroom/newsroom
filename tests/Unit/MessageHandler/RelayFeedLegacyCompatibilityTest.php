<?php

declare(strict_types=1);

namespace App\Tests\Unit\MessageHandler;

use App\Message\StartRelayFeedMessage;
use App\MessageHandler\StartRelayFeedHandler;
use App\Service\Nostr\RelayFeedBufferService;
use App\Service\Nostr\RelayRegistry;
use DecentNewsroom\NostrClientBundle\Contract\NostrClientFactoryInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class RelayFeedLegacyCompatibilityTest extends TestCase
{
    /** @dataProvider activeCases */
    public function testPreviouslySerializedTokenlessMessageRetainsActiveFlagBehavior(bool $active): void
    {
        $class = StartRelayFeedMessage::class;
        $message = unserialize(sprintf(
            'O:%d:"%s":2:{%s%s%s%s}',
            strlen($class), $class,
            serialize('relayUrl'), serialize('wss://relay.example'),
            serialize('relayKey'), serialize('0123456789abcdef'),
        ));
        $buffer = $this->createMock(RelayFeedBufferService::class);
        $buffer->method('isActive')->with($message->relayKey)->willReturn($active);
        $factory = $this->createMock(NostrClientFactoryInterface::class);
        // A synthetic creation failure avoids real relay I/O or a 270-second
        // window while proving active legacy messages reach the relay path.
        $factory->expects($active ? self::once() : self::never())->method('create')
            ->willThrowException(new \RuntimeException('Synthetic relay failure'));
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($active ? self::once() : self::never())->method('dispatch')
            ->with(self::identicalTo($message))->willReturn(new Envelope($message));
        $handler = new StartRelayFeedHandler(
            $buffer, $this->createMock(HubInterface::class), $bus,
            new RelayRegistry(new NullLogger()), new NullLogger(), $factory,
        );

        $handler($message);
    }

    public static function activeCases(): iterable
    {
        yield 'Essayist active legacy producer connects and requeues' => [true];
        yield 'expired legacy producer does not connect or requeue' => [false];
    }

    public function testLegacyActiveFlagIsStillWrittenAndRead(): void
    {
        $redis = $this->createMock(\Redis::class);
        $redis->expects(self::once())->method('setex')
            ->with('relay_feed:active:0123456789abcdef', RelayFeedBufferService::ACTIVE_TTL, '1')
            ->willReturn(true);
        $redis->expects(self::once())->method('exists')
            ->with('relay_feed:active:0123456789abcdef')->willReturn(1);
        $buffer = new RelayFeedBufferService($redis);

        $buffer->markActive('0123456789abcdef');
        self::assertTrue($buffer->isActive('0123456789abcdef'));
    }
}
