<?php

declare(strict_types=1);

namespace App\Tests\Unit\Twig\Components\Molecules;

use App\Dto\UserMetadata;
use App\Service\Cache\RedisCacheService;
use App\Twig\Components\Molecules\UserFromNpub;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;
use PHPUnit\Framework\TestCase;

class UserFromNpubTest extends TestCase
{
    private const PUBKEY = 'aa9047325603dacd4f8142093567973566de3b1e20a89557b728c3be4c6a844b';

    private function npub(): string
    {
        return PublicKey::fromHex(self::PUBKEY)?->toBech32()
            ?? throw new \LogicException('The fixture pubkey must be valid.');
    }

    /** @dataProvider legacyRefreshOptions */
    public function testRenderUsesOnlyLocalMetadata(?string $relayHint, bool $refreshOnMiss): void
    {
        $cache = $this->createMock(RedisCacheService::class);
        $cache->expects($this->once())
            ->method('getMetadata')
            ->with(self::PUBKEY, false)
            ->willReturn(UserMetadata::createDefault(self::PUBKEY));

        $component = new UserFromNpub($cache);
        $component->mount($this->npub(), relayHint: $relayHint, refreshOnMiss: $refreshOnMiss);
        self::assertSame($this->npub(), $component->npub);
        self::assertNotNull($component->user);
    }

    public static function legacyRefreshOptions(): iterable
    {
        yield 'default behavior' => [null, true];
        yield 'valid hint and refresh' => ['wss://relay.example', true];
        yield 'invalid hint and refresh' => ['https://relay.example', true];
        yield 'valid hint without refresh' => ['wss://relay.example', false];
    }

    public function testProvidedMetadataDoesNotFetchOrDispatch(): void
    {
        $cache = $this->createMock(RedisCacheService::class);
        $cache->expects(self::never())->method('getMetadata');
        $metadata = (object) ['display_name' => 'Jane'];

        $component = new UserFromNpub($cache);
        $component->mount($this->npub(), $metadata, 'wss://relay.example', true);

        self::assertSame($metadata, $component->user);
        self::assertSame($this->npub(), $component->npub);
    }

    public function testRejectsNprofileIdentifiers(): void
    {
        $component = new UserFromNpub(
            $this->createMock(RedisCacheService::class),
        );

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('UserFromNpub expects npub or hex pubkey');

        $component->mount('nprofile1qqsp8j8tj');
    }

    /** @dataProvider suppliedMetadata */
    public function testLocalOnlySuppressesHintAndMissRefresh(bool $supplied): void
    {
        $cache = $this->createMock(RedisCacheService::class);
        if ($supplied) {
            $cache->expects(self::never())->method('getMetadata');
        } else {
            $cache->expects(self::once())->method('getMetadata')
                ->with(self::PUBKEY, false)
                ->willReturn(UserMetadata::createDefault(self::PUBKEY));
        }
        $component = new UserFromNpub($cache);
        $component->mount($this->npub(), $supplied ? (object) ['name' => 'Jane'] : null,
            'wss://relay.example', false);

        self::assertNotNull($component->user);
    }

    public static function suppliedMetadata(): iterable
    {
        yield 'cache miss' => [false];
        yield 'provided metadata' => [true];
    }
}
