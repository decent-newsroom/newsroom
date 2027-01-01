<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Commerce;

use App\Service\Commerce\PaidRoomListingBuilder;
use PHPUnit\Framework\TestCase;

final class PaidRoomListingBuilderTest extends TestCase
{
    public function testBuildsThePublicListingWithoutPrivateRoomData(): void
    {
        $draft = (new PaidRoomListingBuilder())->build('sunday-literary-salon', 'The Sunday Literary Salon', 'Admission to our private literary salon.', 5000, 'https://decentnewsroom.com/checkout/abc123');

        self::assertSame(30402, $draft['kind']);
        self::assertSame('Admission to our private literary salon.', $draft['content']);
        self::assertSame([
            ['d', 'sunday-literary-salon'], ['title', 'The Sunday Literary Salon'],
            ['price', '0.00005', 'BTC'], ['t', 'bookclub'], ['t', 'cordn'],
            ['status', 'active'], ['checkout', 'https://decentnewsroom.com/checkout/abc123'],
        ], $draft['tags']);
    }

    /** @dataProvider prices */
    public function testPricesUseExactIntegerConversion(int $sats, string $btc): void
    {
        $draft = (new PaidRoomListingBuilder())->build('room', 'Room', '', $sats, 'https://example.com/checkout/1');
        self::assertContains(['price', $btc, 'BTC'], $draft['tags']);
    }

    public function testFreeListingPublishesTheReferenceAndZeroBtcPrice(): void
    {
        $draft = (new PaidRoomListingBuilder())->build('free-room', 'Free room', '', 0, 'https://example.com/api/rooms/1/cordn', 'cordn1example');
        self::assertContains(['price', '0', 'BTC'], $draft['tags']);
        self::assertContains(['cordn', 'cordn1example'], $draft['tags']);
    }

    public function testPaidListingRejectsAPublicReference(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new PaidRoomListingBuilder())->build('room', 'Room', '', 1, 'https://example.com/api/admissions?room=1', 'cordn1private');
    }

    public function testFreeListingRejectsWalletCredentialsAsReference(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new PaidRoomListingBuilder())->build('room', 'Room', '', 0, 'https://example.com/api/rooms/1/cordn', 'nostr+walletconnect://secret');
    }

    public static function prices(): array
    {
        return [[1, '0.00000001'], [100_000_000, '1'], [100_000_001, '1.00000001']];
    }

    /** @dataProvider invalidInputs */
    public function testRejectsInvalidInputs(string $id, string $title, int $sats, string $url): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new PaidRoomListingBuilder())->build($id, $title, '', $sats, $url);
    }

    public static function invalidInputs(): array
    {
        return [
            ['', 'Room', 1, 'https://example.com'], ['room', '', 1, 'https://example.com'],
            ['room', 'Room', 0, 'https://example.com'], ['room', 'Room', -1, 'https://example.com'], ['room', 'Room', 1, 'http://example.com'],
            ['room', 'Room', 1, 'https://user:pass@example.com'], ['room', 'Room', 1, 'https://example.com/#secret'],
        ];
    }
}
