<?php

namespace App\Service;

use App\Entity\BankAccount;
use App\Entity\BankRecurringRule;
use App\Entity\User;
use App\Repository\BankAccountRepository;
use App\Repository\BankRecurringRuleRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Graphique « Évolution : revenus, charges et prêts » de l'accueil Banque, mois par mois, comptes courants du foyer.
 *
 * Règles:
 * - mois passés: opérations réelles. Revenus = entrées de nature « revenu » (virements internes, emprunts reçus et
 *   retraits d'épargne exclus). Charges = opérations issues d'une récurrence et tous les virements vers un compte
 *   d'épargne; les autres dépenses (courses...) ne comptent pas. Prêts = échéances réelles;
 * - mois en cours: le réel ci-dessus, plus tout ce qui est encore prévu dans le mois (revenus prévus, échéances,
 *   récurrences, virements vers l'épargne, dépenses ponctuelles prévues);
 * - mois à venir: récurrences de revenu, de dépense et virements récurrents vers l'épargne ramenés au mois (une
 *   récurrence annuelle compte pour un douzième), dépenses ponctuelles prévues, échéanciers des prêts.
 * Reste à vivre = revenus - mensualités des prêts - charges. Taux d'endettement = mensualités des prêts / revenus.
 *
 * Charges anticipées: comptées dans les charges, dans le mois de leur période de paie (mois où elle se
 * termine). Mois passés: la dépense réelle rattachée; mois en cours: rattachée ou réservée; mois à venir: une par mois
 * attendu (une annuelle en entier dans son mois), sauf « N'aura pas lieu » (BankAnticipatedChargeReader).
 *
 * Source unique: la fenêtre « Évolution » de la page Prêts et de la fiche d'un prêt reprend ces taux et
 * reste à vivre (BankLoanEvolution::attachBudget). Les mois commencent au premier mois complet de l'historique des
 * comptes courants: un premier mois commencé en cours de route (solde initial ou première opération après le 1er)
 * n'est pas affiché, ses chiffres seraient faux. Débuts et fins de prêt: ceux de BankLoanEvolution.
 */
final class BankBudgetEvolution
{
    /** Au moins cinq ans à venir, pour le bouton « 5 ans », même sans prêt. */
    private const MIN_FUTURE_MONTHS = 60;

    public function __construct(
        private readonly Connection $connection,
        private readonly BankAccountRepository $accountRepository,
        private readonly BankRecurringRuleRepository $ruleRepository,
        private readonly BankRecurringSchedule $schedule,
        private readonly BankLoanEvolution $loanEvolution,
        private readonly BankAnticipatedChargeReader $anticipated,
    ) {
    }

    /**
     * @param array<string, mixed> $overview   résultat de BankLoanCalculator::overview()
     * @param array<string, mixed> $indicators résultat de BankDebtCapacityService::indicators()
     * @param array<string, mixed>|null $loanData résultat de BankLoanEvolution::build() sans prêt ciblé, s'il est déjà
     *                                            calculé (fenêtre de la page Prêts): il n'est pas refait
     *
     * @return array<string, mixed>
     */
    public function build(User $user, array $overview, array $indicators, ?\DateTimeImmutable $today = null, ?array $loanData = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $current = $today->modify('first day of this month');
        $currentKey = $current->format('Y-m');
        $monthEnd = $today->modify('last day of this month');

        $accounts = array_values(array_filter(
            $this->accountRepository->findActiveForUser($user),
            static fn (BankAccount $account): bool => $account->getType() === BankAccount::TYPE_CURRENT,
        ));
        $accountIds = array_map(static fn (BankAccount $account): int => (int) $account->getId(), $accounts);

        // Plage: du premier mois complet de l'historique à la fin du dernier prêt, cinq ans au moins.
        [$historyStart, $firstComplete, $partialMonth] = $this->history($user, $accounts);
        $first = $firstComplete !== null ? min($current, $firstComplete) : $current;
        if ($partialMonth !== null && $partialMonth >= $current) {
            $partialMonth = null;
        }
        $last = $current->modify('+' . (self::MIN_FUTURE_MONTHS - 1) . ' months');
        $totals = $overview['totals'];
        $loanEnd = null;
        // « Jusqu'à la fin »: la fin connue la plus tardive des prets en cours; ceux sans date de fin sont comptes a part
        // et signales.
        $openEnded = count(array_filter($overview[BankLoanCalculator::STATUS_ACTIVE] ?? [], static fn (array $row): bool => $row['end_date'] === null));
        if ($totals['count'] > 0 && $totals['debt_free_date'] instanceof \DateTimeInterface) {
            $loanEnd = \DateTimeImmutable::createFromInterface($totals['debt_free_date'])->modify('first day of this month');
            if ($loanEnd > $last) {
                $last = $loanEnd;
            }
        }
        $limit = $current->modify('+' . (BankLoanEvolution::MAX_FUTURE_MONTHS - 1) . ' months');
        $truncated = $last > $limit;
        if ($truncated) {
            $last = $limit;
        }

        $months = [];
        for ($month = $first; $month <= $last; $month = $month->modify('+1 month')) {
            $months[] = $month->format('Y-m');
        }
        $index = array_flip($months);
        $todayIndex = $index[$currentKey];
        $zeros = array_fill(0, count($months), 0.0);
        $income = $zeros;
        $loans = $zeros;
        $charges = $zeros;

        // Opérations: réelles jusqu'à la fin du mois en cours, prévues à partir du mois en cours.
        foreach ($accountIds === [] ? [] : $this->monthlySums($user, $accountIds, $current, $monthEnd) as $row) {
            $key = (string) $row['month'];
            if (!isset($index[$key])) {
                continue;
            }
            $position = $index[$key];
            $planned = $row['status'] === 'planned';
            if ($key < $currentKey) {
                if (!$planned) {
                    $income[$position] += (float) $row['income'];
                    $loans[$position] += (float) $row['loans'];
                    $charges[$position] += (float) $row['recurring'] + (float) $row['savings'];
                }
            } elseif ($key === $currentKey) {
                $income[$position] += (float) $row['income'];
                $loans[$position] += (float) $row['loans'];
                $charges[$position] += (float) $row['recurring'] + (float) $row['savings'] + ($planned ? (float) $row['oneoff'] : 0.0);
            } elseif ($planned) {
                // Mois à venir: seules les opérations ponctuelles prévues; les récurrences sont lissées plus bas.
                $charges[$position] += (float) $row['oneoff'] + (float) $row['oneoff_savings'];
            }
        }

        // Mois à venir: récurrences ramenées au mois, entre leur premier et leur dernier mois.
        $next = $current->modify('+1 month');
        foreach ($this->ruleRepository->findActiveForUser($user) as $rule) {
            $target = self::ruleTarget($rule, $accountIds);
            if ($target === null) {
                continue;
            }
            $monthly = abs($this->schedule->monthlyEquivalent($rule));
            $from = max($next, \DateTimeImmutable::createFromInterface($rule->getStartDate())->modify('first day of this month'))->format('Y-m');
            $until = $rule->getEndDate() !== null ? \DateTimeImmutable::createFromInterface($rule->getEndDate())->format('Y-m') : null;
            foreach ($months as $position => $key) {
                if ($key < $from || ($until !== null && $key > $until)) {
                    continue;
                }
                if ($target === 'income') {
                    $income[$position] += $monthly;
                } else {
                    $charges[$position] += $monthly;
                }
            }
        }

        // Charges anticipées, dans le mois de leur période.
        $hasAnticipated = false;
        foreach ($this->anticipated->monthlyAmounts($user, $months, $currentKey, $accountIds) as $key => $amount) {
            $charges[$index[$key]] += $amount;
            $hasAnticipated = $hasAnticipated || $amount > 0.005;
        }

        // Mois à venir: échéanciers des prêts en cours (différé compris, reports exclus).
        foreach ($overview[BankLoanCalculator::STATUS_ACTIVE] as $row) {
            foreach ($row['schedule'] as $item) {
                $key = $item['date']->format('Y-m');
                if ($key > $currentKey && isset($index[$key])) {
                    $loans[$index[$key]] += (float) $item['payment'];
                }
            }
        }

        $round = static fn (array $values): array => array_map(static fn (float $value): float => round($value, 2), $values);
        $income = $round($income);
        $loans = $round($loans);
        $charges = $round($charges);
        $living = [];
        $ratio = [];
        foreach (array_keys($months) as $position) {
            $living[] = round($income[$position] - $loans[$position] - $charges[$position], 2);
            $ratio[] = $income[$position] > 0 ? round($loans[$position] / $income[$position] * 100, 1) : null;
        }

        // Débuts et fins de prêt: les mêmes que dans la fenêtre des prêts, replacés sur ces mois.
        $loanData ??= $this->loanEvolution->build($user, $overview, $indicators, null, $today);
        $status = [];
        foreach ($loanData['loans'] as $loan) {
            $status[$loan['id']] = $loan['status'];
        }
        $ends = [];
        foreach ($loanData['ends'] as $end) {
            $key = $loanData['months'][$end['index']] ?? null;
            if ($key !== null && isset($index[$key])) {
                $ends[] = ['index' => $index[$key], 'loan' => $end['loan'], 'name' => $end['name'], 'freed' => $end['freed'], 'past' => $index[$key] < $todayIndex];
            }
        }
        $starts = [];
        foreach ($loanData['starts'] as $start) {
            $key = $loanData['months'][$start['index']] ?? null;
            if ($key !== null && isset($index[$key])) {
                $starts[] = array_merge($start, ['index' => $index[$key]]);
            }
        }

        return [
            'months' => $months,
            'today_index' => $todayIndex,
            // Une fin au-dela de 40 ans: le dernier mois affiche (« Affichage limité aux 40 prochaines années »).
            'end_index' => $loanEnd !== null ? ($index[$loanEnd->format('Y-m')] ?? ($truncated ? count($months) - 1 : null)) : null,
            'open_ended' => $openEnded,
            'limit' => BankDebtCapacityService::DEBT_RATIO_LIMIT,
            'truncated' => $truncated,
            'has_accounts' => $accountIds !== [],
            'history_start' => $historyStart?->format('Y-m-d'),
            'partial_month' => $partialMonth?->format('Y-m'),
            'has_anticipated' => $hasAnticipated,
            'total' => ['income' => $income, 'loans' => $loans, 'charges' => $charges, 'living' => $living, 'ratio' => $ratio],
            'starts' => $starts,
            'ends' => $ends,
            'loans' => array_map(static fn (string $id, string $value): array => ['id' => $id, 'status' => $value], array_keys($status), array_values($status)),
        ];
    }

    /**
     * Début de l'historique des comptes courants (solde initial ou première opération réelle, la plus ancienne des
     * deux, sur l'ensemble des comptes), premier mois complet à afficher et mois incomplet écarté.
     *
     * @param list<BankAccount> $accounts comptes courants
     *
     * @return array{0: ?\DateTimeImmutable, 1: ?\DateTimeImmutable, 2: ?\DateTimeImmutable}
     */
    private function history(User $user, array $accounts): array
    {
        if ($accounts === []) {
            return [null, null, null];
        }
        $ids = array_map(static fn (BankAccount $account): int => (int) $account->getId(), $accounts);
        $firstOps = $this->connection->fetchAllKeyValue(
            'SELECT account_id, MIN(transaction_date) FROM bank_transaction WHERE user_id = :user AND archived_at IS NULL AND status = :real AND account_id IN (:accounts) GROUP BY account_id',
            ['user' => $user->getId(), 'real' => 'real', 'accounts' => $ids],
            ['accounts' => ArrayParameterType::INTEGER],
        );
        $start = null;
        $firstOp = null;
        foreach ($accounts as $account) {
            $day = \DateTimeImmutable::createFromInterface($account->getInitialBalanceDate())->setTime(0, 0);
            $op = $firstOps[$account->getId()] ?? null;
            if (is_string($op) && $op !== '') {
                $opDay = new \DateTimeImmutable(substr($op, 0, 10));
                $day = min($day, $opDay);
                $firstOp = $firstOp === null ? $opDay : min($firstOp, $opDay);
            }
            $start = $start === null ? $day : min($start, $day);
        }
        if ($firstOp === null) {
            return [$start, null, null];
        }
        // Pas de mois vides avant la première opération; le mois où l'historique commence n'est complet que
        // s'il commence le 1er.
        $firstMonth = $firstOp->modify('first day of this month');
        $startMonth = $start->modify('first day of this month');
        if ($startMonth < $firstMonth || $start->format('j') === '1') {
            return [$start, $firstMonth, null];
        }

        return [$start, $firstMonth->modify('+1 month'), $firstMonth];
    }

    /**
     * Récurrence pas encore terminée à cette date (celles qui commencent plus tard comptent: une récurrence est
     * souvent créée avec sa première échéance comme date de début).
     */
    public static function notEnded(BankRecurringRule $rule, \DateTimeImmutable $day): bool
    {
        return $rule->getEndDate() === null || $rule->getEndDate()->format('Y-m-d') >= $day->format('Y-m-d');
    }

    /**
     * Comptes courants actifs (ceux du graphique et des indicateurs).
     *
     * @param list<BankAccount> $accounts
     *
     * @return list<int>
     */
    public static function currentAccountIds(array $accounts): array
    {
        $ids = [];
        foreach ($accounts as $account) {
            if ($account->getType() === BankAccount::TYPE_CURRENT) {
                $ids[] = (int) $account->getId();
            }
        }

        return $ids;
    }

    /**
     * Ce que compte une récurrence: un revenu, une charge (virements vers l'épargne compris), ou rien (compte non
     * courant, virement entre comptes courants, retrait d'épargne). Même règle pour le graphique et pour les
     * indicateurs (BankDebtCapacityService::indicators).
     *
     * @param list<int> $accountIds comptes courants
     */
    public static function ruleTarget(BankRecurringRule $rule, array $accountIds): ?string
    {
        $account = $rule->getAccount();
        if ($account === null || !in_array((int) $account->getId(), $accountIds, true)) {
            return null;
        }
        $transfer = $rule->getTransferAccount();
        if ($transfer !== null) {
            return $rule->getAmount() < 0 && $transfer->getType() === BankAccount::TYPE_SAVINGS ? 'charge' : null;
        }
        if ($rule->getAmount() > 0) {
            return 'income';
        }

        return $rule->getAmount() < 0 ? 'charge' : null;
    }

    /**
     * Sommes par mois et par statut des comptes courants: opérations réelles jusqu'à la fin du mois en cours,
     * opérations prévues à partir du mois en cours.
     *
     * @param list<int> $accountIds
     *
     * @return list<array<string, mixed>>
     */
    private function monthlySums(User $user, array $accountIds, \DateTimeImmutable $current, \DateTimeImmutable $monthEnd): array
    {
        $amount = 'CAST(t.amount AS REAL)';
        $notTransfer = "t.type NOT IN ('transfer_in', 'transfer_out')";
        $toSavings = "t.type = 'transfer_out' AND ma.type = 'savings'";

        return $this->connection->fetchAllAssociative(
            'SELECT substr(t.transaction_date, 1, 7) AS month, t.status AS status,
                SUM(CASE WHEN ' . $notTransfer . ' AND ' . $amount . ' > 0 AND COALESCE(t.nature, \'income\') = \'income\' THEN ' . $amount . ' ELSE 0 END) AS income,
                SUM(CASE WHEN t.loan_account_id IS NOT NULL AND ' . $amount . ' < 0 THEN -' . $amount . ' ELSE 0 END) AS loans,
                SUM(CASE WHEN t.loan_account_id IS NULL AND t.recurring_rule_id IS NOT NULL AND ' . $notTransfer . ' AND ' . $amount . ' < 0 THEN -' . $amount . ' ELSE 0 END) AS recurring,
                SUM(CASE WHEN ' . $toSavings . ' THEN ABS(' . $amount . ') ELSE 0 END) AS savings,
                SUM(CASE WHEN t.loan_account_id IS NULL AND t.recurring_rule_id IS NULL AND t.anticipated_charge_id IS NULL AND ' . $notTransfer . ' AND ' . $amount . ' < 0 THEN -' . $amount . ' ELSE 0 END) AS oneoff,
                SUM(CASE WHEN ' . $toSavings . ' AND t.recurring_rule_id IS NULL THEN ABS(' . $amount . ') ELSE 0 END) AS oneoff_savings
             FROM bank_transaction t
             LEFT JOIN bank_transaction m ON m.id = t.mirror_transaction_id
             LEFT JOIN bank_account ma ON ma.id = m.account_id
             WHERE t.user_id = :user AND t.archived_at IS NULL AND t.account_id IN (:accounts)
               AND ((t.status = :real AND t.transaction_date <= :monthEnd) OR (t.status = :planned AND t.transaction_date >= :monthStart))
             GROUP BY month, t.status',
            ['user' => $user->getId(), 'accounts' => $accountIds, 'real' => 'real', 'planned' => 'planned', 'monthStart' => $current->format('Y-m-d'), 'monthEnd' => $monthEnd->format('Y-m-d') . ' 23:59:59'],
            ['accounts' => ArrayParameterType::INTEGER],
        );
    }
}
