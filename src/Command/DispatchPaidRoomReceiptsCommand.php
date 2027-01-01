<?php

declare(strict_types=1);

namespace App\Command;

use App\Message\DeliverPaidRoomReceiptMessage;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsCommand(name: 'app:dispatch-paid-room-receipts', description: 'Queue due private paid-room receipts')]
final class DispatchPaidRoomReceiptsCommand extends Command
{
    public function __construct(private readonly Connection $db, private readonly MessageBusInterface $bus, private readonly LoggerInterface $logger)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'Maximum receipts to dispatch', '100');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $limit = max(1, min(1000, (int) $input->getOption('limit')));
        // The reservation expires even if the worker crashes or Messenger
        // drops a dispatch; every retry publishes the same persisted wrapper.
        $ids = $this->db->fetchFirstColumn(<<<'SQL'
            WITH due AS (
                SELECT id FROM room_admission
                WHERE receipt_status = 'pending'
                  AND (receipt_next_dispatch_at IS NULL OR receipt_next_dispatch_at <= NOW())
                ORDER BY COALESCE(receipt_next_dispatch_at, created_at), id
                FOR UPDATE SKIP LOCKED
                LIMIT :batch_limit
            )
            UPDATE room_admission AS a SET receipt_next_dispatch_at = NOW() + INTERVAL '5 minutes'
            FROM due WHERE a.id = due.id RETURNING a.id
            SQL, ['batch_limit' => $limit], ['batch_limit' => \Doctrine\DBAL\ParameterType::INTEGER]);
        $failed = 0;
        foreach ($ids as $id) {
            try {
                $this->bus->dispatch(new DeliverPaidRoomReceiptMessage((int) $id));
            } catch (\Throwable $e) {
                ++$failed;
                $this->logger->error('Could not enqueue paid-room receipt', ['admission_id' => (int) $id, 'exception' => $e]);
            }
        }
        $output->writeln(sprintf('Reserved %d receipt(s); %d dispatch failure(s).', count($ids), $failed));
        return $failed === 0 ? Command::SUCCESS : Command::FAILURE;
    }
}
