<?php

namespace App\Command;

use App\Repository\UserRepository;
use App\Service\BankDashboardSynchronizer;
use App\Service\Course\CourseCategorySeeder;
use App\Service\FrenchCount;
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
        private readonly CourseCategorySeeder $courseCategories,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $generated = 0;
        $realized = 0;
        $installments = 0;
        $alerts = 0;
        $pending = [];
        $skipped = 0;
        foreach ($this->userRepository->findAll() as $user) {
            $summary = $this->synchronizer->synchronize($user);
            $skipped += (int) $summary['skipped'];
            $generated += $summary['generated'];
            $realized += $summary['realized'];
            $installments += $summary['loans']['created'];
            $alerts += $this->notifications->generateBankAlertsFor($user);
            $pending = [...$pending, ...$this->courseCategories->pendingNotices($user)];
        }

        $output->writeln(sprintf('Bank : %d occurrence(s) générée(s), %d échéance(s) de prêt créée(s), %d opération(s) passée(s) en réelle(s), %d alerte(s) « à vérifier ».', $generated, $installments, $realized, $alerts));
        if ($skipped > 0) {
            $output->writeln(FrenchCount::format('%d compte(s) utilisateur non traité(s) : une autre écriture de {ses|leurs} opérations était en cours. Relancez la commande, ou attendez son prochain passage.', $skipped));
        }
        foreach ($pending as $notice) {
            $output->writeln($notice);
        }

        return Command::SUCCESS;
    }
}
