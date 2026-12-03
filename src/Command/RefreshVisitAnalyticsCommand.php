<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Admin\AdminDashboardService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'admin:analytics:refresh', description: 'Refresh the cached visitor analytics overview')]
final class RefreshVisitAnalyticsCommand extends Command
{
    public function __construct(private readonly AdminDashboardService $analytics)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->analytics->refreshVisitStats();
        (new SymfonyStyle($input, $output))->success('Visitor analytics refreshed.');

        return Command::SUCCESS;
    }
}
