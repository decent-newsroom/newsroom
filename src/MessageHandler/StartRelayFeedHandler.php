<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\StartRelayFeedMessage;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class StartRelayFeedHandler
{
    public function __construct(private readonly LoggerInterface $logger) {}

    public function __invoke(StartRelayFeedMessage $message): void
    {
        $this->logger->info('Discarded a queued job for the retired relay feed.');
    }
}
