<?php

namespace App\Service;

use App\Entity\BankAccount;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Repository\BankAccountRepository;
use App\Repository\BankTransactionRepository;

/**
 * Etat d'un pret a partir de ses donnees et de ses echeances.
 *
 * Le capital restant n'est pas un compteur stocke: il est recalcule a chaque lecture a partir du
 * capital de reference (constate a une date) et des echeances realisees depuis. Modifier, archiver
 * ou ajouter une echeance se repercute donc toujours sur le capital restant.
 */
final class BankLoanCalculator
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_INCOMPLETE = 'incomplete';
    public const STATUS_FINISHED = 'finished';

    private const MAX_MONTHS = 1200;

    public function __construct(
        private readonly BankAccountRepository $accountRepository,
        private readonly BankAccountManager $accountManager,
        private readonly BankTransactionRepository $transactionRepository,
        private readonly BankNaturalSorter $sorter,
    ) {
    }

    /**
     * @return array{
     *     active: list<array<string, mixed>>,
     *     incomplete: list<array<string, mixed>>,
     *     finished: list<array<string, mixed>>,
     *     by_account: array<int, array<string, mixed>>,
     *     totals: array{remaining: float, monthly: float, initial: float, count: int, debt_free_date: ?\DateTimeImmutable, has_open_ended: bool}
     * }
     */
    public function overview(User $user, ?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $installments = $this->transactionRepository->findInstallmentsByLoan($user);
        $occurrences = $this->transactionRepository->occurrenceDatesByLoan($user);

        $groups = [self::STATUS_ACTIVE => [], self::STATUS_INCOMPLETE => [], self::STATUS_FINISHED => []];
        $byAccount = [];
        foreach ($this->accountRepository->findActiveForUser($user) as $account) {
            if (!$account->isLoan()) {
                continue;
            }
            $row = $this->describe($account, $installments[$account->getId()] ?? [], $occurrences[$account->getId()] ?? [], $today);
            $groups[$row['status']][] = $row;
            $byAccount[(int) $account->getId()] = $row;
        }

        $totals = ['remaining' => 0.0, 'monthly' => 0.0, 'initial' => 0.0, 'count' => 0, 'debt_free_date' => null, 'has_open_ended' => false];
        foreach ($groups[self::STATUS_ACTIVE] as $row) {
            $totals['remaining'] += $row['remaining'];
            $totals['monthly'] += $row['monthly'];
            $totals['initial'] += $row['initial'] ?? $row['remaining'];
            ++$totals['count'];
            if ($row['end_date'] === null) {
                $totals['has_open_ended'] = true;
            } elseif ($totals['debt_free_date'] === null || $row['end_date'] > $totals['debt_free_date']) {
                $totals['debt_free_date'] = $row['end_date'];
            }
        }
        $totals['remaining'] = round($totals['remaining'], 2);
        $totals['monthly'] = round($totals['monthly'], 2);
        $totals['initial'] = round($totals['initial'], 2);

        $byName = static fn (array $row): string => $row['name'];

        return [
            self::STATUS_ACTIVE => $this->sorter->sort($groups[self::STATUS_ACTIVE], $byName),
            self::STATUS_INCOMPLETE => $this->sorter->sort($groups[self::STATUS_INCOMPLETE], $byName),
            self::STATUS_FINISHED => $this->sorter->sort($groups[self::STATUS_FINISHED], $byName),
            'by_account' => $byAccount,
            'totals' => $totals,
        ];
    }

    /**
     * @param list<BankTransaction>|null $installments    echeances non archivees du pret, de la plus ancienne a la plus recente
     * @param list<string>|null          $occurrenceDates dates d'occurrence connues du pret, archives comprises
     *
     * @return array<string, mixed>
     */
    public function describe(BankAccount $loan, ?array $installments = null, ?array $occurrenceDates = null, ?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        if ($installments === null) {
            $installments = $loan->getId() !== null ? array_values($this->transactionRepository->findInstallmentsForLoan($loan)) : [];
        }
        if ($occurrenceDates === null) {
            $occurrenceDates = $loan->getId() !== null ? $this->transactionRepository->occurrenceDatesForLoan($loan) : [];
        }

        $monthly = $loan->getLoanMonthlyPayment();
        $paymentDay = $loan->getLoanPaymentDay();
        $rate = $loan->getLoanAnnualRate();
        $insurance = $loan->getLoanInsuranceMonthly() ?? 0.0;
        $referenceCapital = $loan->getLoanReferenceCapital();
        $referenceDate = $loan->getLoanReferenceDate();
        $enteredEndDate = $loan->getLoanEndDate() !== null ? \DateTimeImmutable::createFromInterface($loan->getLoanEndDate())->setTime(0, 0) : null;
        $debitAccount = $loan->getLoanDebitAccount();

        $missing = [];
        if ($referenceCapital === null) {
            $missing[] = 'capital restant dû';
        }
        if ($monthly === null || $monthly <= 0.0) {
            $missing[] = 'mensualité';
        }
        if ($paymentDay === null) {
            $missing[] = 'jour de prélèvement';
        }
        if ($debitAccount === null || $debitAccount->isArchived()) {
            $missing[] = 'compte à débiter';
        }

        $realized = [];
        $planned = [];
        $paidSinceReference = [];
        $paidTotal = 0.0;
        foreach ($installments as $installment) {
            if ($installment->isReal()) {
                $realized[] = $installment;
                $paidTotal += $installment->getAbsoluteAmount();
                if ($referenceDate === null || self::day($installment->getDate()) > $referenceDate) {
                    $paidSinceReference[] = $installment->getAbsoluteAmount();
                }
            } elseif ($installment->getStatus() === BankTransaction::STATUS_PLANNED) {
                $planned[] = $installment;
            }
        }

        $remaining = $referenceCapital !== null
            ? BankLoanAmortization::remainingAfter($referenceCapital, $rate, $paidSinceReference, $insurance)
            : null;

        if ($missing !== []) {
            $status = self::STATUS_INCOMPLETE;
        } elseif ($remaining <= 0.005 || ($enteredEndDate !== null && $enteredEndDate < $today)) {
            $status = self::STATUS_FINISHED;
        } else {
            $status = self::STATUS_ACTIVE;
        }

        $schedule = [];
        $neverEnds = false;
        if ($status === self::STATUS_ACTIVE) {
            [$schedule, $neverEnds] = $this->buildSchedule((float) $remaining, (float) $monthly, (int) $paymentDay, $rate, $referenceDate, $enteredEndDate, $planned, $occurrenceDates, $today, $insurance);
        }

        $monthsLeft = $neverEnds && $enteredEndDate === null ? null : count($schedule);
        $lastItem = $schedule !== [] ? $schedule[count($schedule) - 1] : null;
        $endDate = $enteredEndDate ?? ($neverEnds ? null : ($lastItem['date'] ?? null));

        $computedEndDate = null;
        if ($status === self::STATUS_ACTIVE && $enteredEndDate !== null && $schedule !== []) {
            $months = BankLoanAmortization::monthsToRepay((float) $remaining, (float) $monthly, $rate, self::MAX_MONTHS, $insurance);
            if ($months !== null && $months > 0) {
                $computedEndDate = self::paymentDate($schedule[0]['occurrence']->modify('first day of this month')->modify('+' . ($months - 1) . ' months'), (int) $paymentDay);
            }
        }

        $mismatches = [];
        foreach ($schedule as $item) {
            $transaction = $item['transaction'];
            if ($transaction !== null && $transaction->isManuallyEdited() && abs($transaction->getAbsoluteAmount() - $item['expected']) > 0.005) {
                $mismatches[] = ['date' => $item['date'], 'amount' => $transaction->getAbsoluteAmount(), 'expected' => $item['expected'], 'transaction' => $transaction];
            }
        }

        $initial = $loan->getLoanInitialCapital();
        $progress = null;
        if ($initial !== null && $initial > 0.0 && $remaining !== null) {
            $progress = max(0.0, min(100.0, round(($initial - $remaining) / $initial * 100, 1)));
        }

        $interestLeft = 0.0;
        foreach ($schedule as $item) {
            $interestLeft += $item['interest'];
        }

        return [
            'account' => $loan,
            'name' => $this->accountManager->displayName($loan),
            'status' => $status,
            'missing' => $missing,
            'remaining' => $remaining !== null ? round($remaining, 2) : null,
            'reference_capital' => $referenceCapital,
            'reference_date' => $referenceDate,
            'initial' => $initial,
            'monthly' => $monthly,
            'rate' => $rate,
            'insurance' => $insurance > 0 ? $insurance : null,
            'payment_day' => $paymentDay,
            'debit_account' => $debitAccount,
            'debit_account_name' => $debitAccount !== null ? $this->accountManager->displayName($debitAccount) : null,
            'months_left' => $monthsLeft,
            'next_payment_date' => $schedule[0]['date'] ?? null,
            'next_payment' => $schedule[0]['payment'] ?? null,
            'last_payment' => $lastItem['payment'] ?? null,
            'end_date' => $endDate,
            'end_date_entered' => $enteredEndDate !== null,
            'computed_end_date' => $computedEndDate,
            'never_ends' => $neverEnds,
            'progress' => $progress,
            'paid_total' => round($paidTotal, 2),
            'realized_count' => count($realized),
            'interest_left' => round($interestLeft, 2),
            'schedule' => $schedule,
            'realized' => $realized,
            'planned' => $planned,
            'mismatches' => $mismatches,
        ];
    }

    /** Date de prelevement dans le mois donne (le 31 devient le dernier jour des mois plus courts). */
    public static function paymentDate(\DateTimeImmutable $month, int $day): \DateTimeImmutable
    {
        $lastDay = (int) $month->format('t');

        return $month->setDate((int) $month->format('Y'), (int) $month->format('n'), max(1, min($day, $lastDay)))->setTime(0, 0);
    }

    /**
     * Echeances a venir, de la prochaine a la derniere.
     *
     * @param list<BankTransaction> $planned
     * @param list<string>          $occurrenceDates
     *
     * @return array{0: list<array{date: \DateTimeImmutable, occurrence: \DateTimeImmutable, payment: float, expected: float, interest: float, capital: float, remaining: float, transaction: ?BankTransaction}>, 1: bool}
     */
    private function buildSchedule(float $remaining, float $monthly, int $paymentDay, ?float $rate, ?\DateTimeImmutable $referenceDate, ?\DateTimeImmutable $enteredEndDate, array $planned, array $occurrenceDates, \DateTimeImmutable $today, float $insurance = 0.0): array
    {
        $plannedBySlot = [];
        foreach ($planned as $transaction) {
            $slot = ($transaction->getOccurrenceDate() ?? self::day($transaction->getDate()))->format('Y-m');
            $plannedBySlot[$slot] ??= $transaction;
        }
        $occupied = [];
        foreach ($occurrenceDates as $date) {
            $occupied[substr($date, 0, 7)] = true;
        }

        // 1. Dates des echeances a venir.
        $slots = [];
        $month = $today->modify('first day of this month');
        for ($index = 0; $index < self::MAX_MONTHS; ++$index, $month = $month->modify('+1 month')) {
            $theoretical = self::paymentDate($month, $paymentDay);
            if ($enteredEndDate !== null && $theoretical > $enteredEndDate) {
                break;
            }
            $slot = $month->format('Y-m');
            $transaction = $plannedBySlot[$slot] ?? null;
            if ($transaction !== null) {
                $keepsOwnDate = $transaction->isManuallyEdited() || $theoretical <= $today;
                $slots[] = [
                    'date' => $keepsOwnDate ? self::day($transaction->getDate()) : $theoretical,
                    'occurrence' => $theoretical,
                    'base' => $transaction->isManuallyEdited() ? $transaction->getAbsoluteAmount() : $monthly,
                    'transaction' => $transaction,
                ];
                continue;
            }
            if (isset($occupied[$slot]) || $theoretical <= $today || ($referenceDate !== null && $theoretical <= $referenceDate)) {
                continue;
            }
            $slots[] = ['date' => $theoretical, 'occurrence' => $theoretical, 'base' => $monthly, 'transaction' => null];
        }

        // 2. Montants: avec une date de fin saisie, la mensualite court jusqu'a cette date;
        //    sinon le pret s'arrete quand le capital est rembourse (derniere echeance reduite).
        $schedule = [];
        $neverEnds = false;
        $linearShare = $enteredEndDate !== null && ($rate === null || $rate <= 0.0) && $slots !== []
            ? round($remaining / count($slots), 2)
            : null;
        foreach ($slots as $position => $slot) {
            if ($enteredEndDate === null && $remaining <= 0.005) {
                break;
            }
            // Interets du mois, augmentes de la part d'assurance: ni l'un ni l'autre ne rembourse le capital.
            $interest = round(BankLoanAmortization::interest($remaining, $rate) + $insurance, 2);
            $expected = $enteredEndDate !== null ? $monthly : min($monthly, round($remaining + $interest, 2));
            $payment = $enteredEndDate !== null ? $slot['base'] : min($slot['base'], round($remaining + $interest, 2));
            if ($linearShare !== null) {
                $capital = $position === count($slots) - 1 ? $remaining : min($remaining, $linearShare);
            } else {
                $capital = max(0.0, round($payment - $interest, 2));
                if ($capital <= 0.0 && $enteredEndDate === null) {
                    $neverEnds = true;
                }
            }
            $remaining = max(0.0, round($remaining - $capital, 2));
            $schedule[] = [
                'date' => $slot['date'],
                'occurrence' => $slot['occurrence'],
                'payment' => round($payment, 2),
                'expected' => round($expected, 2),
                'interest' => $interest,
                'capital' => round($capital, 2),
                'remaining' => $remaining,
                'transaction' => $slot['transaction'],
            ];
        }

        return [$schedule, $neverEnds];
    }

    private static function day(\DateTimeInterface $date): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($date)->setTime(0, 0);
    }
}
