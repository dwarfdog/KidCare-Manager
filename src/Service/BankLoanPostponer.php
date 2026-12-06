<?php

namespace App\Service;

use App\Entity\BankAccount;
use App\Entity\BankLoanPostponement;
use App\Entity\User;
use App\Repository\BankLoanPostponementRepository;
use App\Repository\BankTransactionRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Report d'une echeance de pret en fin de pret, comme le proposent les banques: l'echeance du mois est
 * retiree (rien n'est preleve), le capital ne bouge pas et le pret dure un mois de plus. Une date de fin
 * saisie recule d'un mois. Se reportent: une echeance prevue, une echeance reelle pas encore verifiee, ou
 * une echeance encore en projection; pas un prelevement de differe. Le report s'annule.
 */
final class BankLoanPostponer
{
    public function __construct(
        private readonly BankLoanCalculator $calculator,
        private readonly BankLoanScheduleGenerator $scheduleGenerator,
        private readonly BankTransactionRepository $transactionRepository,
        private readonly BankLoanPostponementRepository $postponementRepository,
        private readonly BankTransactionManager $transactionManager,
        private readonly EntityManagerInterface $entityManager,
        private readonly BankAuditLogger $auditLogger,
    ) {
    }

    /** @param string $month mois de l'echeance, au format Y-m */
    public function postpone(User $user, BankAccount $loan, string $month): BankLoanPostponement
    {
        if (!$loan->isLoan() || $loan->isArchived()) {
            throw new \InvalidArgumentException('Ce prêt est clôturé : ses échéances ne se reportent plus.');
        }
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1) {
            throw new \InvalidArgumentException('Échéance introuvable.');
        }
        foreach ($this->postponementRepository->findForLoan($loan) as $existing) {
            if ($existing->getMonth() === $month) {
                throw new \InvalidArgumentException('Cette échéance est déjà reportée en fin de prêt.');
            }
        }
        $row = $this->calculator->describe($loan);
        if ($row['status'] !== BankLoanCalculator::STATUS_ACTIVE) {
            throw new \InvalidArgumentException('Seule une échéance d\'un prêt en cours se reporte.');
        }
        $first = $row['first_capital_date'];
        if ($first instanceof \DateTimeImmutable && $month < $first->format('Y-m')) {
            throw new \InvalidArgumentException($row['deferral'] !== null
                ? 'Un prélèvement de différé ne se reporte pas : seules les échéances qui remboursent le capital se reportent.'
                : 'Ce prêt n\'a pas encore d\'échéance ce mois-là.');
        }

        // L'echeance deja enregistree pour ce mois (prevue ou reelle), sinon la projection de l'echeancier.
        $transaction = null;
        foreach ($this->transactionRepository->findInstallmentsForLoan($loan) as $installment) {
            $slot = $installment->getOccurrenceDate() ?? \DateTimeImmutable::createFromInterface($installment->getDate());
            if ($slot->format('Y-m') === $month) {
                $transaction = $installment;
                break;
            }
        }
        if ($transaction !== null) {
            // Deja comprise dans le capital constate: la reporter allongerait le pret sans rien changer au capital.
            $reference = $row['reference_date'] ?? null;
            if ($reference instanceof \DateTimeInterface && $transaction->getDate()->format('Y-m-d') <= $reference->format('Y-m-d')) {
                throw new \InvalidArgumentException(sprintf('Cette échéance est déjà comprise dans le capital constaté le %s : elle ne se reporte pas.', $reference->format('d/m/Y')));
            }
            if ($transaction->isVerified()) {
                throw new \InvalidArgumentException('Cette échéance est vérifiée : retirez d\'abord la vérification pour la reporter.');
            }
            $date = $transaction->getOccurrenceDate() ?? \DateTimeImmutable::createFromInterface($transaction->getDate())->setTime(0, 0);
            $amount = $transaction->getAbsoluteAmount();
        } else {
            $date = null;
            $amount = 0.0;
            foreach ($row['schedule'] as $item) {
                if ($item['kind'] === BankLoanCalculator::KIND_CAPITAL && $item['transaction'] === null && $item['occurrence']->format('Y-m') === $month) {
                    $date = $item['occurrence'];
                    $amount = (float) $item['payment'];
                    break;
                }
            }
            if ($date === null) {
                throw new \InvalidArgumentException('Aucune échéance à reporter ce mois-là.');
            }
        }

        $postponement = (new BankLoanPostponement())
            ->setUser($user)
            ->setLoan($loan)
            ->setDate($date)
            ->setAmount($amount)
            ->setTransaction($transaction);
        if ($transaction !== null) {
            // L'echeance est retiree: elle ne compte plus ni dans le solde du compte debite ni dans le capital.
            $this->transactionManager->archive($user, $transaction);
        }
        $endDate = $loan->getLoanEndDate();
        if ($endDate !== null) {
            $loan->setLoanEndDate(\DateTime::createFromImmutable(self::shift($endDate, 1)));
            $postponement->setEndDateShifted(true);
        }
        $this->entityManager->persist($postponement);
        $this->entityManager->flush();

        $this->scheduleGenerator->synchronizeLoan($user, $loan);
        $this->auditLogger->record($user, 'bank.loan.postpone_installment', 'bank_account', $loan->getPublicId(), [
            'month' => $month,
            'amount' => round($amount, 2),
            'transaction' => $transaction?->getPublicId(),
            'end_date' => $loan->getLoanEndDate()?->format('Y-m-d'),
        ]);
        $this->entityManager->flush();

        return $postponement;
    }

    /** Annule un report: l'echeance revient (telle qu'elle etait), la date de fin saisie reprend sa place. */
    public function undo(User $user, BankAccount $loan, BankLoanPostponement $postponement): void
    {
        if ($postponement->getLoan() !== $loan) {
            throw new \InvalidArgumentException('Report introuvable.');
        }
        if ($loan->isArchived()) {
            throw new \InvalidArgumentException('Ce prêt est clôturé : ses reports ne s\'annulent plus.');
        }
        $transaction = $postponement->getTransaction();
        if ($transaction !== null && $transaction->isArchived()) {
            $transaction->unarchive();
        }
        $endDate = $loan->getLoanEndDate();
        if ($postponement->isEndDateShifted() && $endDate !== null) {
            $loan->setLoanEndDate(\DateTime::createFromImmutable(self::shift($endDate, -1)));
        }
        $month = $postponement->getMonth();
        $this->entityManager->remove($postponement);
        $this->entityManager->flush();

        $this->scheduleGenerator->synchronizeLoan($user, $loan);
        $this->auditLogger->record($user, 'bank.loan.undo_postponement', 'bank_account', $loan->getPublicId(), [
            'month' => $month,
            'transaction' => $transaction?->getPublicId(),
            'end_date' => $loan->getLoanEndDate()?->format('Y-m-d'),
        ]);
        $this->entityManager->flush();
    }

    /** Meme jour, un mois plus tard (ou plus tot); le 31 devient le dernier jour d'un mois plus court. */
    private static function shift(\DateTimeInterface $date, int $months): \DateTimeImmutable
    {
        $day = \DateTimeImmutable::createFromInterface($date)->setTime(0, 0);
        $isLastDay = (int) $day->format('j') === (int) $day->format('t');
        $month = $day->modify('first day of this month')->modify(sprintf('%+d months', $months));

        return BankLoanCalculator::paymentDate($month, $isLastDay ? 31 : (int) $day->format('j'));
    }
}
