<?php

namespace App\Service;

use App\Entity\BankRecurringRule;
use App\Entity\User;
use App\Form\BankRecurringRuleType;
use App\Repository\BankRecurringRuleRepository;
use App\Repository\BankTransactionRepository;

/**
 * Charges fixes et abonnements: ce que coute et rapporte chaque recurrence, ramene au mois et a l'annee,
 * sa prochaine echeance, et les ecarts entre le montant de la regle et le dernier montant reellement passe.
 */
final class BankFixedChargesService
{
    public function __construct(
        private readonly BankRecurringRuleRepository $ruleRepository,
        private readonly BankTransactionRepository $transactionRepository,
        private readonly BankRecurringSchedule $schedule,
        private readonly BankEncryptionService $encryption,
        private readonly BankAccountManager $accountManager,
        private readonly BankNaturalSorter $sorter,
    ) {
    }

    /**
     * @param array{account?: ?\App\Entity\BankAccount, category?: ?\App\Entity\BankCategory, direction?: ?string} $filters
     *
     * @return array{rows: list<array<string, mixed>>, totals: array<string, float>, by_category: list<array{label: string, color: string, monthly: float, share: float}>, drift_count: int}
     */
    public function overview(User $user, array $filters = [], ?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $allRules = $this->ruleRepository->findActiveForUser($user);
        $ruleIds = array_values(array_filter(array_map(static fn (BankRecurringRule $rule): ?int => $rule->getId(), $allRules)));
        $nextPlanned = $this->transactionRepository->nextPlannedDatesForRules($ruleIds, $today);
        $lastReal = $this->transactionRepository->lastRealAmountsForRules($ruleIds);

        $incomeAll = 0.0;
        foreach ($allRules as $rule) {
            $monthly = $this->schedule->monthlyEquivalent($rule);
            if ($monthly > 0) {
                $incomeAll += $monthly;
            }
        }

        $rows = [];
        $totals = ['income_monthly' => 0.0, 'expense_monthly' => 0.0, 'income_yearly' => 0.0, 'expense_yearly' => 0.0];
        $categories = [];
        $driftCount = 0;
        foreach ($allRules as $rule) {
            if (($filters['account'] ?? null) !== null && $rule->getAccount() !== $filters['account']) {
                continue;
            }
            if (($filters['category'] ?? null) !== null && $rule->getCategory() !== $filters['category']) {
                continue;
            }
            if (($filters['direction'] ?? null) === 'income' && !$rule->isIncome()) {
                continue;
            }
            if (($filters['direction'] ?? null) === 'expense' && $rule->isIncome()) {
                continue;
            }

            $monthly = $this->schedule->monthlyEquivalent($rule);
            $yearly = $this->schedule->yearlyEquivalent($rule);
            $next = isset($nextPlanned[$rule->getId()])
                ? new \DateTimeImmutable($nextPlanned[$rule->getId()])
                : $this->schedule->firstAfter($rule, $today);

            // Ecart entre la regle et la realite: dernier montant reellement passe different du montant prevu.
            $last = $lastReal[$rule->getId()] ?? null;
            $drift = null;
            if ($last !== null && abs($last['amount'] - $rule->getAmount()) > 0.005) {
                $drift = round(abs($last['amount']) - abs($rule->getAmount()), 2);
                ++$driftCount;
            }

            $rows[] = [
                'rule' => $rule,
                'label' => $this->encryption->decrypt($rule->getEncryptedLabel()),
                'account_name' => $rule->getAccount() !== null ? $this->accountManager->displayName($rule->getAccount()) : '',
                'category' => $rule->getCategory(),
                'amount' => $rule->getAmount(),
                'is_income' => $rule->isIncome(),
                'frequency_label' => $this->frequencyLabel($rule),
                'monthly' => $monthly,
                'yearly' => $yearly,
                'income_share' => !$rule->isIncome() && $incomeAll > 0 ? round(abs($monthly) / $incomeAll * 100, 1) : null,
                'next_date' => $next,
                'last_real' => $last,
                'drift' => $drift,
            ];

            if ($rule->isIncome()) {
                $totals['income_monthly'] += $monthly;
                $totals['income_yearly'] += $yearly;
            } else {
                $totals['expense_monthly'] += abs($monthly);
                $totals['expense_yearly'] += abs($yearly);
                $key = $rule->getCategory()?->getId() ?? 0;
                $categories[$key] ??= ['label' => $rule->getCategory()?->getName() ?? 'Sans catégorie', 'color' => $rule->getCategory()?->getColor() ?? '#64748b', 'monthly' => 0.0];
                $categories[$key]['monthly'] += abs($monthly);
            }
        }

        $totals = array_map(static fn (float $value): float => round($value, 2), $totals);
        $totals['net_monthly'] = round($totals['income_monthly'] - $totals['expense_monthly'], 2);
        $totals['income_all'] = round($incomeAll, 2);
        $totals['expense_share'] = $incomeAll > 0 ? round($totals['expense_monthly'] / $incomeAll * 100, 1) : 0.0;

        $byCategory = array_values($categories);
        usort($byCategory, static fn (array $left, array $right): int => $right['monthly'] <=> $left['monthly']);
        foreach ($byCategory as $index => $category) {
            $byCategory[$index]['monthly'] = round($category['monthly'], 2);
            $byCategory[$index]['share'] = $totals['expense_monthly'] > 0 ? round($category['monthly'] / $totals['expense_monthly'] * 100, 1) : 0.0;
        }

        return [
            'rows' => $this->sorter->sort($rows, static fn (array $row): string => $row['label']),
            'totals' => $totals,
            'by_category' => $byCategory,
            'drift_count' => $driftCount,
        ];
    }

    public function frequencyLabel(BankRecurringRule $rule): string
    {
        if ($rule->getFrequency() === BankRecurringRule::FREQUENCY_MONTHLY) {
            return sprintf('Le %d du mois', (int) $rule->getStartDate()->format('j'));
        }

        return BankRecurringRuleType::FREQUENCIES[$rule->getFrequency()] ?? $rule->getFrequency();
    }
}
