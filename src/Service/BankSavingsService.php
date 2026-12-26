<?php

namespace App\Service;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\BankGoal;
use App\Entity\User;
use App\Repository\BankAccountRepository;
use App\Repository\BankCategoryRepository;
use App\Repository\BankReportingRepository;

/**
 * Epargne et objectifs: taux d'epargne, matelas de securite, rythme et date d'atteinte des objectifs.
 *
 * Tous les chiffres portent sur des mois termines (le mois en cours, incomplet, est ecarte) et sur
 * les operations realisees.
 */
final class BankSavingsService
{
    public const WINDOW_MONTHS = 6;

    public function __construct(
        private readonly BankAccountRepository $accountRepository,
        private readonly BankCategoryRepository $categoryRepository,
        private readonly BankReportingRepository $reporting,
        private readonly BankGoalCalculator $goalCalculator,
    ) {
    }

    /**
     * @return array{months: list<array{month: string, income: float, expense: float, saved: float, rate: ?float}>, window: int, average_income: float, average_expense: float, average_saved: float, saving_rate: ?float, savings_balance: float, savings_accounts: int, months_covered: ?float, account_pace: array<int, float>}
     */
    public function overview(User $user, ?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $to = $today->modify('last day of previous month');
        $from = $today->modify('first day of this month')->modify('-' . self::WINDOW_MONTHS . ' months');
        $firstData = $this->reporting->firstRealMonth($user);
        if ($firstData !== null && $firstData > $from->format('Y-m')) {
            // Le premier mois de suivi est rarement complet: le calcul commence au mois suivant.
            $from = (new \DateTimeImmutable($firstData . '-01'))->modify('+1 month');
        }

        // Les depenses classees "Epargne" sont de l'argent mis de cote, pas de l'argent depense.
        $savingCategories = [];
        foreach ($this->categoryRepository->findBy(['user' => $user]) as $category) {
            if ($category->getBudgetFamily() === BankCategory::FAMILY_SAVING) {
                $savingCategories[(int) $category->getId()] = true;
            }
        }

        $byMonth = [];
        if ($from <= $to) {
            for ($month = $from; $month <= $to; $month = $month->modify('+1 month')) {
                $byMonth[$month->format('Y-m')] = ['month' => $month->format('Y-m'), 'income' => 0.0, 'expense' => 0.0, 'regular_income' => 0.0, 'regular_expense' => 0.0];
            }
            foreach ($this->reporting->monthlyCategoryTotals($user, $from, $to) as $row) {
                if (!isset($byMonth[$row['month']])) {
                    continue;
                }
                $byMonth[$row['month']]['income'] += $row['income'];
                $byMonth[$row['month']]['regular_income'] += $row['income'] - $row['exceptional_income'];
                if (!isset($savingCategories[$row['category_id'] ?? 0])) {
                    $byMonth[$row['month']]['expense'] += $row['expense'];
                    $byMonth[$row['month']]['regular_expense'] += $row['expense'] - $row['exceptional_expense'];
                }
            }
        }

        $months = [];
        $income = 0.0;
        $expense = 0.0;
        foreach ($byMonth as $row) {
            $saved = round($row['income'] - $row['expense'], 2);
            $months[] = [
                'month' => $row['month'],
                'income' => round($row['income'], 2),
                'expense' => round($row['expense'], 2),
                'saved' => $saved,
                'rate' => $row['income'] > 0 ? round($saved / $row['income'] * 100, 1) : null,
            ];
            // Les moyennes ecartent les operations exceptionnelles; le detail par mois, lui, garde tout.
            $income += $row['regular_income'];
            $expense += $row['regular_expense'];
        }
        $count = max(1, count($months));
        $averageExpense = round($expense / $count, 2);

        // Matelas: somme des soldes des comptes d'epargne.
        $sums = $this->reporting->realSumsByAccount($user);
        $savingsBalance = 0.0;
        $savingsAccounts = 0;
        $accountPace = [];
        $monthlyNet = $from <= $to ? $this->reporting->monthlyNetByAccount($user, $from, $to) : [];
        foreach ($this->accountRepository->findActiveForUser($user) as $account) {
            if ($account->isLoan()) {
                continue;
            }
            if ($account->getType() === BankAccount::TYPE_SAVINGS) {
                $savingsBalance += $account->getInitialBalance() + ($sums[(int) $account->getId()] ?? 0.0);
                ++$savingsAccounts;
            }
            if ($months !== []) {
                $accountPace[(int) $account->getId()] = round(array_sum($monthlyNet[(int) $account->getId()] ?? []) / count($months), 2);
            }
        }

        return [
            'months' => $months,
            'window' => count($months),
            'average_income' => round($income / $count, 2),
            'average_expense' => $averageExpense,
            'average_saved' => round(($income - $expense) / $count, 2),
            'saving_rate' => $income > 0 ? round(($income - $expense) / $income * 100, 1) : null,
            'savings_balance' => round($savingsBalance, 2),
            'savings_accounts' => $savingsAccounts,
            'months_covered' => $savingsAccounts > 0 && $averageExpense > 0 ? round($savingsBalance / $averageExpense, 1) : null,
            'account_pace' => $accountPace,
        ];
    }

    /**
     * Objectifs avec leur rythme et leur date d'atteinte estimee.
     * Le rythme n'est connu que pour un objectif lie a un compte: c'est la progression moyenne
     * du solde de ce compte sur les mois termines.
     *
     * @param BankGoal[]            $goals
     * @param array<string, mixed>  $overview resultat de overview()
     *
     * @return list<array<string, mixed>>
     */
    public function goalRows(array $goals, array $overview, ?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $rows = [];
        foreach ($this->goalCalculator->rows($goals, $today) as $row) {
            $account = $row['goal']->getLinkedAccount();
            $pace = $account !== null ? ($overview['account_pace'][(int) $account->getId()] ?? null) : null;
            $eta = null;
            if (!$row['achieved'] && $pace !== null && $pace > 0) {
                $monthsNeeded = (int) ceil($row['remaining'] / $pace);
                if ($monthsNeeded <= 1200) {
                    $eta = $today->modify('first day of this month')->modify('+' . $monthsNeeded . ' months');
                }
            }
            $targetDate = $row['goal']->getTargetDate() !== null ? \DateTimeImmutable::createFromInterface($row['goal']->getTargetDate()) : null;
            $rows[] = $row + [
                'pace' => $pace,
                'eta' => $eta,
                'on_track' => $eta !== null && $targetDate !== null ? $eta <= $targetDate : null,
            ];
        }

        return $rows;
    }
}
