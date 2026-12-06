<?php

namespace App\Service;

use App\Entity\BankAccount;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Entity\BankLoanPostponement;
use App\Repository\BankAccountRepository;
use App\Repository\BankLoanPostponementRepository;
use App\Repository\BankTransactionRepository;

/**
 * Etat d'un pret a partir de ses donnees et de ses echeances.
 *
 * Le capital restant n'est pas un compteur stocke: il est recalcule a chaque lecture a partir du
 * capital de reference (constate a une date) et des echeances realisees depuis. Modifier, archiver
 * ou ajouter une echeance se repercute donc toujours sur le capital restant.
 *
 * Un pret peut commencer plus tard: sans differe, aucune echeance avant la date de premiere echeance;
 * avec un differe, un prelevement par mois pendant la duree du differe (interets et/ou assurance, ou
 * rien), les interets et l'assurance non payes s'ajoutant au capital quand c'est prevu, puis les
 * echeances de capital. Une echeance reportee en fin de pret laisse son mois vide: le capital ne bouge
 * pas et le pret dure un mois de plus.
 */
final class BankLoanCalculator
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_INCOMPLETE = 'incomplete';
    public const STATUS_FINISHED = 'finished';

    /** Pret pas encore commence: fonds pas encore verses (differe) ou premiere echeance pas encore atteinte. */
    public const PHASE_UPCOMING = 'upcoming';
    /** Pret en differe: fonds verses, dernier prelevement du differe pas encore passe. */
    public const PHASE_DEFERRAL = 'deferral';
    public const PHASE_REPAYING = 'repaying';

    public const KIND_CAPITAL = 'capital';
    public const KIND_DEFERRAL = 'deferral';

    private const MAX_MONTHS = 1200;

    public function __construct(
        private readonly BankAccountRepository $accountRepository,
        private readonly BankAccountManager $accountManager,
        private readonly BankTransactionRepository $transactionRepository,
        private readonly BankNaturalSorter $sorter,
        private readonly ?BankLoanPostponementRepository $postponementRepository = null,
    ) {
    }

    /**
     * @return array{
     *     active: list<array<string, mixed>>,
     *     incomplete: list<array<string, mixed>>,
     *     finished: list<array<string, mixed>>,
     *     by_account: array<int, array<string, mixed>>,
     *     totals: array{remaining: float, monthly: float, initial: float, count: int, debt_free_date: ?\DateTimeImmutable, has_open_ended: bool, upcoming: list<array{name: string, starts_on: ?\DateTimeImmutable}>, deferral: list<array{name: string, amount: float}>}
     * }
     */
    public function overview(User $user, ?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $installments = $this->transactionRepository->findInstallmentsByLoan($user);
        $occurrences = $this->transactionRepository->occurrenceDatesByLoan($user);
        $postponements = $this->postponementRepository?->findByLoan($user) ?? [];

        $groups = [self::STATUS_ACTIVE => [], self::STATUS_INCOMPLETE => [], self::STATUS_FINISHED => []];
        $byAccount = [];
        foreach ($this->accountRepository->findActiveForUser($user) as $account) {
            if (!$account->isLoan()) {
                continue;
            }
            $row = $this->describe($account, $installments[$account->getId()] ?? [], $occurrences[$account->getId()] ?? [], $today, $postponements[$account->getId()] ?? []);
            $groups[$row['status']][] = $row;
            $byAccount[(int) $account->getId()] = $row;
        }

        // Mensualites: ce qui est preleve chaque mois en ce moment. Un pret pas encore commence n'y compte
        // pas (son capital, si); un pret en differe y compte pour ce qui est preleve pendant le differe.
        $totals = ['remaining' => 0.0, 'monthly' => 0.0, 'initial' => 0.0, 'count' => 0, 'debt_free_date' => null, 'has_open_ended' => false, 'upcoming' => [], 'deferral' => []];
        foreach ($groups[self::STATUS_ACTIVE] as $row) {
            $totals['remaining'] += $row['remaining'];
            $totals['monthly'] += $row['current_monthly'];
            if ($row['phase'] === self::PHASE_UPCOMING) {
                $totals['upcoming'][] = ['name' => $row['name'], 'starts_on' => $row['starts_on']];
            } elseif (($row['phase'] === self::PHASE_DEFERRAL || ($row['deferral_gap'] ?? false)) && $row['current_monthly'] > 0.0) {
                $totals['deferral'][] = ['name' => $row['name'], 'amount' => (float) $row['current_monthly']];
            }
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
     * @param list<BankTransaction>|null      $installments    echeances non archivees du pret, de la plus ancienne a la plus recente
     * @param list<string>|null               $occurrenceDates dates d'occurrence connues du pret, archives comprises
     * @param list<BankLoanPostponement>|null $postponements   echeances reportees en fin de pret
     *
     * @return array<string, mixed>
     */
    public function describe(BankAccount $loan, ?array $installments = null, ?array $occurrenceDates = null, ?\DateTimeImmutable $today = null, ?array $postponements = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        if ($installments === null) {
            $installments = $loan->getId() !== null ? array_values($this->transactionRepository->findInstallmentsForLoan($loan)) : [];
        }
        if ($occurrenceDates === null) {
            $occurrenceDates = $loan->getId() !== null ? $this->transactionRepository->occurrenceDatesForLoan($loan) : [];
        }
        if ($postponements === null) {
            $postponements = $loan->getId() !== null && $this->postponementRepository !== null ? $this->postponementRepository->findForLoan($loan) : [];
        }
        $postponedMonths = [];
        foreach ($postponements as $postponement) {
            $postponedMonths[$postponement->getMonth()] = true;
        }

        $monthly = $loan->getLoanMonthlyPayment();
        $paymentDay = $loan->getLoanPaymentDay();
        $rate = $loan->getLoanAnnualRate();
        $insurance = $loan->getLoanInsuranceMonthly() ?? 0.0;
        $referenceCapital = $loan->getLoanReferenceCapital();
        $referenceDate = $loan->getLoanReferenceDate();
        $enteredEndDate = $loan->getLoanEndDate() !== null ? \DateTimeImmutable::createFromInterface($loan->getLoanEndDate())->setTime(0, 0) : null;
        $debitAccount = $loan->getLoanDebitAccount();
        $deferral = self::deferralPlan($loan);
        $firstCapital = self::firstCapitalDate($loan);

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
        $paidTotal = 0.0;
        foreach ($installments as $installment) {
            if ($installment->isReal()) {
                $realized[] = $installment;
                $paidTotal += $installment->getAbsoluteAmount();
            } elseif ($installment->getStatus() === BankTransaction::STATUS_PLANNED) {
                $planned[] = $installment;
            }
        }

        // Capital au jour: le capital constate, augmente des interets et de l'assurance non payes des mois
        // de differe passes, diminue de la part de capital des echeances realisees depuis le constat.
        // Un prelevement de differe ne rembourse pas de capital.
        $history = [];
        $remaining = null;
        if ($referenceCapital !== null) {
            $events = [];
            foreach ($deferral['dates'] ?? [] as $date) {
                if (($referenceDate === null || $date > $referenceDate) && $date <= $today) {
                    $events[$date->format('Y-m') . '|d'] = ['date' => $date, 'kind' => self::KIND_DEFERRAL, 'accrues' => true, 'payment' => 0.0, 'transaction' => null];
                }
            }
            foreach ($realized as $installment) {
                $date = self::day($installment->getDate());
                if ($referenceDate !== null && $date <= $referenceDate) {
                    continue;
                }
                if (self::isDeferralInstallment($installment, $firstCapital, $deferral)) {
                    $key = self::slotOf($installment)->format('Y-m') . '|d';
                    if (isset($events[$key]) && $events[$key]['transaction'] === null) {
                        $events[$key]['payment'] = $installment->getAbsoluteAmount();
                        $events[$key]['transaction'] = $installment;
                    } else {
                        $events[$date->format('Y-m-d') . '|x' . spl_object_id($installment)] = ['date' => $date, 'kind' => self::KIND_DEFERRAL, 'accrues' => false, 'payment' => $installment->getAbsoluteAmount(), 'transaction' => $installment];
                    }
                    continue;
                }
                $events[$date->format('Y-m-d') . '|c' . spl_object_id($installment)] = ['date' => $date, 'kind' => self::KIND_CAPITAL, 'accrues' => false, 'payment' => $installment->getAbsoluteAmount(), 'transaction' => $installment];
            }
            uasort($events, static fn (array $left, array $right): int => $left['date'] <=> $right['date']);

            $capital = $referenceCapital;
            foreach ($events as $event) {
                $before = $capital;
                $added = 0.0;
                if ($event['accrues'] && $deferral !== null) {
                    $accrual = self::accrue($capital, $rate, $insurance, $deferral);
                    $capital = $accrual['capital'];
                    $added = $accrual['added'];
                } elseif ($event['kind'] === self::KIND_CAPITAL) {
                    $capital = max(0.0, round($capital - BankLoanAmortization::capitalPart($capital, $rate, $event['payment'], $insurance), 2));
                }
                $history[] = ['date' => $event['date'], 'kind' => $event['kind'], 'payment' => $event['payment'], 'before' => $before, 'after' => $capital, 'capitalized' => $added, 'transaction' => $event['transaction']];
            }
            $remaining = $capital;
        }

        if ($missing !== []) {
            $status = self::STATUS_INCOMPLETE;
        } elseif ($remaining <= 0.005 || ($enteredEndDate !== null && $enteredEndDate < $today)) {
            $status = self::STATUS_FINISHED;
        } else {
            $status = self::STATUS_ACTIVE;
        }

        $deferralUntil = $deferral !== null ? $deferral['dates'][count($deferral['dates']) - 1] : null;
        $deferralPayment = $deferral !== null ? $deferral['payment'] : 0.0;
        $startsOn = $deferral !== null ? $loan->getLoanFundsDate() : $firstCapital;
        $phase = self::PHASE_REPAYING;
        if ($status === self::STATUS_ACTIVE && $startsOn !== null && $today < $startsOn) {
            $phase = self::PHASE_UPCOMING;
        } elseif ($status === self::STATUS_ACTIVE && $deferralUntil !== null && $today <= $deferralUntil) {
            $phase = self::PHASE_DEFERRAL;
        }
        // Entre le dernier prelevement du differe et le mois de la premiere echeance de capital, la mensualite complete
        // ne compte pas encore: le mois en cours a deja eu son prelevement de differe.
        $deferralGap = $phase === self::PHASE_REPAYING && $status === self::STATUS_ACTIVE && $deferral !== null
            && $firstCapital instanceof \DateTimeImmutable && $today < $firstCapital->modify('first day of this month');
        $currentMonthly = match ($phase) {
            self::PHASE_UPCOMING => 0.0,
            self::PHASE_DEFERRAL => $deferralPayment,
            default => $deferralGap ? $deferralPayment : (float) ($monthly ?? 0.0),
        };

        $schedule = [];
        $neverEnds = false;
        if ($status === self::STATUS_ACTIVE) {
            [$schedule, $neverEnds] = $this->buildSchedule((float) $remaining, (float) $monthly, (int) $paymentDay, $rate, $referenceDate, $enteredEndDate, $planned, $occurrenceDates, $today, $insurance, $firstCapital, $deferral, $postponedMonths);
        }
        $capitalRows = array_values(array_filter($schedule, static fn (array $item): bool => $item['kind'] === self::KIND_CAPITAL));
        $debitRows = array_values(array_filter($schedule, static fn (array $item): bool => $item['payment'] > 0.005));

        $monthsLeft = $neverEnds && $enteredEndDate === null ? null : count($capitalRows);
        $lastItem = $schedule !== [] ? $schedule[count($schedule) - 1] : null;
        $lastCapital = $capitalRows !== [] ? $capitalRows[count($capitalRows) - 1] : null;
        $endDate = $enteredEndDate ?? ($neverEnds ? null : ($lastCapital['date'] ?? null));

        $computedEndDate = null;
        if ($status === self::STATUS_ACTIVE && $enteredEndDate !== null && $capitalRows !== []) {
            $capitalAtStart = $capitalRows[0]['remaining'] + $capitalRows[0]['capital'];
            $months = BankLoanAmortization::monthsToRepay((float) $capitalAtStart, (float) $monthly, $rate, self::MAX_MONTHS, $insurance);
            if ($months !== null && $months > 0) {
                // Les mois reportes ne comptent pas: le pret dure d'autant plus longtemps.
                $date = null;
                $month = $capitalRows[0]['occurrence']->modify('first day of this month');
                for ($count = 0, $guard = 0; $count < $months && $guard < self::MAX_MONTHS; ++$guard, $month = $month->modify('+1 month')) {
                    if (!isset($postponedMonths[$month->format('Y-m')])) {
                        $date = self::paymentDate($month, (int) $paymentDay);
                        ++$count;
                    }
                }
                $computedEndDate = $date;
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

        // Prelevements de differe deja passes: ils ne remboursent pas de capital et ne se reportent pas.
        $deferralIds = [];
        foreach ($realized as $installment) {
            if (self::isDeferralInstallment($installment, $firstCapital, $deferral)) {
                $deferralIds[] = $installment->getPublicId();
            }
        }

        $postponed = [];
        foreach ($postponements as $postponement) {
            $postponed[] = [
                'public_id' => $postponement->getPublicId(),
                'month' => $postponement->getMonth(),
                'date' => $postponement->getDate(),
                'amount' => $postponement->getAmount(),
                'transaction' => $postponement->getTransaction(),
                'end_date_shifted' => $postponement->isEndDateShifted(),
                'past' => $postponement->getDate() <= $today,
            ];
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
            'current_monthly' => round($currentMonthly, 2),
            'deferral_gap' => $deferralGap,
            'phase' => $phase,
            'starts_on' => $startsOn,
            'first_capital_date' => $firstCapital,
            'deferral' => $deferral !== null ? [
                'funds_date' => $loan->getLoanFundsDate(),
                'months' => count($deferral['dates']),
                'first' => $deferral['dates'][0],
                'until' => $deferralUntil,
                'interest_paid' => $deferral['interest_paid'],
                'insurance_paid' => $deferral['insurance_paid'],
                'insurance_to_capital' => $deferral['insurance_to_capital'],
                'payment' => $deferral['payment'],
                'left' => count($schedule) - count($capitalRows),
            ] : null,
            'rate' => $rate,
            'insurance' => $insurance > 0 ? $insurance : null,
            'payment_day' => $paymentDay,
            'debit_account' => $debitAccount,
            'debit_account_name' => $debitAccount !== null ? $this->accountManager->displayName($debitAccount) : null,
            'months_left' => $monthsLeft,
            'next_payment_date' => $debitRows[0]['date'] ?? null,
            'next_payment' => $debitRows[0]['payment'] ?? null,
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
            'history' => $history,
            'postponed' => $postponed,
            'deferral_ids' => $deferralIds,
        ];
    }

    /** Date de prelevement dans le mois donne (le 31 devient le dernier jour des mois plus courts). */
    public static function paymentDate(\DateTimeImmutable $month, int $day): \DateTimeImmutable
    {
        $lastDay = (int) $month->format('t');

        return $month->setDate((int) $month->format('Y'), (int) $month->format('n'), max(1, min($day, $lastDay)))->setTime(0, 0);
    }

    /**
     * Dates des prelevements du differe: un par mois pendant la duree du differe, a partir du premier
     * jour de prelevement qui suit le versement des fonds (fonds le 15/01, prelevement le 5: 05/02).
     *
     * @return list<\DateTimeImmutable>
     */
    public static function deferralDates(BankAccount $loan): array
    {
        $funds = $loan->getLoanFundsDate();
        $day = $loan->getLoanPaymentDay();
        if (!$loan->hasLoanDeferral() || $funds === null || $day === null) {
            return [];
        }
        $first = self::paymentDate($funds->modify('first day of this month'), $day);
        if ($first <= $funds) {
            $first = self::paymentDate($funds->modify('first day of next month'), $day);
        }
        $dates = [];
        $month = $first->modify('first day of this month');
        for ($index = 0; $index < (int) $loan->getLoanDeferralMonths(); ++$index, $month = $month->modify('+1 month')) {
            $dates[] = self::paymentDate($month, $day);
        }

        return $dates;
    }

    /**
     * Premiere echeance qui rembourse du capital: le mois qui suit le dernier prelevement du differe, ou
     * la date saisie pour un pret qui commence plus tard sans differe. Null: pas de depart differe.
     */
    public static function firstCapitalDate(BankAccount $loan): ?\DateTimeImmutable
    {
        $dates = self::deferralDates($loan);
        if ($dates !== []) {
            return self::paymentDate($dates[count($dates) - 1]->modify('first day of next month'), (int) $loan->getLoanPaymentDay());
        }

        return $loan->hasLoanDeferral() ? null : $loan->getLoanFirstPaymentDate();
    }

    /**
     * Ce qui doit etre preleve pour un pret a une date d'echeance donnee: une echeance de capital, un
     * prelevement de differe, ou rien (pret pas commence, differe total).
     *
     * @return array{amount: float, kind: string}|null
     */
    public static function expectedDebit(BankAccount $loan, \DateTimeImmutable $date): ?array
    {
        $month = $date->format('Y-m');
        $dates = self::deferralDates($loan);
        if ($dates !== []) {
            if ($month < $dates[0]->format('Y-m')) {
                return null;
            }
            if ($month <= $dates[count($dates) - 1]->format('Y-m')) {
                $payment = $loan->isLoanDeferralPartial() ? (float) ($loan->getLoanDeferralPayment() ?? 0.0) : 0.0;

                return $payment > 0.005 ? ['amount' => $payment, 'kind' => self::KIND_DEFERRAL] : null;
            }
        } elseif (($first = self::firstCapitalDate($loan)) !== null && $month < $first->format('Y-m')) {
            return null;
        }

        return ['amount' => (float) $loan->getLoanMonthlyPayment(), 'kind' => self::KIND_CAPITAL];
    }

    /**
     * @return array{dates: list<\DateTimeImmutable>, interest_paid: bool, insurance_paid: bool, insurance_to_capital: bool, payment: float}|null
     */
    private static function deferralPlan(BankAccount $loan): ?array
    {
        $dates = self::deferralDates($loan);
        if ($dates === []) {
            return null;
        }

        return [
            'dates' => $dates,
            'interest_paid' => $loan->isLoanDeferralInterestPaid(),
            'insurance_paid' => $loan->isLoanDeferralInsurancePaid(),
            'insurance_to_capital' => !$loan->isLoanDeferralInsurancePaid() && $loan->isLoanDeferralInsuranceToCapital(),
            'payment' => $loan->isLoanDeferralPartial() ? (float) ($loan->getLoanDeferralPayment() ?? 0.0) : 0.0,
        ];
    }

    /**
     * Un mois de differe: les interets non payes et, si c'est prevu, l'assurance non payee s'ajoutent au capital.
     *
     * @param array{interest_paid: bool, insurance_paid: bool, insurance_to_capital: bool} $deferral
     *
     * @return array{capital: float, added: float}
     */
    private static function accrue(float $capital, ?float $rate, float $insurance, array $deferral): array
    {
        $added = ($deferral['interest_paid'] ? 0.0 : BankLoanAmortization::interest($capital, $rate))
            + ($deferral['insurance_to_capital'] ? max(0.0, $insurance) : 0.0);

        return ['capital' => round($capital + $added, 2), 'added' => round($added, 2)];
    }

    /** @param array<string, mixed>|null $deferral */
    private static function isDeferralInstallment(BankTransaction $installment, ?\DateTimeImmutable $firstCapital, ?array $deferral): bool
    {
        return $deferral !== null && $firstCapital !== null && self::slotOf($installment)->format('Y-m') < $firstCapital->format('Y-m');
    }

    private static function slotOf(BankTransaction $transaction): \DateTimeImmutable
    {
        return $transaction->getOccurrenceDate() ?? self::day($transaction->getDate());
    }

    /**
     * Prelevements a venir, du prochain au dernier: ceux du differe puis les echeances de capital.
     *
     * @param list<BankTransaction>   $planned
     * @param list<string>            $occurrenceDates
     * @param array<string, mixed>|null $deferral
     * @param array<string, bool>     $postponedMonths mois (Y-m) dont l'echeance est reportee en fin de pret
     *
     * @return array{0: list<array{kind: string, date: \DateTimeImmutable, occurrence: \DateTimeImmutable, payment: float, expected: float, interest: float, insurance_paid: float, capital: float, capitalized: float, remaining: float, transaction: ?BankTransaction, occupied: bool}>, 1: bool}
     */
    private function buildSchedule(float $remaining, float $monthly, int $paymentDay, ?float $rate, ?\DateTimeImmutable $referenceDate, ?\DateTimeImmutable $enteredEndDate, array $planned, array $occurrenceDates, \DateTimeImmutable $today, float $insurance = 0.0, ?\DateTimeImmutable $firstCapital = null, ?array $deferral = null, array $postponedMonths = []): array
    {
        $plannedBySlot = [];
        foreach ($planned as $transaction) {
            $slot = self::slotOf($transaction)->format('Y-m');
            $plannedBySlot[$slot] ??= $transaction;
        }
        $occupied = $postponedMonths;
        foreach ($occurrenceDates as $date) {
            $occupied[substr($date, 0, 7)] = true;
        }

        // 0. Differe: un prelevement par mois (rien pour un differe total), les interets et l'assurance
        //    non payes s'ajoutent au capital.
        $deferralRows = [];
        foreach ($deferral['dates'] ?? [] as $theoretical) {
            if ($theoretical <= $today || ($referenceDate !== null && $theoretical <= $referenceDate)) {
                continue;
            }
            $slot = $theoretical->format('Y-m');
            $transaction = $plannedBySlot[$slot] ?? null;
            $skipped = $transaction === null && isset($occupied[$slot]);
            $expected = (float) $deferral['payment'];
            $payment = $transaction !== null && $transaction->isManuallyEdited() ? $transaction->getAbsoluteAmount() : ($skipped ? 0.0 : $expected);
            $accrual = self::accrue($remaining, $rate, $insurance, $deferral);
            $remaining = $accrual['capital'];
            $deferralRows[] = [
                'kind' => self::KIND_DEFERRAL,
                'date' => $transaction !== null && $transaction->isManuallyEdited() ? self::day($transaction->getDate()) : $theoretical,
                'occurrence' => $theoretical,
                'payment' => round($payment, 2),
                'expected' => round($expected, 2),
                'interest' => round($payment, 2),
                'insurance_paid' => $deferral['insurance_paid'] ? round(min($insurance, $payment), 2) : 0.0,
                'capital' => 0.0,
                'capitalized' => $accrual['added'],
                'remaining' => $remaining,
                'transaction' => $transaction,
                'occupied' => $skipped,
            ];
        }

        // 1. Dates des echeances de capital a venir (pas avant la premiere echeance de capital, ni les mois reportes).
        $firstMonth = $firstCapital?->format('Y-m');
        $slots = [];
        $month = $today->modify('first day of this month');
        for ($index = 0; $index < self::MAX_MONTHS; ++$index, $month = $month->modify('+1 month')) {
            $theoretical = self::paymentDate($month, $paymentDay);
            if ($enteredEndDate !== null && $theoretical > $enteredEndDate) {
                break;
            }
            $slot = $month->format('Y-m');
            if ($firstMonth !== null && $slot < $firstMonth) {
                continue;
            }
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
                'kind' => self::KIND_CAPITAL,
                'date' => $slot['date'],
                'occurrence' => $slot['occurrence'],
                'payment' => round($payment, 2),
                'expected' => round($expected, 2),
                'interest' => $interest,
                'insurance_paid' => round(min($insurance, $payment), 2),
                'capital' => round($capital, 2),
                'capitalized' => 0.0,
                'remaining' => $remaining,
                'transaction' => $slot['transaction'],
                'occupied' => false,
            ];
        }

        return [array_merge($deferralRows, $schedule), $neverEnds];
    }

    private static function day(\DateTimeInterface $date): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($date)->setTime(0, 0);
    }
}
