<?php

namespace App\Service;

use App\Entity\User;
use App\Repository\BankGoalRepository;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CourseQueue;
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
 *
 * Elle ecrit sous le verrou des ecritures de tickets du compte: une operation prevue qu'un ticket est en train de
 * rattacher n'est ni retiree ni modifiee au meme moment. Verrou reste pris: rien n'est fait, l'appel suivant le fera.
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
        private readonly CourseQueue $queue,
    ) {
    }

    /** @return array{generated: int, realized: int, discarded: int, anticipated: array{created: int, removed: int}, loans: array{created: int, updated: int, removed: int}, skipped: bool} skipped: rien n'a ete fait, le verrou etait pris */
    public function synchronize(User $user): array
    {
        $summary = ['generated' => 0, 'realized' => 0, 'discarded' => 0, 'anticipated' => ['created' => 0, 'removed' => 0], 'loans' => ['created' => 0, 'updated' => 0, 'removed' => 0], 'skipped' => false];
        $lock = $this->queue->receiptsWriteLock($user);
        if (!CourseQueue::waitFor($lock, 10.0)) {
            $this->logger->notice('Bank: synchronisation remise au prochain appel, un ticket ou une operation est en cours d\'enregistrement.');

            return ['skipped' => true] + $summary;
        }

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
        } finally {
            $lock->release();
        }

        return $summary;
    }
}
