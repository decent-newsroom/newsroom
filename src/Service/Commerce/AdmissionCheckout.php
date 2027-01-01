<?php

declare(strict_types=1);

namespace App\Service\Commerce;

use App\Entity\PaidRoom;
use App\Entity\RoomAdmission;
use App\Repository\MerchantWalletRepository;
use App\Repository\RoomAdmissionRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/** Durable checkout coordination. NWC never transfers funds through Newsroom. */
final readonly class AdmissionCheckout
{
    public function __construct(
        private EntityManagerInterface $em,
        private MerchantWalletRepository $wallets,
        private RoomAdmissionRepository $admissions,
        private NwcClient $nwc,
        private NwcCredentialCipher $cipher,
    ) {}

    public function initiate(int $roomId, string $buyer): RoomAdmission
    {
        $created = false;
        $admission = $this->em->wrapInTransaction(function () use ($roomId, $buyer, &$created): RoomAdmission {
            $room = $this->em->find(PaidRoom::class, $roomId, LockMode::PESSIMISTIC_WRITE);
            if ($room === null || !$room->isActive()) {
                throw new \DomainException('Room is unavailable.');
            }
            if ($room->getPriceSats() === 0) {
                throw new FreeRoomException('Free rooms do not require checkout.');
            }
            foreach ($this->admissions->findPaidByBuyer($buyer) as $paid) {
                if ($paid->getRoom()->getId() === $roomId) {
                    return $paid;
                }
            }
            $existing = $this->admissions->findActiveForBuyer($room, $buyer);
            if ($existing !== null) {
                return $existing;
            }
            $wallet = $this->wallets->findByOwner($room->getOwnerPubkey());
            if ($wallet === null || $wallet->getConnectionStatus() !== 'connected') {
                throw new \DomainException('Merchant wallet is unavailable.');
            }
            $admission = new RoomAdmission($room, $buyer, $room->getPriceSats(), $wallet->getEncryptedCredentials());
            $this->em->persist($admission);
            $created = true;
            return $admission;
        });
        if (!$created) {
            return $admission;
        }

        // A lost response leaves a durable reservation rather than risking a
        // second invoice that the buyer could also pay.
        try {
            $uri = $this->cipher->decrypt($admission->getEncryptedWalletSnapshot());
        } catch (\Throwable $e) {
            $admission->markFailed();
            $this->em->flush();
            throw $e;
        }
        try {
            $invoice = $this->nwc->makeInvoice($uri, $admission->getPriceSats(), 'One-time digital admission');
        } catch (NwcRequestNotSentException $e) {
            $admission->markFailed();
            $this->em->flush();
            throw $e;
        }
        if ($invoice['amount_msats'] !== $admission->getPriceSats() * 1000 || $invoice['expires_at'] <= time()) {
            throw new \RuntimeException('Wallet returned invalid invoice details.');
        }
        $admission->attachInvoice($invoice['invoice'], strtolower($invoice['payment_hash']), new \DateTimeImmutable('@' . $invoice['expires_at']));
        $this->em->flush();
        return $admission;
    }

    public function reconcile(RoomAdmission $admission): void
    {
        $hash = $admission->getPaymentHash();
        if ($hash === null || in_array($admission->getPaymentStatus(), ['settled', 'duplicate_settled'], true)) {
            return;
        }
        $result = $this->nwc->lookupInvoice($this->cipher->decrypt($admission->getEncryptedWalletSnapshot()), $hash);
        if ($result['payment_hash'] !== $hash || $result['amount_msats'] !== $admission->getPriceSats() * 1000) {
            throw new \RuntimeException('Wallet returned mismatched invoice details.');
        }
        $this->em->wrapInTransaction(function () use ($admission, $result): void {
            $room = $this->em->find(PaidRoom::class, $admission->getRoom()->getId(), LockMode::PESSIMISTIC_WRITE);
            $this->em->refresh($admission);
            $admission->recordReconciliation(new \DateTimeImmutable());
            if ($result['state'] === 'settled') {
                $settledAt = $result['settled_at'] ?? null;
                if (!is_int($settledAt) || $settledAt <= 0 || $settledAt > time() + 60) {
                    throw new \RuntimeException('Wallet returned an invalid settlement time.');
                }
                $other = $this->admissions->findActiveForBuyer($room, $admission->getBuyerPubkey());
                $duplicate = $other !== null && $other->getId() !== $admission->getId();
                foreach ($this->admissions->findPaidByBuyer($admission->getBuyerPubkey()) as $paid) {
                    if ($paid->getRoom()->getId() === $room->getId() && $paid->getId() !== $admission->getId()) {
                        $duplicate = true;
                    }
                }
                $admission->markSettled(new \DateTimeImmutable('@' . $settledAt), $duplicate);
            } elseif ($admission->getPaymentStatus() === 'pending' && $result['state'] === 'expired') {
                $admission->markExpired();
            }
        });
    }
}
