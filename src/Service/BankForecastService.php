<?php

namespace App\Service;

use App\Entity\BankAccount;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Repository\BankAccountRepository;
use App\Repository\BankRecurringRuleRepository;
use App\Repository\BankTransactionRepository;

/**
 * Flux a venir, sur n'importe quel horizon.
 *
 * Les operations prevues ne sont enregistrees que trois mois a l'avance. Au-dela, les occurrences
 * des recurrences, les reservations des charges anticipees et les echeances de pret sont projetees ici
 * sans rien ecrire en base: c'est la source unique du calendrier des echeances, de la tresorerie
 * previsionnelle et des simulations.
 */
final class BankForecastService
{
    public const KIND_PLANNED = 'planned';
    public const KIND_RECURRING = 'recurring';
    public const KIND_LOAN = 'loan';
    public const KIND_NANNY = 'nanny';
    public const KIND_ANTICIPATED = 'anticipated';

    public function __construct(
        private readonly BankAccountRepository $accountRepository,
        private readonly BankAccountManager $accountManager,
        private readonly BankTransactionRepository $transactionRepository,
        private readonly BankRecurringRuleRepository $ruleRepository,
        private readonly BankRecurringSchedule $schedule,
        private readonly BankLoanCalculator $loanCalculator,
        private readonly BankEncryptionService $encryption,
        private readonly KidCareOutlook $kidCare,
        private readonly BankAnticipatedChargeReader $anticipated,
    ) {
    }

    /**
     * Mouvements attendus entre deux dates incluses, du plus proche au plus lointain.
     *
     * @param list<BankAccount>|null $accounts comptes pris en compte (null: tous les comptes actifs hors prets)
     *
     * @return list<array{date: \DateTimeImmutable, label: string, amount: float, account: BankAccount, kind: string, projected: bool, category: ?\App\Entity\BankCategory, rule: ?\App\Entity\BankRecurringRule, loan: ?BankAccount, transaction: ?BankTransaction}>
     */
    public function events(User $user, \DateTimeImmutable $from, \DateTimeImmutable $to, ?array $accounts = null): array
    {
        $from = $from->setTime(0, 0);
        $to = $to->setTime(0, 0);
        if ($from > $to) {
            return [];
        }

        $accounts ??= $this->operatingAccounts($user);
        $accountIds = [];
        foreach ($accounts as $account) {
            $accountIds[(int) $account->getId()] = true;
        }
        if ($accountIds === []) {
            return [];
        }

        $events = [];

        // 1. Operations prevues deja enregistrees.
        foreach ($this->transactionRepository->findPlannedBetween($user, $from, $to) as $transaction) {
            $account = $transaction->getAccount();
            if ($account === null || !isset($accountIds[(int) $account->getId()])) {
                continue;
            }
            $events[] = [
                'date' => \DateTimeImmutable::createFromInterface($transaction->getDate())->setTime(0, 0),
                'label' => $this->encryption->decrypt($transaction->getEncryptedLabel()),
                'amount' => $transaction->getAmount(),
                'account' => $account,
                'kind' => $transaction->getLoanAccount() !== null ? self::KIND_LOAN : ($transaction->getRecurringRule() !== null ? self::KIND_RECURRING : ($transaction->isAnticipatedReservation() ? self::KIND_ANTICIPATED : self::KIND_PLANNED)),
                'projected' => false,
                'category' => $transaction->getCategory(),
                'rule' => $transaction->getRecurringRule(),
                'loan' => $transaction->getLoanAccount(),
                'transaction' => $transaction,
            ];
        }

        // 1 bis. Charges anticipees: reservations encore en attente avant le premier jour affiche (dernier jour de leur
        // periode, ou date avancee manuellement), placees ce jour-la; puis reservations des periodes au-dela de celles
        // deja enregistrees.
        $today = new \DateTimeImmutable('today');
        if ($from <= $today->modify('+1 day')) {
            foreach ($this->anticipated->pendingReservations($user, $today) as $transaction) {
                $account = $transaction->getAccount();
                if ($account === null || !isset($accountIds[(int) $account->getId()]) || $transaction->getDate()->format('Y-m-d') >= $from->format('Y-m-d')) {
                    continue;
                }
                $events[] = [
                    'date' => $from,
                    'label' => $this->encryption->decrypt($transaction->getEncryptedLabel()) . ' (en attente)',
                    'amount' => $transaction->getAmount(),
                    'account' => $account,
                    'kind' => self::KIND_ANTICIPATED,
                    'projected' => false,
                    'category' => $transaction->getCategory(),
                    'rule' => null,
                    'loan' => null,
                    'transaction' => $transaction,
                ];
            }
        }
        foreach ($this->anticipated->projected($user, max($from, $today->modify('+1 day')), $to, $accountIds) as $projected) {
            $events[] = [
                'date' => $projected['date'],
                'label' => $projected['label'],
                'amount' => $projected['amount'],
                'account' => $projected['charge']->getAccount(),
                'kind' => self::KIND_ANTICIPATED,
                'projected' => true,
                'category' => $projected['charge']->getCategory(),
                'rule' => null,
                'loan' => null,
                'transaction' => null,
            ];
        }

        // 2. Occurrences de recurrence pas encore generees.
        $known = $this->transactionRepository->occurrenceDatesByRule($user);
        foreach ($this->ruleRepository->findActiveForUser($user) as $rule) {
            // Une recurrence "virement" a deux jambes: la sortie du compte source et l'entree sur le compte de
            // destination.
            $legs = [];
            if ($rule->getAccount() !== null && isset($accountIds[(int) $rule->getAccount()->getId()])) {
                $legs[] = [$rule->getAccount(), $rule->getAmount()];
            }
            if ($rule->getTransferAccount() !== null && isset($accountIds[(int) $rule->getTransferAccount()->getId()])) {
                $legs[] = [$rule->getTransferAccount(), -$rule->getAmount()];
            }
            if ($legs === []) {
                continue;
            }
            $slots = [];
            foreach ($known[$rule->getId()] ?? [] as $date) {
                $slots[$this->schedule->slotKey($rule, new \DateTimeImmutable($date))] = true;
            }
            $label = $this->encryption->decrypt($rule->getEncryptedLabel());
            foreach ($this->schedule->between($rule, $from, $to) as $date) {
                if (isset($slots[$this->schedule->slotKey($rule, $date)])) {
                    continue;
                }
                foreach ($legs as [$account, $amount]) {
                    $events[] = [
                        'date' => $date,
                        'label' => $label,
                        'amount' => $amount,
                        'account' => $account,
                        'kind' => self::KIND_RECURRING,
                        'projected' => true,
                        'category' => $rule->getCategory(),
                        'rule' => $rule,
                        'loan' => null,
                        'transaction' => null,
                    ];
                }
            }
        }

        // 3. Echeances de pret au-dela de celles deja enregistrees.
        foreach ($this->loanCalculator->overview($user)[BankLoanCalculator::STATUS_ACTIVE] as $loan) {
            $account = $loan['debit_account'];
            if ($account === null || !isset($accountIds[(int) $account->getId()])) {
                continue;
            }
            foreach ($loan['schedule'] as $item) {
                if ($item['transaction'] !== null || $item['date'] < $from) {
                    continue;
                }
                if ($item['date'] > $to) {
                    break;
                }
                if ((float) $item['payment'] <= 0.005) {
                    // Mois de differe total: rien n'est preleve.
                    continue;
                }
                $events[] = [
                    'date' => $item['date'],
                    'label' => 'Échéance prêt ' . $loan['name'] . (($item['kind'] ?? null) === BankLoanCalculator::KIND_DEFERRAL ? ' (différé)' : ''),
                    'amount' => -$item['payment'],
                    'account' => $account,
                    'kind' => self::KIND_LOAN,
                    'projected' => true,
                    'category' => $loan['account']->getLoanCategory(),
                    'rule' => null,
                    'loan' => $loan['account'],
                    'transaction' => null,
                ];
            }
        }

        // 4. Paiements de nounou attendus: ce qui reste a verser de chaque mois non solde, sur le compte et au jour
        //    regles sur la fiche de la nounou. Un versement deja reporte en banque est une operation reelle et
        //    diminue d'autant ce reste: rien n'est compte deux fois.
        foreach ($this->kidCare->expectedPayments($user, max($from, new \DateTimeImmutable('today')), $to) as $payment) {
            $account = $payment['account'];
            if ($account === null || $payment['date'] === null || !isset($accountIds[(int) $account->getId()]) || $payment['date'] < $from || $payment['date'] > $to) {
                continue;
            }
            $events[] = [
                'date' => $payment['date'],
                'label' => sprintf('Nounou %s · %s%s', $payment['nanny']->getFullName(), \App\Twig\KidCareExtension::monthLabel($payment['month']), $payment['late'] ? ' (en retard)' : ''),
                'amount' => -$payment['amount'],
                'account' => $account,
                'kind' => self::KIND_NANNY,
                'projected' => true,
                'category' => null,
                'rule' => null,
                'loan' => null,
                'transaction' => null,
            ];
        }

        usort($events, static fn (array $left, array $right): int => [$left['date'], $right['amount']] <=> [$right['date'], $left['amount']]);

        return $events;
    }

    /**
     * Solde de depart et solde projete jour apres jour.
     *
     * @param list<BankAccount>|null $accounts
     *
     * @return array{start: float, events: list<array<string, mixed>>, days: list<array{date: \DateTimeImmutable, income: float, expense: float, balance: float}>, low: ?array{date: \DateTimeImmutable, balance: float}, end: float}
     */
    public function timeline(User $user, \DateTimeImmutable $from, \DateTimeImmutable $to, ?array $accounts = null): array
    {
        $accounts ??= $this->spendableAccounts($user);
        $start = 0.0;
        foreach ($accounts as $account) {
            $start += $this->accountManager->balance($account);
        }
        $start = round($start, 2);

        $events = $this->events($user, $from, $to, $accounts);
        $days = [];
        $balance = $start;
        $low = null;
        foreach ($events as $index => $event) {
            $key = $event['date']->format('Y-m-d');
            $days[$key] ??= ['date' => $event['date'], 'income' => 0.0, 'expense' => 0.0, 'balance' => 0.0];
            if ($event['amount'] >= 0) {
                $days[$key]['income'] = round($days[$key]['income'] + $event['amount'], 2);
            } else {
                $days[$key]['expense'] = round($days[$key]['expense'] + abs($event['amount']), 2);
            }
            $balance = round($balance + $event['amount'], 2);
            $days[$key]['balance'] = $balance;
            $events[$index]['balance'] = $balance;
        }
        foreach ($days as $day) {
            if ($low === null || $day['balance'] < $low['balance']) {
                $low = ['date' => $day['date'], 'balance' => $day['balance']];
            }
        }

        return ['start' => $start, 'events' => $events, 'days' => array_values($days), 'low' => $low, 'end' => $balance];
    }

    /**
     * Calendrier d'un mois: mouvements jour par jour et solde en fin de journee.
     * Jusqu'a aujourd'hui, ce sont les operations realisees; ensuite, les mouvements attendus.
     *
     * @param list<BankAccount>|null $accounts
     *
     * @return array{month: \DateTimeImmutable, days: array<string, array<string, mixed>>, low: ?array{date: \DateTimeImmutable, balance: float}, start_balance: float, end_balance: float, totals: array<string, float>}
     */
    public function monthView(User $user, \DateTimeImmutable $month, ?array $accounts = null, ?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $first = $month->modify('first day of this month')->setTime(0, 0);
        $last = $first->modify('last day of this month');
        $accounts ??= $this->spendableAccounts($user);
        $accountIds = [];
        $balanceNow = 0.0;
        foreach ($accounts as $account) {
            $accountIds[(int) $account->getId()] = true;
            $balanceNow += $this->accountManager->balance($account);
        }
        $balanceNow = round($balanceNow, 2);

        $days = [];
        for ($day = $first; $day <= $last; $day = $day->modify('+1 day')) {
            $days[$day->format('Y-m-d')] = ['date' => $day, 'items' => [], 'income' => 0.0, 'expense' => 0.0, 'balance' => null, 'is_past' => $day < $today, 'is_today' => $day == $today, 'is_low' => false];
        }
        $totals = ['real_income' => 0.0, 'real_expense' => 0.0, 'planned_income' => 0.0, 'planned_expense' => 0.0];

        // Passe: operations realisees du mois, et solde reconstitue en remontant depuis aujourd'hui.
        if ($first <= $today) {
            foreach ($this->transactionRepository->findForPeriod($user, $first, $today, true) as $transaction) {
                $account = $transaction->getAccount();
                if ($account === null || !isset($accountIds[(int) $account->getId()])) {
                    continue;
                }
                $key = $transaction->getDate()->format('Y-m-d');
                if (!isset($days[$key])) {
                    continue;
                }
                $days[$key]['items'][] = [
                    'label' => $this->encryption->decrypt($transaction->getEncryptedLabel()),
                    'amount' => $transaction->getAmount(),
                    'kind' => 'real',
                    'projected' => false,
                    'account' => $account,
                    'transaction' => $transaction,
                ];
                $isTransfer = in_array($transaction->getType(), ['transfer_in', 'transfer_out'], true);
                if (!$isTransfer) {
                    $bucket = $transaction->getAmount() >= 0 ? 'income' : 'expense';
                    $days[$key][$bucket] = round($days[$key][$bucket] + abs($transaction->getAmount()), 2);
                    $totals['real_' . $bucket] += abs($transaction->getAmount());
                }
            }
            // Solde en fin de journee: solde d'aujourd'hui moins ce qui est passe apres ce jour.
            $movements = [];
            foreach ($days as $key => $day) {
                $movements[$key] = array_sum(array_map(static fn (array $item): float => $item['amount'], $day['items']));
            }
            $after = 0.0;
            foreach (array_reverse(array_keys($days)) as $key) {
                if ($days[$key]['date'] > $today) {
                    continue;
                }
                $days[$key]['balance'] = round($balanceNow - $after, 2);
                $after += $movements[$key];
            }
        }

        // A venir: mouvements attendus, solde projete.
        $low = null;
        $endBalance = $balanceNow;
        if ($last > $today) {
            $timeline = $this->timeline($user, $today->modify('+1 day'), $last, $accounts);
            $running = $timeline['start'];
            foreach ($timeline['events'] as $event) {
                $running = $event['balance'];
                $key = $event['date']->format('Y-m-d');
                if (!isset($days[$key])) {
                    continue;
                }
                $days[$key]['items'][] = $event;
                $bucket = $event['amount'] >= 0 ? 'income' : 'expense';
                $days[$key][$bucket] = round($days[$key][$bucket] + abs($event['amount']), 2);
                $totals['planned_' . $bucket] += abs($event['amount']);
            }
            // Solde projete de chaque jour a venir: celui du dernier mouvement connu a cette date.
            $balanceByDay = [];
            foreach ($timeline['days'] as $day) {
                $balanceByDay[$day['date']->format('Y-m-d')] = $day['balance'];
            }
            $carried = $timeline['start'];
            ksort($balanceByDay);
            $pointer = array_keys($balanceByDay);
            $index = 0;
            foreach ($days as $key => $day) {
                if ($day['date'] <= $today) {
                    continue;
                }
                while ($index < count($pointer) && $pointer[$index] <= $key) {
                    $carried = $balanceByDay[$pointer[$index]];
                    ++$index;
                }
                $days[$key]['balance'] = $carried;
                if ($low === null || $carried < $low['balance']) {
                    $low = ['date' => $day['date'], 'balance' => $carried];
                }
            }
            $endBalance = $carried;
        } else {
            $endBalance = $days[$last->format('Y-m-d')]['balance'] ?? $balanceNow;
        }
        if ($low !== null) {
            $days[$low['date']->format('Y-m-d')]['is_low'] = true;
        }

        $firstKey = $first->format('Y-m-d');
        $firstDayMovement = array_sum(array_map(static fn (array $item): float => $item['amount'], $days[$firstKey]['items']));

        return [
            'month' => $first,
            'days' => $days,
            'low' => $low,
            'start_balance' => round(($days[$firstKey]['balance'] ?? $balanceNow) - $firstDayMovement, 2),
            'end_balance' => round($endBalance, 2),
            'totals' => array_map(static fn (float $value): float => round($value, 2), $totals),
        ];
    }

    /**
     * Tresorerie previsionnelle mois par mois: entrees, sorties (dont versements de nounou attendus), solde de fin de
     * mois et point bas; et les prets preleves sur ces comptes qui commencent ou se terminent sur la periode.
     *
     * @param list<BankAccount>|null $accounts
     *
     * @return array{start: float, months: list<array<string, mixed>>, low: ?array{date: \DateTimeImmutable, balance: float}, first_negative: ?\DateTimeImmutable, end: float, releases: list<array{name: string, date: \DateTimeImmutable, monthly: float}>, starts: list<array{name: string, date: \DateTimeImmutable, monthly: float}>}
     */
    public function monthlyProjection(User $user, int $months, ?array $accounts = null, ?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $months = max(1, min(36, $months));
        $end = $today->modify('first day of this month')->modify('+' . $months . ' months')->modify('last day of this month');
        $timeline = $this->timeline($user, $today->modify('+1 day'), $end, $accounts);

        $rows = [];
        for ($month = $today->modify('first day of this month'); $month <= $end; $month = $month->modify('+1 month')) {
            $rows[$month->format('Y-m')] = [
                'month' => $month,
                'income' => 0.0,
                'expense' => 0.0,
                'recurring' => 0.0,
                'loans' => 0.0,
                'planned' => 0.0,
                'nanny' => 0.0,
                'net' => 0.0,
                'end_balance' => null,
                'low' => null,
                'partial' => $month->format('Y-m') === $today->format('Y-m'),
            ];
        }

        $firstNegative = null;
        foreach ($timeline['events'] as $event) {
            $key = $event['date']->format('Y-m');
            if (!isset($rows[$key])) {
                continue;
            }
            if ($event['amount'] >= 0) {
                $rows[$key]['income'] += $event['amount'];
            } else {
                $rows[$key]['expense'] += abs($event['amount']);
            }
            $rows[$key][$event['kind'] === self::KIND_LOAN ? 'loans' : ($event['kind'] === self::KIND_RECURRING ? 'recurring' : 'planned')] += $event['amount'];
            if ($event['kind'] === self::KIND_NANNY && $event['amount'] < 0) {
                $rows[$key]['nanny'] += abs($event['amount']);
            }
            $rows[$key]['end_balance'] = $event['balance'];
            if ($rows[$key]['low'] === null || $event['balance'] < $rows[$key]['low']) {
                $rows[$key]['low'] = $event['balance'];
            }
            if ($firstNegative === null && $event['balance'] < 0) {
                $firstNegative = $event['date'];
            }
        }

        $carried = $timeline['start'];
        foreach ($rows as $key => $row) {
            foreach (['income', 'expense', 'recurring', 'loans', 'planned', 'nanny'] as $field) {
                $rows[$key][$field] = round($row[$field], 2);
            }
            $rows[$key]['net'] = round($row['income'] - $row['expense'], 2);
            $rows[$key]['end_balance'] = $row['end_balance'] ?? $carried;
            $rows[$key]['low'] = $row['low'] ?? $carried;
            $carried = $rows[$key]['end_balance'];
        }

        // Prets qui commencent ou se terminent sur la periode, preleves sur les comptes de la projection.
        $accountIds = [];
        foreach ($accounts ?? $this->operatingAccounts($user) as $account) {
            $accountIds[(int) $account->getId()] = true;
        }
        $releases = [];
        $starts = [];
        foreach ($this->loanCalculator->overview($user, $today)[BankLoanCalculator::STATUS_ACTIVE] as $loan) {
            if ($loan['debit_account'] === null || !isset($accountIds[(int) $loan['debit_account']->getId()])) {
                continue;
            }
            if ($loan['end_date'] !== null && $loan['end_date'] <= $end) {
                $releases[] = ['name' => $loan['name'], 'date' => $loan['end_date'], 'monthly' => (float) $loan['monthly']];
            }
            if ($loan['phase'] === BankLoanCalculator::PHASE_UPCOMING) {
                foreach ($loan['schedule'] as $item) {
                    if ((float) $item['payment'] <= 0.005) {
                        continue;
                    }
                    if ($item['date'] > $today && $item['date'] <= $end) {
                        $starts[] = ['name' => $loan['name'], 'date' => $item['date'], 'monthly' => round((float) $item['payment'], 2)];
                    }
                    break;
                }
            }
        }
        usort($releases, static fn (array $left, array $right): int => $left['date'] <=> $right['date']);
        usort($starts, static fn (array $left, array $right): int => $left['date'] <=> $right['date']);

        return [
            'start' => $timeline['start'],
            'months' => array_values($rows),
            'low' => $timeline['low'],
            'first_negative' => $firstNegative,
            'end' => $timeline['end'],
            'releases' => $releases,
            'starts' => $starts,
        ];
    }

    /** @return list<BankAccount> comptes actifs qui portent des operations (tout sauf les prets) */
    public function operatingAccounts(User $user): array
    {
        return array_values(array_filter($this->accountRepository->findActiveForUser($user), static fn (BankAccount $account): bool => !$account->isLoan()));
    }

    /** @return list<BankAccount> comptes courants: ceux du reste a vivre et des projections */
    public function spendableAccounts(User $user): array
    {
        return array_values(array_filter($this->accountRepository->findActiveForUser($user), fn (BankAccount $account): bool => $this->accountManager->countsForSpendableBalance($account)));
    }

    /**
     * Ajoute a une projection mensuelle un scenario: les depenses courantes et revenus irreguliers moyens,
     * repartis sur chaque mois, et des hypotheses datees. Le mois en cours ne recoit que la part des
     * jours qui restent. Un mois qui a deja un versement de nounou attendu dans ses sorties recoit d'autant
     * moins de depenses courantes, au plus la part nounou de ces depenses ($nannyShare, 0: pas de retrait).
     *
     * @param array<string, mixed>                                        $projection resultat de monthlyProjection()
     * @param list<array{date: \DateTimeImmutable, amount: float, label: string}> $extras     mouvements des hypotheses
     *
     * @return array<string, mixed> la projection, avec pour chaque mois "extra" (et son detail: "scenario_spending",
     *                              "scenario_income", "nanny_cut", "hypotheses"), "scenario_balance" et "scenario_low"
     */
    public function withScenario(array $projection, float $monthlySpending, float $monthlyIncome, array $extras, ?\DateTimeImmutable $today = null, float $nannyShare = 0.0): array
    {
        $today ??= new \DateTimeImmutable('today');
        $byMonth = [];
        foreach ($extras as $extra) {
            $byMonth[$extra['date']->format('Y-m')] = ($byMonth[$extra['date']->format('Y-m')] ?? 0.0) + $extra['amount'];
        }
        $cumulative = 0.0;
        $firstNegative = null;
        $low = null;
        foreach ($projection['months'] as $index => $row) {
            $share = 1.0;
            if ($row['partial']) {
                $daysInMonth = (int) $today->format('t');
                $share = ($daysInMonth - (int) $today->format('j')) / $daysInMonth;
            }
            $hypotheses = $byMonth[$row['month']->format('Y-m')] ?? 0.0;
            $nannyCut = round(max(0.0, min((float) ($row['nanny'] ?? 0.0), $nannyShare * $share, $monthlySpending * $share)), 2);
            $extra = round(($monthlyIncome - $monthlySpending) * $share + $nannyCut + $hypotheses, 2);
            // Point bas du mois dans le scenario: celui des engagements, decale du cumul deja acquis,
            // et de l'effet du mois s'il est defavorable.
            $scenarioLow = round($row['low'] + $cumulative + min(0.0, $extra), 2);
            $cumulative = round($cumulative + $extra, 2);
            $balance = round($row['end_balance'] + $cumulative, 2);
            $projection['months'][$index]['extra'] = $extra;
            $projection['months'][$index]['scenario_spending'] = round($monthlySpending * $share, 2);
            $projection['months'][$index]['scenario_income'] = round($monthlyIncome * $share, 2);
            $projection['months'][$index]['nanny_cut'] = $nannyCut;
            $projection['months'][$index]['hypotheses'] = round($hypotheses, 2);
            $projection['months'][$index]['scenario_balance'] = $balance;
            $projection['months'][$index]['scenario_low'] = $scenarioLow;
            if ($firstNegative === null && min($balance, $scenarioLow) < 0) {
                $firstNegative = $row['month'];
            }
            if ($low === null || $scenarioLow < $low['balance']) {
                $low = ['month' => $row['month'], 'balance' => $scenarioLow];
            }
        }
        $projection['scenario_end'] = round($projection['end'] + $cumulative, 2);
        $projection['scenario_first_negative'] = $firstNegative;
        $projection['scenario_low'] = $low;

        return $projection;
    }

    /**
     * Comptes dont le solde prevu passe sous leur seuil dans les jours qui viennent.
     *
     * @return list<array{account: BankAccount, threshold: float, date: \DateTimeImmutable, balance: float}>
     */
    public function lowBalanceWarnings(User $user, int $days = 30, ?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $warnings = [];
        foreach ($this->operatingAccounts($user) as $account) {
            $threshold = $account->getLowBalanceThreshold();
            if ($threshold === null) {
                continue;
            }
            $timeline = $this->timeline($user, $today->modify('+1 day'), $today->modify('+' . $days . ' days'), [$account]);
            $low = $timeline['low'] !== null && $timeline['low']['balance'] < $timeline['start']
                ? $timeline['low']
                : ['date' => $today, 'balance' => $timeline['start']];
            if ($low['balance'] < $threshold) {
                $warnings[] = ['account' => $account, 'threshold' => $threshold, 'date' => $low['date'], 'balance' => $low['balance']];
            }
        }

        return $warnings;
    }
}
