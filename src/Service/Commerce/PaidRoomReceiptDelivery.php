<?php

declare(strict_types=1);

namespace App\Service\Commerce;

use App\Entity\RoomAdmission;
use App\Service\Nostr\NostrClient;
use App\Service\Nostr\RelayPublishResult;
use App\Service\Nostr\UserRelayListService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Innis\Nostr\Core\Domain\Entity\Event;

final readonly class PaidRoomReceiptDelivery
{
    public function __construct(
        private EntityManagerInterface $em,
        private PaidRoomReceiptFactory $factory,
        private UserRelayListService $relays,
        private NostrClient $client,
    ) {}

    public function deliver(int $admissionId): void
    {
        if (!$this->factory->isConfigured()) {
            $this->em->wrapInTransaction(function () use ($admissionId): void {
                $admission = $this->em->find(RoomAdmission::class, $admissionId, LockMode::PESSIMISTIC_WRITE);
                if ($admission !== null && $admission->getReceiptStatus() === 'pending') {
                    $admission->deferReceipt();
                }
            });
            return;
        }

        // Persist the encrypted wrapper before sending. Concurrent retries reuse
        // the same event, so relays can deduplicate it by Nostr event ID.
        $payload = $this->em->wrapInTransaction(function () use ($admissionId): ?array {
            $admission = $this->em->find(RoomAdmission::class, $admissionId, LockMode::PESSIMISTIC_WRITE);
            if ($admission === null || $admission->getReceiptStatus() !== 'pending') {
                return null;
            }
            if ($admission->getReceiptEvent() === null) {
                $admission->prepareReceipt($this->factory->create($admission)->toJson());
            }
            return ['event' => $admission->getReceiptEvent(), 'buyer' => $admission->getBuyerPubkey()];
        });
        if ($payload === null) {
            return;
        }

        $relayList = $this->relays->getRelayList($payload['buyer']);
        $readRelays = $relayList['read'];
        // A fallback list is not an authenticated recipient relay preference.
        if ($relayList['created_at'] === null || $readRelays === []) {
            throw new \RuntimeException('No recipient read relays are available.');
        }
        $event = Event::fromArray(json_decode($payload['event'], true, 32, JSON_THROW_ON_ERROR));
        // Do not add the application's local relay: receipt routing is private.
        $results = $this->client->publishEvent($event, $readRelays, ensureLocalRelay: false);
        if (!array_filter($results, RelayPublishResult::isSuccessful(...))) {
            throw new \RuntimeException('No recipient read relay accepted the receipt.');
        }

        $this->em->wrapInTransaction(function () use ($admissionId, $payload): void {
            $admission = $this->em->find(RoomAdmission::class, $admissionId, LockMode::PESSIMISTIC_WRITE);
            if ($admission !== null && $admission->getReceiptEvent() === $payload['event'] && $admission->getReceiptStatus() === 'pending') {
                $admission->markReceiptSent();
            }
        });
    }
}
