<?php

namespace App\Service;

use App\Entity\User;
use App\Repository\BankGoalRepository;
use App\Service\Course\CourseCategorySeeder;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;

/**
 * Met le module Bank a jour: occurrences des recurrences, passage en "reelle" des operations
 * dues, reservations des charges anticipees, echeanciers des prets, statut des objectifs.
 *
 * La tache quotidienne (app:bank:generate) est le declencheur normal. L'ouverture du tableau de bord
 * l'appelle aussi, en secours: quand tout est a jour, l'appel ne fait que lire.
 */
final class BankDashboardSynchronizer
{
    public function __construct(
        private readonly BankCategorySeeder $categorySeeder,
        private readonly CourseCategorySeeder $courseCategorySeeder,
        private readonly BankRecurringTransactionGenerator $recurringGenerator,
        private readonly BankLoanScheduleGenerator $loanScheduleGenerator,
        private readonly BankTransactionManager $transactionManager,
        private readonly BankAnticipatedChargeManager $anticipatedManager,
        private readonly BankGoalRepository $goalRepository,
        private readonly BankGoalCalculator $goalCalculator,
        private readonly EntityManagerInterface $entityManager,
        private readonly ManagerRegistry $registry,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** @return array{generated: int, realized: int, discarded: int, anticipated: array{created: int, removed: int}, loans: array{created: int, updated: int, removed: int}} */
    public function synchronize(User $user): array
    {
        $summary = ['generated' => 0, 'realized' => 0, 'discarded' => 0, 'anticipated' => ['created' => 0, 'removed' => 0], 'loans' => ['created' => 0, 'updated' => 0, 'removed' => 0]];

        try {
            $this->categorySeeder->ensureForUser($user);
            // Les categories Courses par defaut sont rattachees a la categorie Bank "Alimentation":
            // doit toujours s'executer apres le seeding des categories Bank ci-dessus.
            $this->courseCategorySeeder->ensureForUser($user);

            $summary['generated'] = $this->recurringGenerator->generateForUser($user);
            $summary['discarded'] = $this->transactionManager->discardOrphanedPlanned($user);
            $summary['realized'] = $this->transactionManager->realizeDuePlanned($user);
            $this->entityManager->flush();
            // Charges anticipees: apres les occurrences du salaire, qui bornent leurs periodes.
            $summary['anticipated'] = $this->anticipatedManager->synchronize($user);

            // Les echeanciers se calculent sur des echeances a jour: apres le passage en "reelle".
            $summary['loans'] = $this->loanScheduleGenerator->synchronizeForUser($user);
            $this->goalCalculator->syncStatuses($this->goalRepository->findActiveForUser($user));
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException $exception) {
            // Deux synchronisations simultanees: l'autre a deja cree l'occurrence, il n'y a rien a refaire.
            $this->logger->notice('Bank: synchronisation concurrente ignoree.', ['exception' => $exception->getMessage()]);
            $this->registry->resetManager();
        }

        return $summary;
    }
}
