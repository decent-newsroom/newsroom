<?php

declare(strict_types=1);

namespace App\Service\Commerce;

use App\Entity\RoomAdmission;
use App\Service\Nostr\NostrSigner;
use Innis\Nostr\Core\Domain\Entity\Event;
use Innis\Nostr\Core\Domain\Service\SignatureServiceInterface;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PrivateKey;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;
use Innis\Nostr\Core\Infrastructure\Adapter\GiftWrapAdapter;
use Innis\Nostr\Core\Infrastructure\Adapter\Nip44EncryptionAdapter;
use Innis\Nostr\Core\Infrastructure\Adapter\Secp256k1EcdhAdapter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Makes a signed receipt inside a private NIP-17/NIP-59 message. */
final readonly class PaidRoomReceiptFactory
{
    public function __construct(
        private NostrSigner $signer,
        private SignatureServiceInterface $signatures,
        #[Autowire('%env(default::APP_PAID_ROOM_RECEIPT_SIGNING_KEY)%')]
        private ?string $receiptSigningKey,
    ) {}

    public function isConfigured(): bool
    {
        return $this->receiptSigningKey !== null && $this->receiptSigningKey !== '';
    }

    public function create(RoomAdmission $admission): Event
    {
        if ($admission->getId() === null || $admission->getSettledAt() === null || $admission->getPaymentHash() === null || $this->receiptSigningKey === null || $this->receiptSigningKey === '') {
            throw new \RuntimeException('Receipt signing identity or settled admission is unavailable.');
        }
        $key = str_starts_with(strtolower($this->receiptSigningKey), 'nsec')
            ? PrivateKey::fromBech32(strtolower($this->receiptSigningKey))
            : PrivateKey::fromHex(strtolower($this->receiptSigningKey));
        $recipient = PublicKey::fromHex($admission->getBuyerPubkey());
        if ($key === null || $recipient === null) {
            throw new \RuntimeException('Invalid receipt signing identity or recipient.');
        }
        try {
            $content = json_encode([
                'type' => 'paid-room-receipt/v1',
                'admission_id' => $admission->getId(),
                'listing_coordinate' => $admission->getRoom()->getListingCoordinate(),
                'buyer_pubkey' => $admission->getBuyerPubkey(),
                'price_sats' => $admission->getPriceSats(),
                'payment_hash' => $admission->getPaymentHash(),
                'settled_at' => $admission->getSettledAt()->getTimestamp(),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $signedReceipt = $this->signer->signWithPrivateKey(14, [['p', $admission->getBuyerPubkey()]], $content, $this->receiptSigningKey);
            $rumour = Event::fromArray([
                'pubkey' => $signedReceipt->getPubkey()->toHex(),
                'created_at' => time(),
                'kind' => 14,
                'tags' => [['p', $admission->getBuyerPubkey()]],
                'content' => $signedReceipt->toJson(),
            ]);
            return (new GiftWrapAdapter(new Nip44EncryptionAdapter(), $this->signatures, Secp256k1EcdhAdapter::create()))
                ->wrapForRecipient($rumour, $key, $recipient);
        } finally {
            $key->zero();
        }
    }
}
