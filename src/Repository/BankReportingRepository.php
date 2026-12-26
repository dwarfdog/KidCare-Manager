<?php

namespace App\Repository;

use App\Entity\BankTransaction;
use App\Entity\User;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Requetes agregees du module Bank (tableau de bord, analyses, bilans).
 *
 * Regles communes:
 * - operations non archivees sur comptes actifs, virements internes exclus;
 * - une operation ventilee compte par ses lignes de ventilation (categorie et montant de chaque ligne);
 * - "revenu" = entree de nature revenu. Un emprunt recu ou un retrait d'epargne est un "financement",
 *   compte a part; un remboursement vient en deduction des depenses de sa categorie.
 * Un seul aller-retour en base par vue, quelle que soit la taille de l'historique.
 */
final class BankReportingRepository
{
    private const COLUMNS = <<<'SQL'
        t.account_id AS account_id, %s AS category_id, t.transaction_date AS day, t.status AS status, CAST(%s AS REAL) AS amount,
        CASE WHEN t.recurring_rule_id IS NOT NULL OR t.loan_account_id IS NOT NULL THEN 1 ELSE 0 END AS generated,
        CASE WHEN t.anticipated_charge_id IS NOT NULL THEN 1 ELSE 0 END AS anticipated,
        CASE WHEN t.amount > 0 THEN COALESCE(t.nature, 'income') ELSE 'expense' END AS nature,
        t.is_exceptional AS exceptional, t.member_id AS member_id, t.source AS source
        SQL;

    private const SCOPE = <<<'SQL'
        t.user_id = :user AND t.archived_at IS NULL AND a.archived_at IS NULL
        AND t.type NOT IN ('transfer_in', 'transfer_out')
        AND t.transaction_date BETWEEN :fromDate AND :toDate
        SQL;

    private const INCOME = "CASE WHEN x.nature = 'income' THEN x.amount ELSE 0 END";
    private const EXPENSE = "CASE WHEN x.nature IN ('expense', 'refund') THEN -x.amount ELSE 0 END";
    private const FUNDING = "CASE WHEN x.nature IN ('loan', 'savings') THEN x.amount ELSE 0 END";

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Revenus et depenses par categorie, en separant le realise du prevu.
     *
     * @return list<array{category_id: ?int, real_income: float, real_expense: float, planned_income: float, planned_expense: float}>
     */
    public function categoryTotals(User $user, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT x.category_id, ' . $this->realPlannedColumns() . ' FROM (' . $this->lines() . ') x GROUP BY x.category_id',
            $this->period($user, $from, $to),
        );

        return array_map(fn (array $row): array => ['category_id' => $row['category_id'] !== null ? (int) $row['category_id'] : null] + $this->realPlanned($row), $rows);
    }

    /**
     * Depenses par categorie pour les budgets: realise fixe (recurrences, echeances de pret),
     * realise variable (tout le reste, remboursements deduits) et prevu restant.
     *
     * @return array<int, array{fixed: float, variable: float, planned: float}> identifiant de categorie => depenses
     */
    public function budgetSpending(User $user, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT x.category_id,
                    SUM(CASE WHEN x.status <> \'planned\' AND x.generated = 1 THEN ' . self::EXPENSE . ' ELSE 0 END) AS fixed,
                    SUM(CASE WHEN x.status <> \'planned\' AND x.generated = 0 THEN ' . self::EXPENSE . ' ELSE 0 END) AS variable,
                    SUM(CASE WHEN x.status = \'planned\' THEN ' . self::EXPENSE . ' ELSE 0 END) AS planned
             FROM (' . $this->lines() . ') x WHERE x.category_id IS NOT NULL GROUP BY x.category_id',
            $this->period($user, $from, $to),
        );
        $spending = [];
        foreach ($rows as $row) {
            $spending[(int) $row['category_id']] = [
                'fixed' => round((float) $row['fixed'], 2),
                'variable' => round((float) $row['variable'], 2),
                'planned' => round((float) $row['planned'], 2),
            ];
        }

        return $spending;
    }

    /**
     * Revenus et depenses par compte, en separant le realise du prevu.
     *
     * @return array<int, array{real_income: float, real_expense: float, planned_income: float, planned_expense: float}>
     */
    public function accountTotals(User $user, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT x.account_id, ' . $this->realPlannedColumns() . ' FROM (' . $this->lines() . ') x GROUP BY x.account_id',
            $this->period($user, $from, $to),
        );
        $totals = [];
        foreach ($rows as $row) {
            $totals[(int) $row['account_id']] = $this->realPlanned($row);
        }

        return $totals;
    }

    /**
     * Revenus, depenses et financements realises par periode et par categorie.
     *
     * Sans $periodStarts, la periode est le mois civil (cle "Y-m"). Avec, chaque date de la liste ouvre une
     * periode (cle "Y-m-d" de son premier jour): c'est le decoupage "de paie a paie".
     * Les parts "exceptional_*" sont comprises dans les totaux: elles servent a les ecarter des moyennes.
     *
     * @param list<int>|null    $accountIds   comptes retenus (null: tous)
     * @param list<string>|null $periodStarts premiers jours de periode (Y-m-d), tries
     *
     * @return list<array{month: string, category_id: ?int, income: float, expense: float, funding: float, exceptional_income: float, exceptional_expense: float}>
     */
    public function monthlyCategoryTotals(User $user, \DateTimeInterface $from, \DateTimeInterface $to, ?array $accountIds = null, ?array $periodStarts = null, ?int $memberId = null, bool $householdOnly = false): array
    {
        $parameters = $this->period($user, $from, $to);
        $types = [];
        $filter = '';
        if ($accountIds !== null) {
            if ($accountIds === []) {
                return [];
            }
            $filter .= ' AND x.account_id IN (:accounts)';
            $parameters['accounts'] = $accountIds;
            $types['accounts'] = ArrayParameterType::INTEGER;
        }
        if ($memberId !== null) {
            $filter .= ' AND x.member_id = :member';
            $parameters['member'] = $memberId;
        } elseif ($householdOnly) {
            $filter .= ' AND x.member_id IS NULL';
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT x.day, x.category_id,
                    SUM(' . self::INCOME . ') AS income,
                    SUM(' . self::EXPENSE . ') AS expense,
                    SUM(' . self::FUNDING . ') AS funding,
                    SUM(CASE WHEN x.exceptional = 1 THEN ' . self::INCOME . ' ELSE 0 END) AS exceptional_income,
                    SUM(CASE WHEN x.exceptional = 1 THEN ' . self::EXPENSE . ' ELSE 0 END) AS exceptional_expense
             FROM (' . $this->lines() . ') x
             WHERE x.status <> \'planned\'' . $filter . '
             GROUP BY x.day, x.category_id
             ORDER BY x.day ASC',
            $parameters,
            $types,
        );
        $measures = ['income', 'expense', 'funding', 'exceptional_income', 'exceptional_expense'];
        $buckets = [];
        foreach ($rows as $row) {
            $key = $this->bucket(substr((string) $row['day'], 0, 10), $periodStarts);
            if ($key === null) {
                continue;
            }
            $category = $row['category_id'] !== null ? (int) $row['category_id'] : null;
            $index = $key . '|' . ($category ?? '');
            $buckets[$index] ??= ['month' => $key, 'category_id' => $category] + array_fill_keys($measures, 0.0);
            foreach ($measures as $measure) {
                $buckets[$index][$measure] += (float) $row[$measure];
            }
        }
        foreach ($buckets as $index => $bucket) {
            foreach ($measures as $measure) {
                $buckets[$index][$measure] = round($bucket[$measure], 2);
            }
        }

        return array_values($buckets);
    }

    /**
     * Depenses variables (hors recurrences, echeances de pret et depenses rattachees a une charge anticipee, deja
     * reservees dans les previsions) et entrees non recurrentes realisees sur une periode, operations exceptionnelles
     * ecartees: la base des moyennes "depenses courantes".
     * Les entrees comptent ici tout l'argent recu hors recurrences, emprunts et retraits d'epargne compris
     * ("funding" en donne la part): c'est avec cet argent-la que les depenses ont ete payees.
     *
     * @param list<int>|null $accountIds
     *
     * @return array{expense: float, income: float, funding: float}
     */
    public function irregularTotals(User $user, \DateTimeInterface $from, \DateTimeInterface $to, ?array $accountIds = null): array
    {
        $scope = $this->irregularScope($user, $from, $to, $accountIds);
        if ($scope === null) {
            return ['expense' => 0.0, 'income' => 0.0, 'funding' => 0.0];
        }
        [$where, $parameters, $types] = $scope;
        $row = $this->connection->fetchAssociative(
            'SELECT SUM(' . self::EXPENSE . ') AS expense, SUM(' . self::INCOME . ') + SUM(' . self::FUNDING . ') AS income, SUM(' . self::FUNDING . ') AS funding
             FROM (' . $this->lines() . ') x
             WHERE ' . $where,
            $parameters,
            $types,
        ) ?: [];

        return [
            'expense' => round((float) ($row['expense'] ?? 0), 2),
            'income' => round((float) ($row['income'] ?? 0), 2),
            'funding' => round((float) ($row['funding'] ?? 0), 2),
        ];
    }

    /**
     * Les memes depenses courantes que irregularTotals(), par mois civil et par categorie (remboursements deduits), et
     * la part payee a la nounou (versements reportes en banque depuis la garde d'enfants).
     *
     * @param list<int>|null $accountIds
     *
     * @return array{categories: array<string, array<int, float>>, nanny: float} mois Y-m => (categorie => depense)
     */
    public function irregularDetail(User $user, \DateTimeInterface $from, \DateTimeInterface $to, ?array $accountIds = null): array
    {
        $scope = $this->irregularScope($user, $from, $to, $accountIds);
        if ($scope === null) {
            return ['categories' => [], 'nanny' => 0.0];
        }
        [$where, $parameters, $types] = $scope;
        $parameters['kidcare'] = BankTransaction::SOURCE_KIDCARE;
        $rows = $this->connection->fetchAllAssociative(
            'SELECT substr(x.day, 1, 7) AS month, x.category_id AS category_id, SUM(' . self::EXPENSE . ') AS expense,
                    SUM(CASE WHEN x.source = :kidcare THEN ' . self::EXPENSE . ' ELSE 0 END) AS nanny
             FROM (' . $this->lines() . ') x
             WHERE ' . $where . '
             GROUP BY substr(x.day, 1, 7), x.category_id',
            $parameters,
            $types,
        );
        $categories = [];
        $nanny = 0.0;
        foreach ($rows as $row) {
            $nanny += (float) $row['nanny'];
            if ($row['category_id'] !== null) {
                $categories[(string) $row['month']][(int) $row['category_id']] = round((float) $row['expense'], 2);
            }
        }

        return ['categories' => $categories, 'nanny' => round($nanny, 2)];
    }

    /**
     * Filtre des depenses courantes: realise, ni recurrence ni echeance, ni charge anticipee, ni exceptionnel.
     *
     * @param list<int>|null $accountIds
     *
     * @return array{0: string, 1: array<string, mixed>, 2: array<string, ArrayParameterType::INTEGER>}|null null: aucun compte retenu
     */
    private function irregularScope(User $user, \DateTimeInterface $from, \DateTimeInterface $to, ?array $accountIds): ?array
    {
        $parameters = $this->period($user, $from, $to);
        $types = [];
        $where = 'x.status <> \'planned\' AND x.generated = 0 AND x.anticipated = 0 AND x.exceptional = 0';
        if ($accountIds !== null) {
            if ($accountIds === []) {
                return null;
            }
            $where .= ' AND x.account_id IN (:accounts)';
            $parameters['accounts'] = $accountIds;
            $types['accounts'] = ArrayParameterType::INTEGER;
        }

        return [$where, $parameters, $types];
    }

    /**
     * Depenses (remboursements deduits) et revenus realises par personne du foyer.
     *
     * @return array<int, array{expense: float, income: float}> identifiant de personne (0 = le foyer) => totaux
     */
    public function memberTotals(User $user, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT COALESCE(x.member_id, 0) AS member_id, SUM(' . self::EXPENSE . ') AS expense, SUM(' . self::INCOME . ') AS income
             FROM (' . $this->lines() . ') x WHERE x.status <> \'planned\' GROUP BY COALESCE(x.member_id, 0)',
            $this->period($user, $from, $to),
        );
        $totals = [];
        foreach ($rows as $row) {
            $totals[(int) $row['member_id']] = ['expense' => round((float) $row['expense'], 2), 'income' => round((float) $row['income'], 2)];
        }

        return $totals;
    }

    /**
     * Solde realise de chaque compte: somme de ses operations realisees, virements compris.
     *
     * @return array<int, float> identifiant de compte => somme
     */
    public function realSumsByAccount(User $user, ?\DateTimeInterface $until = null): array
    {
        $parameters = ['user' => $user->getId()];
        $filter = '';
        if ($until !== null) {
            $filter = ' AND transaction_date <= :until';
            $parameters['until'] = $until->format('Y-m-d');
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT account_id, SUM(CAST(amount AS REAL)) AS total FROM bank_transaction
             WHERE user_id = :user AND archived_at IS NULL AND status = \'real\'' . $filter . ' GROUP BY account_id',
            $parameters,
        );
        $sums = [];
        foreach ($rows as $row) {
            $sums[(int) $row['account_id']] = round((float) $row['total'], 2);
        }

        return $sums;
    }

    /**
     * Variation nette realisee de chaque compte, mois par mois (virements compris): c'est l'evolution du solde.
     *
     * @return array<int, array<string, float>> identifiant de compte => (mois Y-m => variation)
     */
    public function monthlyNetByAccount(User $user, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT account_id, substr(transaction_date, 1, 7) AS month, SUM(CAST(amount AS REAL)) AS total
             FROM bank_transaction
             WHERE user_id = :user AND archived_at IS NULL AND status = \'real\'
               AND transaction_date BETWEEN :fromDate AND :toDate
             GROUP BY account_id, substr(transaction_date, 1, 7)',
            $this->period($user, $from, $to),
        );
        $net = [];
        foreach ($rows as $row) {
            $net[(int) $row['account_id']][(string) $row['month']] = round((float) $row['total'], 2);
        }

        return $net;
    }

    /**
     * Revenus et depenses realises, mois par mois.
     *
     * @return array<string, array{income: float, expense: float}> mois Y-m => totaux
     */
    public function monthlyTotals(User $user, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $totals = [];
        foreach ($this->monthlyCategoryTotals($user, $from, $to) as $row) {
            $totals[$row['month']] ??= ['income' => 0.0, 'expense' => 0.0];
            $totals[$row['month']]['income'] = round($totals[$row['month']]['income'] + $row['income'], 2);
            $totals[$row['month']]['expense'] = round($totals[$row['month']]['expense'] + $row['expense'], 2);
        }

        return $totals;
    }

    /** Premier mois (Y-m) qui porte une operation realisee, ou null. */
    public function firstRealMonth(User $user): ?string
    {
        $value = $this->firstRealDate($user);

        return $value !== null ? $value->format('Y-m') : null;
    }

    /** Date de la premiere operation realisee: le debut du suivi. */
    public function firstRealDate(User $user): ?\DateTimeImmutable
    {
        $value = $this->connection->fetchOne(
            'SELECT MIN(transaction_date) FROM bank_transaction WHERE user_id = :user AND archived_at IS NULL AND status = \'real\'',
            ['user' => $user->getId()],
        );

        return $value ? new \DateTimeImmutable(substr((string) $value, 0, 10)) : null;
    }

    /** Lignes elementaires: l'operation entiere, ou chacune de ses lignes de ventilation. */
    private function lines(): string
    {
        return 'SELECT ' . sprintf(self::COLUMNS, 't.category_id', 't.amount') . '
            FROM bank_transaction t INNER JOIN bank_account a ON a.id = t.account_id
            WHERE ' . self::SCOPE . ' AND NOT EXISTS (SELECT 1 FROM bank_transaction_split s WHERE s.transaction_id = t.id)
            UNION ALL
            SELECT ' . sprintf(self::COLUMNS, 's.category_id', 's.amount') . '
            FROM bank_transaction_split s INNER JOIN bank_transaction t ON t.id = s.transaction_id INNER JOIN bank_account a ON a.id = t.account_id
            WHERE ' . self::SCOPE;
    }

    private function realPlannedColumns(): string
    {
        return 'SUM(CASE WHEN x.status <> \'planned\' THEN ' . self::INCOME . ' ELSE 0 END) AS real_income,
                SUM(CASE WHEN x.status <> \'planned\' THEN ' . self::EXPENSE . ' ELSE 0 END) AS real_expense,
                SUM(CASE WHEN x.status = \'planned\' THEN ' . self::INCOME . ' ELSE 0 END) AS planned_income,
                SUM(CASE WHEN x.status = \'planned\' THEN ' . self::EXPENSE . ' ELSE 0 END) AS planned_expense';
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{real_income: float, real_expense: float, planned_income: float, planned_expense: float}
     */
    private function realPlanned(array $row): array
    {
        return [
            'real_income' => round((float) $row['real_income'], 2),
            'real_expense' => round((float) $row['real_expense'], 2),
            'planned_income' => round((float) $row['planned_income'], 2),
            'planned_expense' => round((float) $row['planned_expense'], 2),
        ];
    }

    /**
     * Cle de la periode qui contient un jour: le mois civil, ou le dernier debut de periode atteint.
     *
     * @param list<string>|null $periodStarts
     */
    private function bucket(string $day, ?array $periodStarts): ?string
    {
        if ($periodStarts === null) {
            return substr($day, 0, 7);
        }
        $key = null;
        foreach ($periodStarts as $start) {
            if ($start > $day) {
                break;
            }
            $key = $start;
        }

        return $key;
    }

    /** @return array{user: ?int, fromDate: string, toDate: string} */
    private function period(User $user, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        return ['user' => $user->getId(), 'fromDate' => $from->format('Y-m-d'), 'toDate' => $to->format('Y-m-d')];
    }
}
