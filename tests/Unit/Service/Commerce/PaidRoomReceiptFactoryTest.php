<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Commerce;

use App\Entity\PaidRoom;
use App\Entity\RoomAdmission;
use App\Service\Commerce\PaidRoomReceiptFactory;
use App\Service\Nostr\NostrSigner;
use Innis\Nostr\Core\Domain\Entity\Event;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PrivateKey;
use Innis\Nostr\Core\Infrastructure\Adapter\GiftWrapAdapter;
use Innis\Nostr\Core\Infrastructure\Adapter\Nip44EncryptionAdapter;
use Innis\Nostr\Core\Infrastructure\Adapter\Secp256k1EcdhAdapter;
use Innis\Nostr\Core\Infrastructure\Adapter\Secp256k1SignatureAdapter;
use PHPUnit\Framework\TestCase;

final class PaidRoomReceiptFactoryTest extends TestCase
{
    public function testReceiptIsSignedAndOnlyAccessibleInsideRecipientGiftWrap(): void
    {
        $signatures = Secp256k1SignatureAdapter::create();
        $buyerKey = PrivateKey::fromHex(str_repeat('0', 63) . '2');
        self::assertNotNull($buyerKey);
        $buyer = $signatures->derivePublicKey($buyerKey)->toHex();
        $owner = str_repeat('a', 64);
        $room = new PaidRoom($owner, '30402:' . $owner . ':salon', 'cordn1secret', 5000, 'Manual approval');
        $admission = new RoomAdmission($room, $buyer, 5000, 'encrypted-wallet');
        (new \ReflectionProperty(RoomAdmission::class, 'id'))->setValue($admission, 42);
        $admission->attachInvoice('lnbc-invoice', str_repeat('c', 64), new \DateTimeImmutable('+1 hour'));
        $admission->markSettled(new \DateTimeImmutable('2027-01-01T10:00:00Z'));
        $factory = new PaidRoomReceiptFactory(new NostrSigner($signatures), $signatures, str_repeat('0', 63) . '1');
        $wrapper = $factory->create($admission);

        self::assertSame(1059, $wrapper->getKind()->toInt());
        self::assertStringNotContainsString('cordn1secret', $wrapper->toJson());
        self::assertStringNotContainsString('paid-room-receipt', $wrapper->toJson());
        $giftWrap = new GiftWrapAdapter(new Nip44EncryptionAdapter(), $signatures, Secp256k1EcdhAdapter::create());
        $rumour = $giftWrap->unwrap($wrapper, $buyerKey);
        $signed = Event::fromArray(json_decode((string) $rumour->getContent(), true, 32, JSON_THROW_ON_ERROR));
        self::assertTrue($signed->verify($signatures));
        $receipt = json_decode((string) $signed->getContent(), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame(42, $receipt['admission_id']);
        self::assertSame($buyer, $receipt['buyer_pubkey']);
        self::assertSame(5000, $receipt['price_sats']);
        self::assertArrayNotHasKey('group_reference', $receipt);
        $buyerKey->zero();
    }
}
