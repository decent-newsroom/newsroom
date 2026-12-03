<?php

declare(strict_types=1);

namespace App\Tests\Unit\MessageHandler;

use App\Message\StartRelayFeedMessage;
use App\MessageHandler\StartRelayFeedHandler;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

final class RetiredRelayFeedMessageTest extends TestCase
{
    /** @dataProvider legacyProperties */
    public function testLegacyEnvelopeIsDecodedAndAcknowledgedWithoutRelayWork(string $properties, int $count): void
    {
        $class = StartRelayFeedMessage::class;
        $payload = sprintf('O:%d:"%s":%d:{%s}', strlen($class), $class, $count, $properties);
        $legacy = unserialize($payload, ['allowed_classes' => [$class]]);
        $serializer = new PhpSerializer();
        $envelope = $serializer->decode($serializer->encode(new Envelope($legacy)));
        self::assertInstanceOf(StartRelayFeedMessage::class, $envelope->getMessage());

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')
            ->with('Discarded a queued job for the retired relay feed.');
        $handler = new StartRelayFeedHandler($logger);
        self::assertCount(1, (new \ReflectionClass($handler))->getConstructor()->getParameters());
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([$class => [$handler]]))]);
        $handled = $bus->dispatch($envelope);
        self::assertInstanceOf(HandledStamp::class, $handled->last(HandledStamp::class));
    }

    public static function legacyProperties(): iterable
    {
        $base = serialize('relayUrl') . serialize('wss://relay.example')
            . serialize('relayKey') . serialize('0123456789abcdef');
        yield 'two-property legacy payload' => [$base, 2];
        yield 'legacy extra property' => [$base . serialize('token') . serialize('legacy'), 3];
    }
}
