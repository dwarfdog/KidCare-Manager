<?php

namespace App\Service;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\BankRecurringRule;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Repository\BankAccountRepository;
use App\Repository\BankCategoryRepository;
use App\Repository\BankRecurringRuleRepository;
use App\Repository\BankReportingRepository;
use App\Repository\BankTransactionRepository;

/**
 * Chiffres du tableau de bord et bornes de la "periode de vie" (d'un salaire au suivant).
 *
 * Tous les totaux distinguent le realise du prevu. Les calculs passent par des requetes agregees:
 * le nombre de requetes ne depend ni du nombre d'operations ni du nombre de comptes.
 */
final class BankStatisticsService
{
    private const UNCATEGORIZED = 'Sans catégorie';

    public function __construct(
        private readonly BankAccountRepository $accountRepository,
        private readonly BankAccountManager $accountManager,
        private readonly BankTransactionRepository $transactionRepository,
        private readonly BankRecurringRuleRepository $recurringRuleRepository,
        private readonly BankRecurringSchedule $schedule,
        private readonly BankReportingRepository $reporting,
        private readonly BankCategoryRepository $categoryRepository,
        private readonly BankLoanCalculator $loanCalculator,
        private readonly BankNaturalSorter $sorter,
        private readonly BankAnticipatedChargeReader $anticipated,
    ) {
    }

    /**
     * Chiffres cles seuls (page d'accueil): soldes, reste a vivre, projection et bilan du mois.
     *
     * @return array<string, mixed>
     */
    public function summary(User $user, ?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $monthStart = $today->modify('first day of this month');
        $monthEnd = $today->modify('last day of this month');

        $accounts = $this->accountRepository->findActiveForUser($user);
        $realSums = $this->reporting->realSumsByAccount($user);
        $balances = [];
        $spendable = 0.0;
        foreach ($accounts as $account) {
            if ($account->isLoan()) {
                continue;
            }
            $balances[(int) $account->getId()] = round($account->getInitialBalance() + ($realSums[(int) $account->getId()] ?? 0.0), 2);
            if ($this->accountManager->countsForSpendableBalance($account)) {
                $spendable += $balances[(int) $account->getId()];
            }
        }
        $spendable = round($spendable, 2);

        $nextSalaryDate = $this->nextSalaryDate($user, $today);
        // La periode de vie s'arrete la veille du prochain salaire: tout ce qui tombe le jour de
        // reference (salaire et prelevements du meme jour) appartient a la periode suivante.
        $periodEnd = $nextSalaryDate?->modify('-1 day');

        $horizon = $periodEnd !== null && $periodEnd > $monthEnd ? $periodEnd : $monthEnd;
        $plannedByAccount = [];
        foreach ($this->transactionRepository->findPlannedBetween($user, $today->modify('+1 day'), $horizon) as $transaction) {
            $accountId = (int) $transaction->getAccount()->getId();
            $date = \DateTimeImmutable::createFromInterface($transaction->getDate())->setTime(0, 0);
            $plannedByAccount[$accountId] ??= ['month' => 0.0, 'period' => 0.0];
            if ($date <= $monthEnd) {
                $plannedByAccount[$accountId]['month'] += $transaction->getAmount();
            }
            // Un revenu "reserve a la periode suivante" n'entre pas dans le reste a vivre.
            if ($periodEnd !== null && $date <= $periodEnd && !$transaction->getRecurringRule()?->isNextPeriodAttached()) {
                $plannedByAccount[$accountId]['period'] += $transaction->getAmount();
            }
        }
        // Reservation d'une charge anticipee encore en attente aujourd'hui (dernier jour de sa periode, ou date avancee
        // manuellement): la depense peut encore avoir lieu, elle reste comptee.
        foreach ($this->anticipated->pendingReservations($user, $today) as $transaction) {
            $accountId = (int) $transaction->getAccount()->getId();
            $plannedByAccount[$accountId] ??= ['month' => 0.0, 'period' => 0.0];
            $plannedByAccount[$accountId]['month'] += $transaction->getAmount();
            $plannedByAccount[$accountId]['period'] += $transaction->getAmount();
        }

        $plannedUntilSalary = 0.0;
        $plannedUntilMonthEnd = 0.0;
        foreach ($accounts as $account) {
            if (!$this->accountManager->countsForSpendableBalance($account)) {
                continue;
            }
            $planned = $plannedByAccount[(int) $account->getId()] ?? ['month' => 0.0, 'period' => 0.0];
            $plannedUntilMonthEnd += $planned['month'];
            $plannedUntilSalary += $periodEnd !== null ? $planned['period'] : $planned['month'];
        }

        $month = ['income_real' => 0.0, 'income_planned' => 0.0, 'expense_real' => 0.0, 'expense_planned' => 0.0];
        $categoryTotals = $this->reporting->categoryTotals($user, $monthStart, $monthEnd);
        foreach ($categoryTotals as $row) {
            $month['income_real'] += $row['real_income'];
            $month['income_planned'] += $row['planned_income'];
            $month['expense_real'] += $row['real_expense'];
            $month['expense_planned'] += $row['planned_expense'];
        }
        $month = array_map(static fn (float $value): float => round($value, 2), $month);
        $month['income_total'] = round($month['income_real'] + $month['income_planned'], 2);
        $month['expense_total'] = round($month['expense_real'] + $month['expense_planned'], 2);
        $month['net_real'] = round($month['income_real'] - $month['expense_real'], 2);
        $month['net_total'] = round($month['income_total'] - $month['expense_total'], 2);

        $resteAVivre = round($spendable + $plannedUntilSalary, 2);
        $daysToSalary = $nextSalaryDate !== null ? max(1, (int) $today->diff($nextSalaryDate)->days) : null;

        return [
            'today' => $today,
            'month_start' => $monthStart,
            'month_end' => $monthEnd,
            'real_balance' => $spendable,
            'spendable_balance' => $spendable,
            'next_salary_date' => $nextSalaryDate,
            'reference_date' => $nextSalaryDate,
            'period_end' => $periodEnd,
            'days_to_salary' => $daysToSalary,
            'daily_allowance' => $daysToSalary !== null ? round($resteAVivre / $daysToSalary, 2) : null,
            'reste_a_vivre' => $resteAVivre,
            'projected_month_end' => round($spendable + $plannedUntilMonthEnd, 2),
            'month' => $month,
            // Bilan du mois entier: realise + prevu (cles lues par la page d'accueil).
            'income_month' => $month['income_total'],
            'expense_month' => $month['expense_total'],
            'available_month' => $month['net_total'],
            '_accounts' => $accounts,
            '_balances' => $balances,
            '_planned_by_account' => $plannedByAccount,
            '_category_totals' => $categoryTotals,
        ];
    }

    /** @return array<string, mixed> */
    public function dashboard(User $user, ?\DateTimeImmutable $today = null): array
    {
        $summary = $this->summary($user, $today);
        $today = $summary['today'];
        $accounts = $summary['_accounts'];
        $balances = $summary['_balances'];
        $plannedByAccount = $summary['_planned_by_account'];
        $accountTotals = $this->reporting->accountTotals($user, $summary['month_start'], $summary['month_end']);

        $rows = [];
        foreach ($accounts as $account) {
            if ($account->isLoan()) {
                continue;
            }
            $accountId = (int) $account->getId();
            $balance = $balances[$accountId] ?? 0.0;
            $totals = $accountTotals[$accountId] ?? ['real_income' => 0.0, 'real_expense' => 0.0, 'planned_income' => 0.0, 'planned_expense' => 0.0];
            $planned = $plannedByAccount[$accountId] ?? ['month' => 0.0, 'period' => 0.0];
            $rows[] = [
                'account' => $account,
                'name' => $this->accountManager->displayName($account),
                'type' => $account->getType(),
                'type_label' => $this->accountManager->typeLabel($account),
                'is_current' => $this->accountManager->countsForSpendableBalance($account),
                'balance' => $balance,
                'income_real' => $totals['real_income'],
                'income_planned' => $totals['planned_income'],
                'expense_real' => $totals['real_expense'],
                'expense_planned' => $totals['planned_expense'],
                'projected_reference_balance' => $summary['period_end'] !== null ? round($balance + $planned['period'], 2) : null,
                'projected_month_end' => round($balance + $planned['month'], 2),
            ];
        }
        $rows = $this->sorter->sort($rows, static fn (array $row): string => $row['name']);

        $loans = $this->loanCalculator->overview($user, $today);
        $toVerify = $this->transactionRepository->findUnverifiedGenerated($user);

        unset($summary['_accounts'], $summary['_balances'], $summary['_planned_by_account']);
        $categoryTotals = $summary['_category_totals'];
        unset($summary['_category_totals']);

        return $summary + [
            'category_expense_rows' => $this->groupTopCategories($this->categoryExpenseRows($user, $categoryTotals), 7),
            'current_accounts' => array_values(array_filter($rows, static fn (array $row): bool => $row['is_current'])),
            'other_accounts' => array_values(array_filter($rows, static fn (array $row): bool => !$row['is_current'])),
            'loans' => $loans,
            'loans_remaining' => $loans['totals']['remaining'],
            'to_verify' => $toVerify,
            'upcoming' => $this->transactionRepository->findPlannedBetween($user, $today->modify('+1 day'), $today->modify('+7 days')),
        ];
    }

    /**
     * Date du prochain salaire.
     *
     * C'est la date reelle de la prochaine occurrence prevue d'une recurrence "repere de salaire":
     * si l'occurrence a ete deplacee, la periode de vie suit sa nouvelle date. A defaut d'occurrence enregistree, la
     * date theorique de la regle; a defaut de repere, le revenu recurrent mensuel le plus eleve (a defaut, le revenu
     * recurrent le plus proche).
     */
    public function nextSalaryDate(User $user, \DateTimeImmutable $today): ?\DateTimeImmutable
    {
        $rules = $this->recurringRuleRepository->findActiveForUser($user);
        foreach ([$this->salaryRules($rules), $this->incomeRules($rules)] as $candidates) {
            if ($candidates === []) {
                continue;
            }
            $planned = $this->transactionRepository->nextPlannedDatesForRules($this->ids($candidates), $today);
            $known = [];
            $best = null;
            foreach ($candidates as $rule) {
                $next = null;
                if ($rule->getId() !== null && isset($planned[$rule->getId()])) {
                    $next = new \DateTimeImmutable($planned[$rule->getId()]);
                } else {
                    // Aucune occurrence prevue enregistree: premiere date theorique dont l'occurrence n'existe pas
                    // deja.
                    if ($rule->getId() !== null && $known === []) {
                        $known = $this->transactionRepository->occurrenceDatesByRule($user);
                    }
                    $slots = [];
                    foreach ($known[$rule->getId()] ?? [] as $date) {
                        $slots[$this->schedule->slotKey($rule, new \DateTimeImmutable($date))] = true;
                    }
                    foreach ($this->schedule->between($rule, $today->modify('+1 day'), $today->modify('+14 months')) as $date) {
                        if (!isset($slots[$this->schedule->slotKey($rule, $date)])) {
                            $next = $date;
                            break;
                        }
                    }
                }
                if ($next !== null && ($best === null || $next < $best)) {
                    $best = $next;
                }
            }
            if ($best !== null) {
                return $best;
            }
        }

        return null;
    }

    /**
     * Date du dernier salaire, symetrique de nextSalaryDate(): date reelle de la derniere occurrence
     * realisee d'un repere de salaire, a defaut la derniere date theorique. Le jour du salaire ouvre
     * la periode courante.
     */
    public function previousSalaryDate(User $user, \DateTimeImmutable $today): ?\DateTimeImmutable
    {
        $rules = $this->recurringRuleRepository->findActiveForUser($user);
        foreach ([$this->salaryRules($rules), $this->incomeRules($rules)] as $candidates) {
            if ($candidates === []) {
                continue;
            }
            $realized = $this->transactionRepository->lastRealDatesForRules($this->ids($candidates), $today);
            $best = null;
            foreach ($candidates as $rule) {
                $previous = $rule->getId() !== null && isset($realized[$rule->getId()])
                    ? new \DateTimeImmutable($realized[$rule->getId()])
                    : $this->schedule->lastOnOrBefore($rule, $today);
                if ($previous !== null && ($best === null || $previous > $best)) {
                    $best = $previous;
                }
            }
            if ($best !== null) {
                return $best;
            }
        }

        return null;
    }

    /**
     * Depenses realisees du mois par categorie, de la plus forte a la plus faible.
     *
     * @param list<array{category_id: ?int, real_expense: float}> $categoryTotals
     *
     * @return list<array{label: string, amount: float, color: string, icon: string}>
     */
    private function categoryExpenseRows(User $user, array $categoryTotals): array
    {
        $categories = [];
        foreach ($this->categoryRepository->findBy(['user' => $user]) as $category) {
            $categories[(int) $category->getId()] = $category;
        }

        $rows = [];
        foreach ($categoryTotals as $row) {
            if ($row['real_expense'] <= 0.0) {
                continue;
            }
            $category = $row['category_id'] !== null ? ($categories[$row['category_id']] ?? null) : null;
            $rows[] = [
                'label' => $category instanceof BankCategory ? $category->getName() : self::UNCATEGORIZED,
                'amount' => $row['real_expense'],
                'color' => $category instanceof BankCategory ? $category->getColor() : '#64748b',
                'icon' => $category instanceof BankCategory ? $category->getIcon() : 'tag',
            ];
        }
        usort($rows, static fn (array $left, array $right): int => $right['amount'] <=> $left['amount']);

        return $rows;
    }

    /**
     * Au-dela de $limit categories, les plus petites sont regroupees dans une part "Autres".
     *
     * @param list<array{label: string, amount: float, color: string, icon: string}> $rows
     *
     * @return list<array{label: string, amount: float, color: string, icon: string}>
     */
    private function groupTopCategories(array $rows, int $limit): array
    {
        if (count($rows) <= $limit + 1) {
            return $rows;
        }

        $top = array_slice($rows, 0, $limit);
        $others = 0.0;
        foreach (array_slice($rows, $limit) as $row) {
            $others += $row['amount'];
        }
        $top[] = ['label' => 'Autres', 'amount' => round($others, 2), 'color' => '#94a3b8', 'icon' => 'ellipsis'];

        return $top;
    }

    /**
     * @param BankRecurringRule[] $rules
     *
     * @return list<BankRecurringRule>
     */
    private function salaryRules(array $rules): array
    {
        return array_values(array_filter($rules, static fn (BankRecurringRule $rule): bool => $rule->isSalaryReference()));
    }

    /**
     * @param BankRecurringRule[] $rules
     *
     * @return list<BankRecurringRule>
     */
    private function incomeRulesAll(array $rules): array
    {
        return array_values(array_filter($rules, static fn (BankRecurringRule $rule): bool => $rule->isIncome()));
    }

    /**
     * Sans repere de salaire: le revenu recurrent mensuel le plus eleve, comme les periodes de paie (BankPayPeriods);
     * sans revenu mensuel, tous les revenus recurrents (le plus proche l'emporte).
     *
     * @param BankRecurringRule[] $rules
     *
     * @return list<BankRecurringRule>
     */
    private function incomeRules(array $rules): array
    {
        $main = BankPayPeriods::fallbackIncomeRule($rules);

        return $main !== null ? [$main] : $this->incomeRulesAll($rules);
    }

    /**
     * @param list<BankRecurringRule> $rules
     *
     * @return list<int>
     */
    private function ids(array $rules): array
    {
        return array_values(array_filter(array_map(static fn (BankRecurringRule $rule): ?int => $rule->getId(), $rules)));
    }
}
