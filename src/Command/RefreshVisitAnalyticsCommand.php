<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Admin\AdminDashboardService;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'admin:analytics:refresh', description: 'Refresh the cached visitor analytics overview')]
final class RefreshVisitAnalyticsCommand extends Command
{
    public function __construct(
        private readonly AdminDashboardService $analytics,
        private readonly Connection $connection,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        // A manual refresh and cron may run in different containers.
        if (!$this->connection->fetchOne("SELECT pg_try_advisory_lock(hashtext('admin:analytics:refresh'))")) {
            $io->note('Visitor analytics refresh is already running.');

            return Command::SUCCESS;
        }

        try {
            $this->analytics->refreshVisitStats();
            $io->success('Visitor analytics refreshed.');
        } finally {
            $this->connection->fetchOne("SELECT pg_advisory_unlock(hashtext('admin:analytics:refresh'))");
        }

        return Command::SUCCESS;
    }
}
