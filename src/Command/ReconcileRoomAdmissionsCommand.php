<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\RoomAdmissionRepository;
use App\Service\Commerce\AdmissionCheckout;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:reconcile-room-admissions', description: 'Check merchant wallets for room admission settlements')]
final class ReconcileRoomAdmissionsCommand extends Command
{
    public function __construct(private readonly RoomAdmissionRepository $admissions, private readonly AdmissionCheckout $checkout, private readonly EntityManagerInterface $em, private readonly LoggerInterface $logger) { parent::__construct(); }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $count = 0;
        $failures = 0;
        foreach ($this->admissions->findReconciliationCandidates(100) as $admission) {
            try {
                $this->checkout->reconcile($admission);
                ++$count;
            } catch (\Throwable $e) {
                ++$failures;
                $this->logger->warning('Admission reconciliation failed', ['exception_class' => $e::class]);
                if (!$this->em->isOpen()) { break; }
                $admission->recordReconciliation(new \DateTimeImmutable());
                $this->em->flush();
            }
        }
        (new SymfonyStyle($input, $output))->note(sprintf('Checked %d admissions; %d failed.', $count, $failures));
        return $failures === 0 ? Command::SUCCESS : Command::FAILURE;
    }
}
