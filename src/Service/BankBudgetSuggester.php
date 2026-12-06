<?php

namespace App\Service;

use App\Entity\BankBudget;
use App\Entity\BankCategory;
use App\Entity\User;
use App\Repository\BankBudgetRepository;
use App\Repository\BankCategoryRepository;
use App\Repository\BankReportingRepository;

/**
 * Propose un budget mensuel par categorie de depense, a partir de ce qui a ete depense en moyenne sur
 * les derniers mois termines (operations exceptionnelles ecartees). Rien n'est cree sans validation.
 */
final class BankBudgetSuggester
{
    private const MONTHS = 3;

    public function __construct(
        private readonly BankReportingRepository $reporting,
        private readonly BankCategoryRepository $categoryRepository,
        private readonly BankBudgetRepository $budgetRepository,
        private readonly BankNaturalSorter $sorter,
    ) {
    }

    /**
     * @return array{rows: list<array{category: BankCategory, average: float, suggested: float}>, months: int, from: ?\DateTimeImmutable, to: ?\DateTimeImmutable}
     */
    public function suggestions(User $user, ?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $first = $this->reporting->firstRealDate($user);
        $to = $today->modify('first day of this month')->modify('-1 day');
        $from = $to->modify('first day of this month')->modify('-' . (self::MONTHS - 1) . ' months');
        if ($first !== null) {
            $from = max($from, $first->format('j') === '1' ? $first : $first->modify('first day of next month'));
        }
        if ($first === null || $from > $to) {
            return ['rows' => [], 'months' => 0, 'from' => null, 'to' => null];
        }
        $months = ((int) $to->format('Y') - (int) $from->format('Y')) * 12 + (int) $to->format('n') - (int) $from->format('n') + 1;

        $budgeted = [];
        foreach ($this->budgetRepository->findActiveForUser($user) as $budget) {
            if ($budget->getPeriodType() === BankBudget::PERIOD_MONTH && $budget->getCategory() !== null) {
                $budgeted[(int) $budget->getCategory()->getId()] = true;
            }
        }
        $totals = [];
        foreach ($this->reporting->monthlyCategoryTotals($user, $from, $to) as $row) {
            if ($row['category_id'] !== null) {
                $totals[$row['category_id']] = ($totals[$row['category_id']] ?? 0.0) + $row['expense'] - $row['exceptional_expense'];
            }
        }
        $rows = [];
        foreach ($this->categoryRepository->findBy(['user' => $user, 'archivedAt' => null, 'type' => BankCategory::TYPE_EXPENSE]) as $category) {
            $average = round(($totals[(int) $category->getId()] ?? 0.0) / $months, 2);
            // « À classer » n'est pas un poste de depense: lui fixer un plafond n'aurait pas de sens.
            if ($average < 1.0 || isset($budgeted[(int) $category->getId()]) || BankCategoryKeywords::isCatchAll($category->getName())) {
                continue;
            }
            // Arrondi a la dizaine superieure: un plafond se retient mieux en chiffres ronds.
            $rows[] = ['category' => $category, 'average' => $average, 'suggested' => (float) (ceil($average / 10) * 10)];
        }

        return [
            'rows' => $this->sorter->sort($rows, static fn (array $row): string => $row['category']->getName()),
            'months' => $months,
            'from' => $from,
            'to' => $to,
        ];
    }
}
