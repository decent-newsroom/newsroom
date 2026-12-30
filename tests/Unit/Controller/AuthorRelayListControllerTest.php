<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\Api\AuthorRelayListController;
use App\Entity\Event;
use App\Repository\EventRepository;
use App\Service\Nostr\NostrEventVerifier;
use App\Service\Nostr\NostrSigner;
use App\Service\Nostr\UserRelayListService;
use PHPUnit\Framework\TestCase;

final class AuthorRelayListControllerTest extends TestCase
{
    /** @dataProvider lists */
    public function testReturnsOnlyStoredWriteRelays(?array $list, ?array $expected): void
    {
        $author = str_repeat('a', 64);
        $service = $this->createMock(UserRelayListService::class);
        $service->expects(self::once())->method('getStoredRelayListForDisplay')->with($author)->willReturn($list);
        $service->expects(self::never())->method('getRelayListForDisplay');
        $response = (new AuthorRelayListController())($author, $service, $this->createStub(EventRepository::class),
            new NostrEventVerifier($this->createStub(NostrSigner::class)));
        self::assertSame(['relays' => $expected], json_decode((string) $response->getContent(), true));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    /** @dataProvider signatureCases */
    public function testChecksLocallyStoredSignedRelayEvents(bool $valid, ?array $expected): void
    {
        $author = str_repeat('a', 64);
        $event = new Event();
        $event->setId(str_repeat('b', 64));
        $event->setPubkey($author);
        $event->setKind(10002);
        $event->setCreatedAt(20);
        $event->setContent('');
        $event->setSig(str_repeat('c', 128));
        $event->setTags([
                ['r', 'wss://read.example.org', 'read'], ['r', 'wss://write.example.org', 'write'],
                ['r', 'wss://both.example.org'], ['r', 'wss://unknown.example.org', 'other'],
            ]);
        $events = $this->createMock(EventRepository::class);
        $events->expects(self::once())->method('findLatestByPubkeyAndKind')->with($author, 10002)->willReturn($event);
        $signer = $this->createMock(NostrSigner::class);
        $signer->expects(self::once())->method('verify')->willReturn($valid);
        $response = (new AuthorRelayListController())($author, $this->createStub(UserRelayListService::class),
            $events, new NostrEventVerifier($signer));
        self::assertSame(['relays' => $expected], json_decode((string) $response->getContent(), true));
    }

    public static function signatureCases(): iterable
    {
        yield 'verified' => [true, ['wss://write.example.org', 'wss://both.example.org']];
        yield 'invalid' => [false, null];
    }

    public static function lists(): iterable
    {
        yield 'missing' => [null, null];
        yield 'stored' => [['read' => ['wss://read.example.org'], 'write' => ['wss://write.example.org'], 'all' => [], 'created_at' => 1], ['wss://write.example.org']];
        yield 'no write relays' => [['read' => [], 'write' => [], 'all' => [], 'created_at' => 1], []];
    }
}
