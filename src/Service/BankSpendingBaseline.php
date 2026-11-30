<?php

namespace App\Service;

use App\Entity\BankAccount;
use App\Entity\User;
use App\Repository\BankReportingRepository;

/**
 * Niveau habituel des depenses courantes: tout ce qui n'est ni une recurrence ni une echeance de pret,
 * operations exceptionnelles ecartees, en moyenne mensuelle sur les derniers mois complets; et, en regard,
 * les entrees non recurrentes qui les ont financees (revenus irreguliers, emprunts recus, retraits d'epargne).
 */
final class BankSpendingBaseline
{
    public function __construct(private readonly BankReportingRepository $reporting)
    {
    }

    /**
     * @param list<BankAccount>|null $accounts comptes retenus (null: tous)
     *
     * @return array{expense: float, income: float, funding: float, months: int, from: ?\DateTimeImmutable, to: ?\DateTimeImmutable}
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
            return ['expense' => 0.0, 'income' => 0.0, 'funding' => 0.0, 'months' => 0, 'from' => null, 'to' => null];
        }
        $count = ((int) $to->format('Y') - (int) $from->format('Y')) * 12 + (int) $to->format('n') - (int) $from->format('n') + 1;
        $ids = $accounts !== null ? array_map(static fn (BankAccount $account): int => (int) $account->getId(), $accounts) : null;
        $totals = $this->reporting->irregularTotals($user, $from, $to, $ids);

        return [
            'expense' => round(max(0.0, $totals['expense']) / $count, 2),
            'income' => round($totals['income'] / $count, 2),
            'funding' => round($totals['funding'] / $count, 2),
            'months' => $count,
            'from' => $from,
            'to' => $to,
        ];
    }
}
