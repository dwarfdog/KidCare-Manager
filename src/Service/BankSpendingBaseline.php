<?php

namespace App\Service;

use App\Entity\BankAccount;
use App\Entity\User;
use App\Repository\BankAnticipatedChargeRepository;
use App\Repository\BankReportingRepository;

/**
 * Niveau habituel des depenses courantes: tout ce qui n'est ni une recurrence ni une echeance de pret,
 * operations exceptionnelles ecartees, en moyenne mensuelle sur les derniers mois complets; et, en regard,
 * les entrees non recurrentes qui les ont financees (revenus irreguliers, emprunts recus, retraits d'epargne).
 *
 * Deux precisions pour le scenario de la tresorerie a venir:
 * - une charge anticipee creee apres ces mois est deja reservee dans les previsions: ce qu'elle aurait reserve
 *   pendant ces mois sort de la moyenne, sans depasser ce qui a ete depense dans sa categorie;
 * - la part payee a la nounou est donnee a part, pour ne pas la compter deux fois les mois ou un versement est attendu.
 */
final class BankSpendingBaseline
{
    public function __construct(
        private readonly BankReportingRepository $reporting,
        private readonly BankAnticipatedChargeRepository $charges,
        private readonly BankAnticipatedChargeReader $chargeReader,
    ) {
    }

    /**
     * @param list<BankAccount>|null $accounts comptes retenus (null: tous)
     *
     * @return array{expense: float, income: float, funding: float, months: int, from: ?\DateTimeImmutable, to: ?\DateTimeImmutable, anticipated: float, anticipated_labels: list<string>, uncategorized_labels: list<string>, nanny: float}
     */
    public function monthly(User $user, ?array $accounts = null, int $months = 3, ?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $first = $this->reporting->firstRealDate($user);
        $to = $today->modify('first day of this month')->modify('-1 day');
        $from = $to->modify('first day of this month')->modify('-' . (max(1, $months) - 1) . ' months');
        if ($first !== null) {
            // Le mois ou le suivi a commence n'est complet que s'il a commence le premier du mois.
            $firstComplete = $first->format('j') === '1' ? $first : $first->modify('first day of next month');
            $from = max($from, $firstComplete);
        }
        if ($first === null || $from > $to) {
            return ['expense' => 0.0, 'income' => 0.0, 'funding' => 0.0, 'months' => 0, 'from' => null, 'to' => null, 'anticipated' => 0.0, 'anticipated_labels' => [], 'uncategorized_labels' => [], 'nanny' => 0.0];
        }
        $count = ((int) $to->format('Y') - (int) $from->format('Y')) * 12 + (int) $to->format('n') - (int) $from->format('n') + 1;
        $ids = $accounts !== null ? array_map(static fn (BankAccount $account): int => (int) $account->getId(), $accounts) : null;
        $totals = $this->reporting->irregularTotals($user, $from, $to, $ids);
        $detail = $this->reporting->irregularDetail($user, $from, $to, $ids);
        [$removed, $corrected, $uncategorized] = $this->anticipatedShare($user, $from, $to, $ids, $detail['categories'], $today);

        return [
            'expense' => round(max(0.0, $totals['expense'] - $removed) / $count, 2),
            'income' => round($totals['income'] / $count, 2),
            'funding' => round($totals['funding'] / $count, 2),
            'months' => $count,
            'from' => $from,
            'to' => $to,
            'anticipated' => round($removed / $count, 2),
            'anticipated_labels' => $corrected,
            'uncategorized_labels' => $uncategorized,
            'nanny' => round(max(0.0, $detail['nanny']) / $count, 2),
        ];
    }

    /**
     * Ce que les charges anticipees en cours auraient reserve pendant les mois de la moyenne qui finissent avant leur
     * date de debut: une mensuelle chaque mois, une annuelle seulement dans son mois. Pour chaque mois et chaque
     * categorie, le retrait ne depasse pas ce qui a ete depense dans la categorie. Une charge sans categorie n'a rien a
     * quoi se comparer: elle ne retire rien et elle est signalee.
     *
     * @param list<int>|null                   $accountIds
     * @param array<string, array<int, float>> $spent      mois Y-m => (categorie => depense)
     *
     * @return array{0: float, 1: list<string>, 2: list<string>} total retire, charges qui ont retire, charges sans categorie
     */
    private function anticipatedShare(User $user, \DateTimeImmutable $from, \DateTimeImmutable $to, ?array $accountIds, array $spent, \DateTimeImmutable $today): array
    {
        $reserved = [];
        $uncategorized = [];
        foreach ($this->charges->findActiveForUser($user) as $charge) {
            $account = $charge->getAccount();
            if ($account === null || $account->isArchived() || ($accountIds !== null && !in_array((int) $account->getId(), $accountIds, true))) {
                continue;
            }
            if ($charge->getEndDate() !== null && $charge->getEndDate()->format('Y-m-d') < $today->format('Y-m-d')) {
                continue;
            }
            $start = $charge->getStartDate()->format('Y-m-d');
            for ($month = $from; $month <= $to && $month->format('Y-m-t') < $start; $month = $month->modify('first day of next month')) {
                if ($charge->isYearly() && (int) $month->format('n') !== $charge->getMonth()) {
                    continue;
                }
                $label = $this->chargeReader->label($charge);
                $category = $charge->getCategory();
                if ($category === null) {
                    $uncategorized[$label] = true;
                    continue;
                }
                $key = $month->format('Y-m');
                $categoryId = (int) $category->getId();
                $reserved[$key][$categoryId]['amount'] = ($reserved[$key][$categoryId]['amount'] ?? 0.0) + $charge->getAmount();
                $reserved[$key][$categoryId]['labels'][$label] = true;
            }
        }

        $removed = 0.0;
        $corrected = [];
        foreach ($reserved as $month => $categories) {
            foreach ($categories as $categoryId => $slot) {
                $cut = min($slot['amount'], max(0.0, $spent[$month][$categoryId] ?? 0.0));
                if ($cut > 0.005) {
                    $removed += $cut;
                    $corrected += $slot['labels'];
                }
            }
        }

        return [round($removed, 2), array_map('strval', array_keys($corrected)), array_map('strval', array_keys($uncategorized))];
    }
}
