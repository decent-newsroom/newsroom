<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Reader\PublicationIndexStream;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:cache-home-publications', description: 'Prepare publication candidates for the home stream')]
final class CacheHomePublicationsCommand extends Command
{
    public function __construct(private readonly PublicationIndexStream $publications)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $count = $this->publications->warm();
        (new SymfonyStyle($input, $output))->success(sprintf('Cached %d publication candidates.', $count));

        return Command::SUCCESS;
    }
}
