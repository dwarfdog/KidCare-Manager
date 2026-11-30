<?php

namespace App\Command;

use App\Repository\UserRepository;
use App\Service\BankDashboardSynchronizer;
use App\Service\InternalNotificationGenerator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Tache quotidienne du module Bank. A planifier une fois par jour (voir docs/commands.md).
 */
#[AsCommand(name: 'app:bank:generate', description: 'Génère les occurrences des récurrences et les échéances de prêt, et passe en réelles les opérations dues.')]
final class BankGenerateCommand extends Command
{
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly BankDashboardSynchronizer $synchronizer,
        private readonly InternalNotificationGenerator $notifications,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $generated = 0;
        $realized = 0;
        $installments = 0;
        $alerts = 0;
        foreach ($this->userRepository->findAll() as $user) {
            $summary = $this->synchronizer->synchronize($user);
            $generated += $summary['generated'];
            $realized += $summary['realized'];
            $installments += $summary['loans']['created'];
            $alerts += $this->notifications->generateBankAlertsFor($user);
        }

        $output->writeln(sprintf('Bank : %d occurrence(s) générée(s), %d échéance(s) de prêt créée(s), %d opération(s) passée(s) en réelle(s), %d alerte(s) « à vérifier ».', $generated, $installments, $realized, $alerts));

        return Command::SUCCESS;
    }
}
