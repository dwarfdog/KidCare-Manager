<?php

namespace App\Service;

use App\Entity\BankAccount;
use App\Entity\BankLoanStatement;
use App\Entity\User;
use App\Repository\BankLoanStatementRepository;
use App\Repository\BankTransactionRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Historique des capitaux constates d'un pret (releves, tableau d'amortissement).
 *
 * Le dernier constat fait foi pour le capital restant (il est recopie sur le pret). Les constats
 * precedents donnent la courbe reelle du capital et, a partir de deux constats, une estimation du taux.
 */
final class BankLoanStatementBook
{
    public function __construct(
        private readonly BankLoanStatementRepository $statementRepository,
        private readonly BankTransactionRepository $transactionRepository,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** Enregistre (ou corrige) le constat d'une date. L'appelant se charge du flush. */
    public function record(User $user, BankAccount $loan, \DateTimeInterface $date, float $capital): BankLoanStatement
    {
        $statement = $loan->getId() !== null ? $this->statementRepository->findOneForLoanAt($loan, $date) : null;
        if ($statement === null) {
            $statement = (new BankLoanStatement())->setUser($user)->setAccount($loan)->setStatementDate($date);
            $this->entityManager->persist($statement);
        }

        return $statement->setCapital($capital);
    }

    /** Recopie dans l'historique le constat de reference porte par le pret, s'il en a un. */
    public function recordReference(User $user, BankAccount $loan): void
    {
        // Un capital « constate » dans le futur (fonds pas encore verses) n'est pas un releve: rien a enregistrer.
        if ($loan->isLoan() && $loan->getLoanReferenceCapital() !== null && $loan->getLoanReferenceDate() !== null && $loan->getLoanReferenceDate() <= new \DateTimeImmutable('today')) {
            $this->record($user, $loan, $loan->getLoanReferenceDate(), $loan->getLoanReferenceCapital());
        }
    }

    /** @return list<BankLoanStatement> du plus ancien au plus recent */
    public function history(BankAccount $loan): array
    {
        return $loan->getId() !== null ? $this->statementRepository->findForLoan($loan) : [];
    }

    /**
     * Taux annuel estime a partir des deux constats les plus eloignes, ou null s'il n'y en a pas deux
     * separes par au moins une echeance realisee.
     *
     * @param list<BankLoanStatement>|null $statements
     *
     * @return array{rate: float, from: BankLoanStatement, to: BankLoanStatement, payments: int, paid: float, amortized: float}|null
     */
    public function estimateRate(BankAccount $loan, ?array $statements = null): ?array
    {
        $statements ??= $this->history($loan);
        if (count($statements) < 2) {
            return null;
        }
        $first = $statements[0];
        $last = $statements[count($statements) - 1];
        $payments = [];
        foreach ($this->transactionRepository->findInstallmentsForLoan($loan) as $installment) {
            $day = \DateTimeImmutable::createFromInterface($installment->getDate())->setTime(0, 0);
            if ($installment->isReal() && $day > $first->getStatementDate() && $day <= $last->getStatementDate()) {
                $payments[] = $installment->getAbsoluteAmount();
            }
        }
        $rate = BankLoanAmortization::estimateRate($first->getCapital(), $last->getCapital(), $payments, $loan->getLoanInsuranceMonthly() ?? 0.0);
        if ($rate === null) {
            return null;
        }

        return [
            'rate' => $rate,
            'from' => $first,
            'to' => $last,
            'payments' => count($payments),
            'paid' => round(array_sum($payments), 2),
            'amortized' => round($first->getCapital() - $last->getCapital(), 2),
        ];
    }
}
