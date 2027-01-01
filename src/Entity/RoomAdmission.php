<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\RoomAdmissionRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** One durable invoice attempt; expired attempts are retained for reconciliation. */
#[ORM\Entity(repositoryClass: RoomAdmissionRepository::class)]
#[ORM\Table(name: 'room_admission')]
#[ORM\Index(name: 'idx_room_admission_buyer', columns: ['buyer_pubkey', 'created_at'])]
#[ORM\Index(name: 'idx_room_admission_status', columns: ['payment_status'])]
#[ORM\UniqueConstraint(name: 'uniq_room_admission_active', columns: ['room_id', 'buyer_pubkey'], options: ['where' => "payment_status IN ('creating', 'pending', 'settled')"])]
class RoomAdmission
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: PaidRoom::class)]
    #[ORM\JoinColumn(name: 'room_id', nullable: false, onDelete: 'RESTRICT')]
    private PaidRoom $room;

    #[ORM\Column(length: 64)]
    private string $buyerPubkey;

    #[ORM\Column(type: Types::BIGINT)]
    private int $priceSats;

    /** Encrypted NWC connection used for this invoice, retained across wallet rotation. */
    #[ORM\Column(type: Types::TEXT)]
    private string $encryptedWalletSnapshot;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $invoice = null;

    #[ORM\Column(length: 64, nullable: true, unique: true)]
    private ?string $paymentHash = null;

    #[ORM\Column(length: 24)]
    private string $paymentStatus = 'creating';

    #[ORM\Column(length: 24)]
    private string $fulfilmentStatus = 'awaiting';

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $expiresAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $settledAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastReconciledAt = null;

    /** Encrypted NIP-59 event, persisted before publish to make retries safe. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $receiptEvent = null;

    #[ORM\Column(length: 24)]
    private string $receiptStatus = 'not_due';

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $receiptNextDispatchAt = null;

    public function __construct(PaidRoom $room, string $buyerPubkey, int $priceSats, string $encryptedWalletSnapshot)
    {
        if (!preg_match('/\A[0-9a-f]{64}\z/', $buyerPubkey) || $priceSats <= 0 || $priceSats > 2_100_000_000_000_000 || $encryptedWalletSnapshot === '') {
            throw new \InvalidArgumentException('Invalid admission.');
        }
        $this->room = $room;
        $this->buyerPubkey = $buyerPubkey;
        $this->priceSats = $priceSats;
        $this->encryptedWalletSnapshot = $encryptedWalletSnapshot;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getRoom(): PaidRoom { return $this->room; }
    public function getBuyerPubkey(): string { return $this->buyerPubkey; }
    public function getPriceSats(): int { return $this->priceSats; }
    public function getEncryptedWalletSnapshot(): string { return $this->encryptedWalletSnapshot; }
    public function getInvoice(): ?string { return $this->invoice; }
    public function getPaymentHash(): ?string { return $this->paymentHash; }
    public function getPaymentStatus(): string { return $this->paymentStatus; }
    public function getFulfilmentStatus(): string { return $this->fulfilmentStatus; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getExpiresAt(): ?\DateTimeImmutable { return $this->expiresAt; }
    public function getSettledAt(): ?\DateTimeImmutable { return $this->settledAt; }
    public function getLastReconciledAt(): ?\DateTimeImmutable { return $this->lastReconciledAt; }
    public function recordReconciliation(\DateTimeImmutable $at): void { $this->lastReconciledAt = $at; }
    public function getReceiptEvent(): ?string { return $this->receiptEvent; }
    public function getReceiptStatus(): string { return $this->receiptStatus; }

    public function prepareReceipt(string $event): void
    {
        if ($this->receiptStatus !== 'pending' || $event === '') {
            throw new \LogicException('A receipt can only be prepared for a settled admission.');
        }
        if ($this->receiptEvent !== null && $this->receiptEvent !== $event) {
            throw new \LogicException('A prepared receipt cannot be replaced.');
        }
        $this->receiptEvent = $event;
    }

    public function markReceiptSent(): void
    {
        if ($this->receiptEvent === null || !in_array($this->receiptStatus, ['pending', 'sent'], true)) {
            throw new \LogicException('No prepared receipt is available.');
        }
        $this->receiptStatus = 'sent';
    }

    public function deferReceipt(): void
    {
        if ($this->receiptStatus !== 'pending') {
            throw new \LogicException('Only a pending receipt can be deferred.');
        }
        $this->receiptStatus = 'deferred';
    }

    public function attachInvoice(string $invoice, string $paymentHash, \DateTimeImmutable $expiresAt): void
    {
        if ($this->paymentStatus !== 'creating' || $invoice === '' || !preg_match('/\A[0-9a-f]{64}\z/', $paymentHash)) {
            throw new \InvalidArgumentException('Invalid invoice or admission state.');
        }
        $this->invoice = $invoice;
        $this->paymentHash = $paymentHash;
        $this->expiresAt = $expiresAt;
        $this->paymentStatus = 'pending';
    }

    public function markExpired(): void
    {
        if ($this->paymentStatus !== 'pending') {
            throw new \LogicException('Only a pending invoice can expire.');
        }
        $this->paymentStatus = 'expired';
    }

    public function markFailed(): void
    {
        if (!in_array($this->paymentStatus, ['creating', 'pending'], true)) {
            throw new \LogicException('Only an unsettled attempt can fail.');
        }
        $this->paymentStatus = 'failed';
    }

    public function markSettled(\DateTimeImmutable $at, bool $duplicate = false): void
    {
        if (in_array($this->paymentStatus, ['settled', 'duplicate_settled'], true)) {
            return;
        }
        if ($this->invoice === null || $this->paymentHash === null || !in_array($this->paymentStatus, ['pending', 'expired', 'failed'], true)) {
            throw new \LogicException('Cannot settle an admission without an invoice.');
        }
        $this->settledAt = $at;
        $this->paymentStatus = $duplicate ? 'duplicate_settled' : 'settled';
        $this->receiptStatus = 'pending';
    }

    public function setFulfilmentStatus(string $status): void
    {
        if (!in_array($this->paymentStatus, ['settled', 'duplicate_settled'], true) || !in_array($status, ['awaiting', 'approved', 'rejected'], true)) {
            throw new \LogicException('Only paid admissions may be fulfilled.');
        }
        $this->fulfilmentStatus = $status;
    }
}
