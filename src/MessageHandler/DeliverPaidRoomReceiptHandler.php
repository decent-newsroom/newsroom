<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\DeliverPaidRoomReceiptMessage;
use App\Service\Commerce\PaidRoomReceiptDelivery;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class DeliverPaidRoomReceiptHandler
{
    public function __construct(private PaidRoomReceiptDelivery $delivery) {}
    public function __invoke(DeliverPaidRoomReceiptMessage $message): void
    {
        $this->delivery->deliver($message->admissionId);
    }
}
