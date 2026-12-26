<?php

namespace App\Service;

use App\Entity\BankHouseholdMember;
use App\Entity\User;
use App\Repository\BankHouseholdMemberRepository;
use App\Repository\BankReportingRepository;
use Doctrine\DBAL\Connection;

/**
 * Repartition des depenses par personne et contributions aux charges communes.
 *
 * Vocabulaire: une operation est attribuee a une personne ou, a defaut, au foyer ("charge commune").
 * Un compte appartient a une personne ou, a defaut, au foyer ("compte commun").
 */
final class BankHouseholdService
{
    public function __construct(
        private readonly BankHouseholdMemberRepository $memberRepository,
        private readonly BankReportingRepository $reporting,
        private readonly Connection $connection,
    ) {
    }

    /**
     * Depenses par personne et equilibre des contributions aux charges communes sur une periode.
     *
     * Contribution d'une personne = charges communes payees depuis ses comptes
     *                             + virements nets de ses comptes courants vers les comptes communs
     *                             + revenus qui lui sont attribues et arrivent sur un compte commun.
     * La part attendue vient du pourcentage regle sur chaque personne; sans reglage, les parts sont egales.
     *
     * @return array{members: list<array<string, mixed>>, household: array{expense: float, income: float}, total_contribution: float, has_members: bool, shares_valid: bool}
     */
    public function overview(User $user, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $members = $this->memberRepository->findActiveForUser($user);
        $totals = $this->reporting->memberTotals($user, $from, $to);
        $parameters = ['user' => $user->getId(), 'fromDate' => $from->format('Y-m-d'), 'toDate' => $to->format('Y-m-d')];

        // Charges communes (remboursements deduits) payees depuis les comptes de chaque personne.
        $paid = $this->pairs(
            "SELECT a.owner_member_id AS member_id, SUM(-CAST(t.amount AS REAL)) AS total
             FROM bank_transaction t INNER JOIN bank_account a ON a.id = t.account_id
             WHERE t.user_id = :user AND t.archived_at IS NULL AND a.archived_at IS NULL AND t.status = 'real'
               AND t.type NOT IN ('transfer_in', 'transfer_out') AND t.member_id IS NULL AND a.owner_member_id IS NOT NULL
               AND (t.amount < 0 OR t.nature = 'refund')
               AND t.transaction_date BETWEEN :fromDate AND :toDate
             GROUP BY a.owner_member_id",
            $parameters,
        );
        // Virements nets des comptes courants d'une personne vers les comptes communs. Les livrets n'entrent pas
        // dans ce calcul: mettre de cote l'argent du foyer sur un livret a son nom n'est ni un apport ni un retrait.
        $transfers = $this->pairs(
            "SELECT a.owner_member_id AS member_id, SUM(-CAST(t.amount AS REAL)) AS total
             FROM bank_transaction t
             INNER JOIN bank_account a ON a.id = t.account_id
             INNER JOIN bank_transaction m ON m.id = t.mirror_transaction_id
             INNER JOIN bank_account b ON b.id = m.account_id
             WHERE t.user_id = :user AND t.archived_at IS NULL AND t.status = 'real'
               AND t.type IN ('transfer_in', 'transfer_out') AND a.owner_member_id IS NOT NULL AND a.type = 'current' AND b.owner_member_id IS NULL AND b.type <> 'loan'
               AND t.transaction_date BETWEEN :fromDate AND :toDate
             GROUP BY a.owner_member_id",
            $parameters,
        );
        // Revenus attribues a une personne et recus sur un compte commun.
        $incomes = $this->pairs(
            "SELECT t.member_id AS member_id, SUM(CAST(t.amount AS REAL)) AS total
             FROM bank_transaction t INNER JOIN bank_account a ON a.id = t.account_id
             WHERE t.user_id = :user AND t.archived_at IS NULL AND a.archived_at IS NULL AND t.status = 'real'
               AND t.type = 'income' AND COALESCE(t.nature, 'income') = 'income' AND t.member_id IS NOT NULL AND a.owner_member_id IS NULL
               AND t.transaction_date BETWEEN :fromDate AND :toDate
             GROUP BY t.member_id",
            $parameters,
        );

        $rows = [];
        $totalContribution = 0.0;
        foreach ($members as $member) {
            $id = (int) $member->getId();
            $contribution = round(($paid[$id] ?? 0.0) + ($transfers[$id] ?? 0.0) + ($incomes[$id] ?? 0.0), 2);
            $totalContribution += $contribution;
            $rows[] = [
                'member' => $member,
                'personal_expense' => $totals[$id]['expense'] ?? 0.0,
                'personal_income' => $totals[$id]['income'] ?? 0.0,
                'paid_common' => round($paid[$id] ?? 0.0, 2),
                'transfers' => round($transfers[$id] ?? 0.0, 2),
                'income_on_common' => round($incomes[$id] ?? 0.0, 2),
                'contribution' => $contribution,
            ];
        }
        $totalContribution = round($totalContribution, 2);
        $shares = $this->expectedShares($members);
        foreach ($rows as $index => $row) {
            $expectedShare = $shares[(int) $row['member']->getId()] ?? null;
            $expected = $expectedShare !== null ? round($totalContribution * $expectedShare / 100, 2) : null;
            $rows[$index]['share'] = $totalContribution > 0 ? round($row['contribution'] / $totalContribution * 100, 1) : null;
            $rows[$index]['expected_share'] = $expectedShare;
            $rows[$index]['expected'] = $expected;
            $rows[$index]['gap'] = $expected !== null ? round($row['contribution'] - $expected, 2) : null;
        }

        return [
            'members' => $rows,
            'household' => $totals[0] ?? ['expense' => 0.0, 'income' => 0.0],
            'total_contribution' => $totalContribution,
            'has_members' => $members !== [],
            'shares_valid' => $shares !== [],
        ];
    }

    /**
     * Part attendue de chaque personne, en pourcentage. Sans aucun reglage: parts egales. Si des
     * pourcentages sont saisis, ils doivent couvrir tout le monde et totaliser 100; sinon aucun
     * objectif n'est affiche.
     *
     * @param list<BankHouseholdMember> $members
     *
     * @return array<int, float> identifiant de personne => pourcentage (vide si les reglages sont incoherents)
     */
    public function expectedShares(array $members): array
    {
        if ($members === []) {
            return [];
        }
        $entered = array_filter($members, static fn (BankHouseholdMember $member): bool => $member->getSharePercent() !== null);
        $shares = [];
        if ($entered === []) {
            foreach ($members as $member) {
                $shares[(int) $member->getId()] = round(100 / count($members), 2);
            }

            return $shares;
        }
        if (count($entered) !== count($members)) {
            return [];
        }
        foreach ($members as $member) {
            $shares[(int) $member->getId()] = (float) $member->getSharePercent();
        }

        return abs(array_sum($shares) - 100.0) < 0.05 ? $shares : [];
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return array<int, float>
     */
    private function pairs(string $sql, array $parameters): array
    {
        $pairs = [];
        foreach ($this->connection->fetchAllAssociative($sql, $parameters) as $row) {
            $pairs[(int) $row['member_id']] = round((float) $row['total'], 2);
        }

        return $pairs;
    }
}
