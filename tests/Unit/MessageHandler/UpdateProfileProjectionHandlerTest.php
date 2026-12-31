<?php

declare(strict_types=1);

namespace App\Tests\Unit\MessageHandler;

use App\MessageHandler\UpdateProfileProjectionHandler;
use App\Entity\User;
use App\Repository\EventRepository;
use App\Repository\UserEntityRepository;
use App\Service\GenericEventProjector;
use App\Service\Nostr\NostrClient;
use App\Service\Nostr\UserRelayListService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;

class UpdateProfileProjectionHandlerTest extends TestCase
{
    public function testMissingLocalMetadataFetchesFromRelayHints(): void
    {
        $pubkey = str_repeat('a', 64);
        $hints = ['wss://relay.example'];
        $client = $this->createMock(NostrClient::class);
        $client->expects(self::once())
            ->method('getPubkeyMetadata')
            ->with($pubkey, $hints)
            ->willThrowException(new \RuntimeException('No metadata'));

        $events = $this->createMock(EventRepository::class);
        $events->expects(self::once())->method('findLatestByPubkeyAndKind')->with($pubkey, 0)->willReturn(null);
        $handler = new UpdateProfileProjectionHandler(
            $client,
            $this->createMock(CacheItemPoolInterface::class),
            $this->createMock(UserEntityRepository::class),
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(LoggerInterface::class),
            $this->createMock(UserRelayListService::class),
            $this->createMock(GenericEventProjector::class),
            $events,
        );

        $method = new \ReflectionMethod($handler, 'updateMetadataFacet');
        self::assertFalse($method->invoke($handler, new User(), $pubkey, $hints));
    }

    public function testRecentlyMissedMetadataCanBeRetried(): void
    {
        $pubkey = str_repeat('a', 64);
        $client = $this->createMock(NostrClient::class);
        $client->expects(self::once())->method('getPubkeyMetadata')->willThrowException(new \RuntimeException('Not found'));
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::once())->method('findLatestByPubkeyAndKind')->willReturn(null);
        $handler = new UpdateProfileProjectionHandler(
            $client, $this->createMock(CacheItemPoolInterface::class), $this->createMock(UserEntityRepository::class),
            $this->createMock(EntityManagerInterface::class), $this->createMock(LoggerInterface::class),
            $this->createMock(UserRelayListService::class), $this->createMock(GenericEventProjector::class), $events,
        );
        $user = new User();
        $user->setNpub((new \App\Service\Nostr\NostrKeyService())->convertPublicKeyToBech32($pubkey));
        $user->setLastMetadataRefresh(new \DateTimeImmutable());
        self::assertFalse((new \ReflectionMethod($handler, 'updateMetadataFacet'))->invoke($handler, $user, $pubkey, []));
    }

    public function testParseUserMetadataCollectsAllWebsiteTags(): void
    {
        $handler = new UpdateProfileProjectionHandler(
            $this->createMock(NostrClient::class),
            $this->createMock(CacheItemPoolInterface::class),
            $this->createMock(UserEntityRepository::class),
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(LoggerInterface::class),
            $this->createMock(UserRelayListService::class),
            $this->createMock(GenericEventProjector::class),
            $this->createMock(EventRepository::class),
        );

        $rawEvent = new \stdClass();
        $rawEvent->content = json_encode(['name' => 'Alice']);
        $rawEvent->tags = [
            ['website', 'https://example.com'],
            ['website', 'https://blog.example.com'],
            ['website', 'https://example.com'],
        ];

        $method = new \ReflectionMethod($handler, 'parseUserMetadata');

        $metadata = $method->invoke($handler, $rawEvent, str_repeat('a', 64));

        $this->assertSame(['https://example.com', 'https://blog.example.com'], $metadata->website);
    }
}
