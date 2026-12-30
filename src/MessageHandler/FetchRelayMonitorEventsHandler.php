<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\FetchRelayMonitorEventsMessage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/** Drain messages queued before NIP-66 monitoring was retired. */
#[AsMessageHandler]
final class FetchRelayMonitorEventsHandler
{
    public function __invoke(FetchRelayMonitorEventsMessage $message): void
    {
    }
}
