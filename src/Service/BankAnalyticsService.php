<?php

namespace App\Service;

use App\Entity\BankCategory;
use App\Entity\User;
use App\Repository\BankCategoryRepository;
use App\Repository\BankReportingRepository;
use App\Repository\BankTransactionRepository;

/**
 * Analyses du module Bank: revenus contre depenses, categories entre elles, periode contre periode,
 * reel contre budget, bilan mensuel et repartition besoins / envies / epargne.
 *
 * Tout repose sur les operations realisees, agregees par mois et par categorie en une requete.
 * Un mois en cours est toujours signale: il est incomplet et ne se compare pas a un mois termine.
 */
final class BankAnalyticsService
{
    public const UNCATEGORIZED = 'Sans catégorie';

    /** Couleurs des series fixes (palette de reference adaptee aux daltonismes, sur fond clair). */
    public const COLOR_INCOME = '#257de0';
    public const COLOR_EXPENSE = '#f47230';
    public const COLOR_NEUTRAL = '#334155';
    public const COLOR_PREVIOUS = '#9dc8f7';
    private const COLOR_OTHERS = '#94a3b8';

    private const MAX_SERIES = 7;

    public function __construct(
        private readonly BankReportingRepository $reporting,
        private readonly BankCategoryRepository $categoryRepository,
        private readonly BankTransactionRepository $transactionRepository,
        private readonly BankBudgetCalculator $budgetCalculator,
        private readonly BankEncryptionService $encryption,
        private readonly BankNaturalSorter $sorter,
    ) {
    }

    /**
     * Categories entre elles: montants empiles par mois, et cumul sur la periode.
     *
     * @param list<int>|null $accountIds
     * @param list<int>      $categoryIds categories retenues (vide: les plus importantes de la periode)
     * @param string            $direction    "expense" ou "income"
     * @param list<string>|null $periodStarts debuts de periode de paie (null: mois civils)
     *
     * @return array{series: list<array<string, mixed>>, rows: list<array<string, mixed>>, total: float, chart: array<string, mixed>, cumulative_chart: array<string, mixed>}
     */
    public function stacked(User $user, \DateTimeImmutable $from, \DateTimeImmutable $to, ?array $accountIds = null, array $categoryIds = [], string $direction = 'expense', ?array $periodStarts = null): array
    {
        $months = $this->keys($from, $to, $periodStarts);
        $categories = $this->categoryIndex($user);
        $byCategory = [];
        foreach ($this->reporting->monthlyCategoryTotals($user, $from, $to, $accountIds, $periodStarts) as $row) {
            $amount = $row[$direction];
            if ($amount <= 0.0 || !in_array($row['month'], $months, true)) {
                continue;
            }
            $key = $row['category_id'] ?? 0;
            $byCategory[$key][$row['month']] = ($byCategory[$key][$row['month']] ?? 0.0) + $amount;
        }

        $totals = array_map(static fn (array $values): float => array_sum($values), $byCategory);
        arsort($totals);

        // Series affichees: la selection, sinon les plus fortes; le reste est regroupe dans "Autres".
        $selected = $categoryIds !== [] ? array_values(array_intersect(array_keys($totals), $categoryIds)) : array_slice(array_keys($totals), 0, self::MAX_SERIES);
        $selected = array_slice($selected, 0, self::MAX_SERIES);
        $series = [];
        foreach ($selected as $key) {
            $category = $categories[$key] ?? null;
            $series[] = [
                'id' => $key,
                'label' => $category?->getName() ?? self::UNCATEGORIZED,
                'color' => $category?->getColor() ?? '#64748b',
                'data' => array_map(static fn (string $month): float => round($byCategory[$key][$month] ?? 0.0, 2), $months),
                'total' => round($totals[$key], 2),
            ];
        }
        if ($categoryIds === [] && count($totals) > count($selected)) {
            $others = array_fill_keys($months, 0.0);
            foreach ($byCategory as $key => $values) {
                if (in_array($key, $selected, true)) {
                    continue;
                }
                foreach ($values as $month => $amount) {
                    $others[$month] += $amount;
                }
            }
            $series[] = ['id' => null, 'label' => 'Autres', 'color' => self::COLOR_OTHERS, 'data' => array_map(static fn (float $value): float => round($value, 2), array_values($others)), 'total' => round(array_sum($others), 2)];
        }

        $rows = [];
        $cumulative = [];
        $running = 0.0;
        foreach ($months as $index => $month) {
            $total = 0.0;
            foreach ($series as $serie) {
                $total += $serie['data'][$index];
            }
            $running = round($running + $total, 2);
            $cumulative[] = $running;
            $rows[] = ['month' => $month, 'label' => $this->monthLabel($month), 'total' => round($total, 2), 'cumulative' => $running, 'partial' => $this->isPartial($month, $periodStarts)];
        }
        $labels = array_column($rows, 'label');
        $partial = $rows !== [] && $rows[count($rows) - 1]['partial'];

        return [
            'series' => $series,
            'rows' => $rows,
            'total' => $running,
            'chart' => [
                'type' => 'bar',
                'stacked' => true,
                'labels' => $labels,
                'partialLast' => $partial,
                'datasets' => array_map(static fn (array $serie): array => ['label' => $serie['label'], 'data' => $serie['data'], 'color' => $serie['color']], $series),
            ],
            'cumulative_chart' => [
                'type' => 'line',
                'labels' => $labels,
                'partialLast' => $partial,
                'area' => true,
                'datasets' => [['label' => $direction === 'expense' ? 'Dépenses cumulées' : 'Revenus cumulés', 'data' => $cumulative, 'color' => $direction === 'expense' ? self::COLOR_EXPENSE : self::COLOR_INCOME]],
            ],
        ];
    }

    /**
     * Periode contre periode, categorie par categorie.
     *
     * @param array{0: \DateTimeImmutable, 1: \DateTimeImmutable} $current
     * @param array{0: \DateTimeImmutable, 1: \DateTimeImmutable} $previous
     * @param list<int>|null                                       $accountIds
     * @param list<int>                                            $categoryIds
     *
     * @return array{rows: list<array<string, mixed>>, totals: array<string, mixed>, chart: array<string, mixed>}
     */
    public function compare(User $user, array $current, array $previous, ?array $accountIds = null, array $categoryIds = [], string $direction = 'expense'): array
    {
        $categories = $this->categoryIndex($user);
        $sum = function (array $period) use ($user, $accountIds, $direction): array {
            $totals = [];
            foreach ($this->reporting->monthlyCategoryTotals($user, $period[0], $period[1], $accountIds) as $row) {
                $key = $row['category_id'] ?? 0;
                $totals[$key] = ($totals[$key] ?? 0.0) + $row[$direction];
            }

            return $totals;
        };
        // La requete agrege par mois entier: les periodes comparees sont donc des mois complets.
        $now = $sum($current);
        $before = $sum($previous);

        $rows = [];
        foreach (array_unique(array_merge(array_keys($now), array_keys($before))) as $key) {
            if ($categoryIds !== [] && !in_array($key, $categoryIds, true)) {
                continue;
            }
            $a = round($now[$key] ?? 0.0, 2);
            $b = round($before[$key] ?? 0.0, 2);
            if ($a <= 0.0 && $b <= 0.0) {
                continue;
            }
            $category = $categories[$key] ?? null;
            $rows[] = [
                'id' => $key,
                'label' => $category?->getName() ?? self::UNCATEGORIZED,
                'color' => $category?->getColor() ?? '#64748b',
                'icon' => $category?->getIcon() ?? 'tag',
                'current' => $a,
                'previous' => $b,
                'delta' => round($a - $b, 2),
                'delta_rate' => $b > 0 ? round(($a - $b) / $b * 100, 1) : null,
            ];
        }
        usort($rows, static fn (array $left, array $right): int => max($right['current'], $right['previous']) <=> max($left['current'], $left['previous']));

        $totalNow = round(array_sum(array_column($rows, 'current')), 2);
        $totalBefore = round(array_sum(array_column($rows, 'previous')), 2);
        $top = array_slice($rows, 0, 12);

        return [
            'rows' => $rows,
            'totals' => [
                'current' => $totalNow,
                'previous' => $totalBefore,
                'delta' => round($totalNow - $totalBefore, 2),
                'delta_rate' => $totalBefore > 0 ? round(($totalNow - $totalBefore) / $totalBefore * 100, 1) : null,
            ],
            'chart' => [
                'type' => 'bar',
                'horizontal' => true,
                'labels' => array_column($top, 'label'),
                'datasets' => [
                    ['label' => 'Période de référence', 'data' => array_column($top, 'previous'), 'color' => self::COLOR_PREVIOUS],
                    ['label' => 'Période étudiée', 'data' => array_column($top, 'current'), 'color' => self::COLOR_INCOME],
                ],
            ],
        ];
    }

    /**
     * Reel contre budget: les budgets mensuels sur les derniers mois, et la periode en cours de chaque budget.
     *
     * @return array{current: list<array<string, mixed>>, history: list<array<string, mixed>>, months: list<string>}
     */
    public function budgets(User $user, int $months = 6, ?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $from = $today->modify('first day of this month')->modify('-' . ($months - 1) . ' months');
        $monthKeys = $this->months($from, $today);
        $spent = [];
        foreach ($this->reporting->monthlyCategoryTotals($user, $from, $today) as $row) {
            if ($row['category_id'] !== null) {
                $spent[$row['category_id']][$row['month']] = $row['expense'];
            }
        }

        $current = $this->budgetCalculator->rows($user, $today);
        $history = [];
        foreach ($current as $row) {
            $budget = $row['budget'];
            if ($budget->getPeriodType() !== \App\Entity\BankBudget::PERIOD_MONTH || $budget->getCategory() === null) {
                continue;
            }
            $cells = [];
            foreach ($monthKeys as $month) {
                $value = round($spent[$budget->getCategory()->getId()][$month] ?? 0.0, 2);
                $cells[] = ['month' => $month, 'spent' => $value, 'over' => $value > $budget->getAmount(), 'rate' => $budget->getAmount() > 0 ? round($value / $budget->getAmount() * 100, 1) : 0.0];
            }
            $history[] = ['budget' => $budget, 'cells' => $cells, 'over_count' => count(array_filter($cells, static fn (array $cell): bool => $cell['over']))];
        }

        return ['current' => $current, 'history' => $history, 'months' => array_map(fn (string $month): string => $this->monthLabel($month), $monthKeys)];
    }

    /**
     * Bilan d'un mois: revenus, depenses, epargne degagee, categories comparees au mois precedent
     * et a la moyenne des six mois precedents, plus grosses depenses.
     *
     * @return array<string, mixed>
     */
    public function monthlyReport(User $user, \DateTimeImmutable $month, ?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $first = $month->modify('first day of this month')->setTime(0, 0);
        $last = $first->modify('last day of this month');
        $historyFrom = $first->modify('-6 months');
        $key = $first->format('Y-m');
        $previousKey = $first->modify('-1 month')->format('Y-m');
        $firstData = $this->reporting->firstRealMonth($user);
        // Les moyennes ne retiennent que des mois entierement suivis: le mois de debut du suivi en est exclu, sauf s'il
        // a commence le premier du mois.
        $firstDate = $this->reporting->firstRealDate($user);
        $firstComplete = $firstDate === null ? null : ($firstDate->format('j') === '1' ? $firstDate : $firstDate->modify('first day of next month'))->format('Y-m');

        $categories = $this->categoryIndex($user);
        $byCategory = [];
        $totals = [];
        foreach ($this->reporting->monthlyCategoryTotals($user, $historyFrom, $last) as $row) {
            $id = $row['category_id'] ?? 0;
            // "regular": hors operations exceptionnelles, pour les moyennes.
            $regular = ['income' => $row['income'] - $row['exceptional_income'], 'expense' => $row['expense'] - $row['exceptional_expense']];
            $byCategory[$id][$row['month']] = ['income' => $row['income'], 'expense' => $row['expense'], 'regular' => $regular];
            $totals[$row['month']] ??= ['income' => 0.0, 'expense' => 0.0, 'regular_income' => 0.0, 'regular_expense' => 0.0];
            $totals[$row['month']]['income'] += $row['income'];
            $totals[$row['month']]['expense'] += $row['expense'];
            $totals[$row['month']]['regular_income'] += $regular['income'];
            $totals[$row['month']]['regular_expense'] += $regular['expense'];
        }

        // Mois de comparaison: les six precedents, a partir du premier mois suivi.
        $historyMonths = array_values(array_filter(
            $this->months($historyFrom, $first->modify('-1 day')),
            static fn (string $candidate): bool => $firstComplete !== null && $candidate >= $firstComplete,
        ));
        $historyCount = count($historyMonths);

        $rows = ['expense' => [], 'income' => []];
        foreach ($byCategory as $id => $values) {
            foreach (['expense', 'income'] as $direction) {
                $amount = round($values[$key][$direction] ?? 0.0, 2);
                $previous = round($values[$previousKey][$direction] ?? 0.0, 2);
                $average = 0.0;
                foreach ($historyMonths as $historyMonth) {
                    $average += $values[$historyMonth]['regular'][$direction] ?? 0.0;
                }
                $average = $historyCount > 0 ? round($average / $historyCount, 2) : null;
                if ($amount <= 0.0 && $previous <= 0.0) {
                    continue;
                }
                $category = $categories[$id] ?? null;
                $rows[$direction][] = [
                    'label' => $category?->getName() ?? self::UNCATEGORIZED,
                    'color' => $category?->getColor() ?? '#64748b',
                    'icon' => $category?->getIcon() ?? 'tag',
                    'amount' => $amount,
                    'previous' => $previous,
                    'delta' => round($amount - $previous, 2),
                    'average' => $average,
                    'delta_average' => $average !== null ? round($amount - $average, 2) : null,
                ];
            }
        }
        foreach ($rows as $direction => $list) {
            usort($list, static fn (array $left, array $right): int => $right['amount'] <=> $left['amount']);
            $rows[$direction] = $list;
        }

        $income = round($totals[$key]['income'] ?? 0.0, 2);
        $expense = round($totals[$key]['expense'] ?? 0.0, 2);
        $previousIncome = round($totals[$previousKey]['income'] ?? 0.0, 2);
        $previousExpense = round($totals[$previousKey]['expense'] ?? 0.0, 2);
        $averageExpense = null;
        $averageIncome = null;
        if ($historyCount > 0) {
            $averageExpense = round(array_sum(array_map(static fn (string $m): float => $totals[$m]['regular_expense'] ?? 0.0, $historyMonths)) / $historyCount, 2);
            $averageIncome = round(array_sum(array_map(static fn (string $m): float => $totals[$m]['regular_income'] ?? 0.0, $historyMonths)) / $historyCount, 2);
        }

        $largest = [];
        foreach ($this->transactionRepository->findLargestExpenses($user, $first, $last, 8) as $transaction) {
            $largest[] = [
                'transaction' => $transaction,
                'label' => $this->encryption->decrypt($transaction->getEncryptedLabel()),
                'amount' => $transaction->getAbsoluteAmount(),
                'category' => $transaction->getCategory(),
            ];
        }

        return [
            'month' => $first,
            'is_partial' => $last >= $today,
            'has_previous' => $firstData !== null && $previousKey >= $firstData,
            'history_count' => $historyCount,
            'income' => $income,
            'expense' => $expense,
            'saved' => round($income - $expense, 2),
            'saving_rate' => $income > 0 ? round(($income - $expense) / $income * 100, 1) : null,
            'previous_income' => $previousIncome,
            'previous_expense' => $previousExpense,
            'average_income' => $averageIncome,
            'average_expense' => $averageExpense,
            'expense_rows' => $rows['expense'],
            'income_rows' => $rows['income'],
            'largest' => $largest,
            'family_split' => $this->familySplit($user, $first, $last),
        ];
    }

    /**
     * Repartition besoins / envies / epargne des depenses realisees, rapportee aux revenus (repere 50/30/20).
     * L'epargne additionne les categories classees "Epargne" et ce qui n'a pas ete depense.
     *
     * @return array{income: float, families: array<string, array{label: string, amount: float, share: ?float, target: float}>, unclassified: float, unclassified_categories: list<array{category: ?BankCategory, amount: float}>, leftover: float}
     */
    public function familySplit(User $user, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $categories = $this->categoryIndex($user);
        $income = 0.0;
        $amounts = [BankCategory::FAMILY_NEED => 0.0, BankCategory::FAMILY_WANT => 0.0, BankCategory::FAMILY_SAVING => 0.0];
        $unclassified = [];
        foreach ($this->reporting->monthlyCategoryTotals($user, $from, $to) as $row) {
            $income += $row['income'];
            if ($row['expense'] <= 0.0) {
                continue;
            }
            $id = $row['category_id'] ?? 0;
            $family = ($categories[$id] ?? null)?->getBudgetFamily();
            if ($family !== null) {
                $amounts[$family] += $row['expense'];
            } else {
                $unclassified[$id] = ($unclassified[$id] ?? 0.0) + $row['expense'];
            }
        }

        $spent = $amounts[BankCategory::FAMILY_NEED] + $amounts[BankCategory::FAMILY_WANT] + $amounts[BankCategory::FAMILY_SAVING] + array_sum($unclassified);
        $leftover = round($income - $spent, 2);
        $amounts[BankCategory::FAMILY_SAVING] += max(0.0, $leftover);

        $targets = [BankCategory::FAMILY_NEED => 50.0, BankCategory::FAMILY_WANT => 30.0, BankCategory::FAMILY_SAVING => 20.0];
        $families = [];
        foreach (BankCategory::FAMILIES as $family => $label) {
            $families[$family] = [
                'label' => $label,
                'amount' => round($amounts[$family], 2),
                'share' => $income > 0 ? round($amounts[$family] / $income * 100, 1) : null,
                'target' => $targets[$family],
            ];
        }

        arsort($unclassified);
        $unclassifiedRows = [];
        foreach ($unclassified as $id => $amount) {
            $unclassifiedRows[] = ['category' => $categories[$id] ?? null, 'amount' => round($amount, 2)];
        }

        return [
            'income' => round($income, 2),
            'families' => $families,
            'unclassified' => round(array_sum($unclassified), 2),
            'unclassified_categories' => $unclassifiedRows,
            'leftover' => $leftover,
        ];
    }

    /** @return list<BankCategory> categories qui portent au moins une operation realisee, triees par nom */
    public function categoriesWithData(User $user): array
    {
        return $this->sorter->sort($this->categoryRepository->findActiveWithRealDataForUser($user), static fn (BankCategory $category): string => $category->getName());
    }

    /**
     * @return list<string> mois Y-m couverts par la periode
     */
    public function months(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $months = [];
        $cursor = $from->modify('first day of this month')->setTime(0, 0);
        $end = $to->modify('first day of this month')->setTime(0, 0);
        for ($guard = 0; $cursor <= $end && $guard < 240; ++$guard, $cursor = $cursor->modify('+1 month')) {
            $months[] = $cursor->format('Y-m');
        }

        return $months;
    }

    /** @return array<int, BankCategory> toutes les categories de l'utilisateur, archivees comprises, par identifiant */
    private function categoryIndex(User $user): array
    {
        $index = [];
        foreach ($this->categoryRepository->findBy(['user' => $user]) as $category) {
            $index[(int) $category->getId()] = $category;
        }

        return $index;
    }

    /**
     * Revenus contre depenses, periode par periode (mois civil, ou de paie a paie avec $periodStarts).
     *
     * "Revenus" = entrees de nature revenu. Les emprunts recus et les retraits d'epargne sont des
     * "financements", montres a part. Les remboursements sont deja deduits des depenses.
     * Les moyennes portent sur les periodes terminees, operations exceptionnelles ecartees.
     *
     * @param list<int>|null    $accountIds
     * @param list<string>|null $periodStarts debuts de periode de paie (null: mois civils)
     *
     * @return array{rows: list<array<string, mixed>>, totals: array<string, mixed>, chart: array<string, mixed>, cumulative_chart: array<string, mixed>}
     */
    public function flows(User $user, \DateTimeImmutable $from, \DateTimeImmutable $to, ?array $accountIds = null, ?array $periodStarts = null, ?int $memberId = null, bool $householdOnly = false): array
    {
        $keys = $this->keys($from, $to, $periodStarts);
        $empty = ['income' => 0.0, 'expense' => 0.0, 'funding' => 0.0, 'exceptional_income' => 0.0, 'exceptional_expense' => 0.0];
        $byKey = array_fill_keys($keys, $empty);
        foreach ($this->reporting->monthlyCategoryTotals($user, $from, $to, $accountIds, $periodStarts, $memberId, $householdOnly) as $row) {
            if (!isset($byKey[$row['month']])) {
                continue;
            }
            foreach (array_keys($empty) as $measure) {
                $byKey[$row['month']][$measure] += $row[$measure];
            }
        }

        $rows = [];
        $cumulative = 0.0;
        $totals = ['income' => 0.0, 'expense' => 0.0, 'funding' => 0.0];
        $regular = ['income' => 0.0, 'expense' => 0.0, 'count' => 0];
        // Le mois ou le suivi a commence n'est complet que s'il a commence le premier: sinon il est ecarte des
        // moyennes.
        $firstDate = $this->reporting->firstRealDate($user);
        $startKey = $periodStarts === null && $firstDate !== null && $firstDate->format('j') !== '1' ? $firstDate->format('Y-m') : null;
        foreach ($byKey as $key => $values) {
            $key = (string) $key;
            $net = round($values['income'] - $values['expense'], 2);
            $cumulative = round($cumulative + $net, 2);
            $partial = $this->isPartial($key, $periodStarts);
            $rows[] = [
                'month' => $key,
                'label' => $this->monthLabel($key),
                'income' => round($values['income'], 2),
                'expense' => round($values['expense'], 2),
                'funding' => round($values['funding'], 2),
                'net' => $net,
                'cumulative' => $cumulative,
                'saving_rate' => $values['income'] > 0 ? round($net / $values['income'] * 100, 1) : null,
                'partial' => $partial,
                'tracking_start' => $key === $startKey,
                'exceptional' => round($values['exceptional_income'] + $values['exceptional_expense'], 2),
            ];
            foreach (array_keys($totals) as $measure) {
                $totals[$measure] += $values[$measure];
            }
            if (!$partial && $key !== $startKey) {
                $regular['income'] += $values['income'] - $values['exceptional_income'];
                $regular['expense'] += $values['expense'] - $values['exceptional_expense'];
                ++$regular['count'];
            }
        }
        $totals = [
            'income' => round($totals['income'], 2),
            'expense' => round($totals['expense'], 2),
            'funding' => round($totals['funding'], 2),
            'net' => round($totals['income'] - $totals['expense'], 2),
            'average_income' => $regular['count'] > 0 ? round($regular['income'] / $regular['count'], 2) : null,
            'average_expense' => $regular['count'] > 0 ? round($regular['expense'] / $regular['count'], 2) : null,
            'average_count' => $regular['count'],
            'saving_rate' => $totals['income'] > 0 ? round(($totals['income'] - $totals['expense']) / $totals['income'] * 100, 1) : null,
        ];
        $labels = array_column($rows, 'label');
        $partial = $rows !== [] && $rows[count($rows) - 1]['partial'];

        return [
            'rows' => $rows,
            'totals' => $totals,
            'chart' => [
                'type' => 'bar',
                'labels' => $labels,
                'partialLast' => $partial,
                'datasets' => [
                    ['label' => 'Revenus', 'data' => array_column($rows, 'income'), 'color' => self::COLOR_INCOME],
                    ['label' => 'Dépenses', 'data' => array_column($rows, 'expense'), 'color' => self::COLOR_EXPENSE],
                    ['label' => 'Résultat', 'data' => array_column($rows, 'net'), 'color' => self::COLOR_NEUTRAL, 'kind' => 'line'],
                ],
            ],
            'cumulative_chart' => [
                'type' => 'line',
                'labels' => $labels,
                'partialLast' => $partial,
                'area' => true,
                'datasets' => [
                    ['label' => 'Résultat cumulé sur la période', 'data' => array_column($rows, 'cumulative'), 'color' => self::COLOR_INCOME],
                ],
            ],
        ];
    }

    /**
     * Cles des periodes couvertes: mois "Y-m", ou debuts de periode de paie "Y-m-d".
     *
     * @param list<string>|null $periodStarts
     *
     * @return list<string>
     */
    public function keys(\DateTimeImmutable $from, \DateTimeImmutable $to, ?array $periodStarts = null): array
    {
        if ($periodStarts === null) {
            return $this->months($from, $to);
        }

        return array_values(array_filter($periodStarts, static fn (string $start): bool => $start >= $from->format('Y-m-d') && $start <= $to->format('Y-m-d')));
    }

    /** Libelle d'une periode: "nov. 26" pour un mois, "25 nov. 26" pour une periode de paie. */
    public function monthLabel(string $key): string
    {
        static $names = ['01' => 'janv.', '02' => 'févr.', '03' => 'mars', '04' => 'avr.', '05' => 'mai', '06' => 'juin', '07' => 'juil.', '08' => 'août', '09' => 'sept.', '10' => 'oct.', '11' => 'nov.', '12' => 'déc.'];
        $label = ($names[substr($key, 5, 2)] ?? substr($key, 5, 2)) . ' ' . substr($key, 2, 2);

        return strlen($key) === 10 ? (int) substr($key, 8, 2) . ' ' . $label : $label;
    }

    /**
     * Vrai pour la periode en cours, encore incomplete.
     *
     * @param list<string>|null $periodStarts
     */
    private function isPartial(string $key, ?array $periodStarts): bool
    {
        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');
        if ($periodStarts === null) {
            return $key === substr($today, 0, 7);
        }
        $current = null;
        foreach ($periodStarts as $start) {
            if ($start <= $today) {
                $current = $start;
            }
        }

        return $key === $current;
    }
}
