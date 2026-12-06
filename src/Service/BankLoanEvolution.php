<?php

namespace App\Service;

use App\Entity\BankAccount;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Repository\BankAccountRepository;

/**
 * Evolution des prets mois par mois, pour la fenetre « Evolution » de la page Prets et de la fiche d'un pret:
 * capital restant du, mensualites (part de capital, d'interets, d'assurance), taux d'endettement, reste a vivre.
 *
 * Passe: les echeances realisees de tous les prets, en cours, termines et clotures. Le capital d'avant le capital
 * constate est reconstitue a rebours a partir de ce constat, avec le modele de BankLoanAmortization; apres le
 * constat, il suit les echeances comme dans BankLoanCalculator.
 * Avenir: l'echeancier des prets en cours (BankLoanCalculator), jusqu'a 40 ans.
 * Taux d'endettement et reste a vivre: ceux de BankBudgetEvolution (source unique), ajoutes par
 * attachBudget(); build() seul les laisse vides.
 * Debuts de pret: premiere echeance d'un pret qui commence plus tard; fonds verses et debut du
 * remboursement d'un pret avec differe. Un pret saisi deja en cours n'a pas de debut connu, donc pas de marque.
 */
final class BankLoanEvolution
{
    public const MAX_FUTURE_MONTHS = 480;

    public function __construct(
        private readonly BankLoanCalculator $calculator,
        private readonly BankAccountRepository $accountRepository,
    ) {
    }

    /**
     * @param array<string, mixed> $overview   resultat de BankLoanCalculator::overview()
     * @param array<string, mixed> $indicators resultat de BankDebtCapacityService::indicators()
     * @param BankAccount|null     $focus      un seul pret (fiche d'un pret): ses courbes, sa part du taux, le reste a vivre global
     *
     * @return array<string, mixed>
     */
    public function build(User $user, array $overview, array $indicators, ?BankAccount $focus = null, ?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $current = $today->modify('first day of this month');

        $rows = [];
        foreach ([BankLoanCalculator::STATUS_ACTIVE, BankLoanCalculator::STATUS_INCOMPLETE, BankLoanCalculator::STATUS_FINISHED] as $status) {
            foreach ($overview[$status] as $row) {
                $rows[] = $row;
            }
        }
        foreach ($this->accountRepository->findBy(['user' => $user, 'type' => BankAccount::TYPE_LOAN]) as $account) {
            if ($account->isArchived()) {
                $row = $this->calculator->describe($account, null, null, $today);
                $row['closed'] = true;
                $rows[] = $row;
            }
        }

        $loans = [];
        $first = $current;
        $last = $current;
        foreach ($rows as $row) {
            $loan = $this->loanSeries($row, $today);
            if ($loan === null) {
                continue;
            }
            $loans[] = $loan;
            if ($loan['first'] < $first) {
                $first = $loan['first'];
            }
            if ($loan['last'] > $last) {
                $last = $loan['last'];
            }
        }
        $limit = $current->modify('+' . (self::MAX_FUTURE_MONTHS - 1) . ' months');
        $truncated = $last > $limit;
        if ($truncated) {
            $last = $limit;
        }

        $months = [];
        for ($month = $first; $month <= $last; $month = $month->modify('+1 month')) {
            $months[] = $month->format('Y-m');
        }
        $count = count($months);
        $todayIndex = (int) array_search($current->format('Y-m'), $months, true);

        $total = ['capital' => array_fill(0, $count, 0.0), 'payment' => array_fill(0, $count, 0.0), 'principal' => array_fill(0, $count, 0.0), 'interest' => array_fill(0, $count, 0.0), 'insurance' => array_fill(0, $count, 0.0)];
        $perLoan = [];
        $ends = [];
        $starts = [];
        $unknownCapital = [];
        foreach ($loans as $loan) {
            $capital = array_fill(0, $count, null);
            $payment = array_fill(0, $count, 0.0);
            $principal = array_fill(0, $count, 0.0);
            $interest = array_fill(0, $count, 0.0);
            $insurance = array_fill(0, $count, 0.0);
            $carry = null;
            $started = false;
            foreach ($months as $index => $key) {
                $data = $loan['months'][$key] ?? null;
                if (!$started && $data === null && $key !== $loan['first']->format('Y-m')) {
                    continue;
                }
                $started = true;
                if ($key > $loan['last']->format('Y-m')) {
                    // Apres sa fin, un pret ne doit plus rien; un pret incomplet n'a pas d'echeancier: inconnu.
                    $capital[$index] = $loan['status'] === BankLoanCalculator::STATUS_INCOMPLETE ? null : 0.0;
                    continue;
                }
                if ($data !== null) {
                    $payment[$index] = $data['payment'];
                    $principal[$index] = $data['principal'];
                    $interest[$index] = $data['interest'];
                    $insurance[$index] = $data['insurance'];
                    if ($data['capital'] !== null) {
                        $carry = $data['capital'];
                    }
                }
                if ($key === $current->format('Y-m') && $loan['current_capital'] !== null && ($data === null || $data['capital'] === null)) {
                    $carry = $loan['current_capital'];
                }
                $capital[$index] = $carry;
            }
            if ($loan['capital_unknown']) {
                $unknownCapital[] = $loan['name'];
            }
            foreach (array_keys($months) as $index) {
                $total['capital'][$index] += $capital[$index] ?? 0.0;
                $total['payment'][$index] += $payment[$index];
                $total['principal'][$index] += $principal[$index];
                $total['interest'][$index] += $interest[$index];
                $total['insurance'][$index] += $insurance[$index];
            }
            $endIndex = array_search($loan['last']->format('Y-m'), $months, true);
            if ($loan['ends'] && $endIndex !== false) {
                $ends[] = ['index' => $endIndex, 'loan' => $loan['id'], 'name' => $loan['name'], 'freed' => round($loan['freed'], 2), 'past' => $endIndex < $todayIndex];
            }
            foreach ($loan['starts'] as $start) {
                $startIndex = array_search($start['date']->format('Y-m'), $months, true);
                if ($startIndex !== false) {
                    $starts[] = [
                        'index' => $startIndex,
                        'loan' => $loan['id'],
                        'name' => $loan['name'],
                        'kind' => $start['kind'],
                        'date' => $start['date']->format('Y-m-d'),
                        'amount' => round($start['amount'], 2),
                        'until' => $start['until']?->format('Y-m-d'),
                        'past' => $start['date'] <= $today,
                    ];
                }
            }
            $perLoan[] = [
                'id' => $loan['id'],
                'name' => $loan['name'],
                'status' => $loan['status'],
                'rated' => $loan['rated'],
                'initial' => $loan['initial'],
                'capital' => array_map(static fn (?float $value): ?float => $value === null ? null : round($value, 2), $capital),
                'payment' => array_map(static fn (float $value): float => round($value, 2), $payment),
                'principal' => array_map(static fn (float $value): float => round($value, 2), $principal),
                'interest' => array_map(static fn (float $value): float => round($value, 2), $interest),
                'insurance' => array_map(static fn (float $value): float => round($value, 2), $insurance),
            ];
        }
        foreach ($total as $name => $values) {
            $total[$name] = array_map(static fn (float $value): float => round($value, 2), $values);
        }
        $unknown = array_fill(0, $count, null);
        $total['income'] = $unknown;
        $total['ratio'] = $unknown;
        $total['living'] = $unknown;
        usort($ends, static fn (array $left, array $right): int => $left['index'] <=> $right['index']);
        $order = ['funds' => 0, 'first' => 1, 'repayment' => 1];
        usort($starts, static fn (array $left, array $right): int => [$left['index'], $order[$left['kind']]] <=> [$right['index'], $order[$right['kind']]]);

        $result = [
            'months' => $months,
            'today_index' => $todayIndex,
            'limit' => (float) $indicators['limit'],
            'truncated' => $truncated,
            'unknown_capital' => $unknownCapital,
            'total' => $total,
            'loans' => $perLoan,
            'starts' => $starts,
            'ends' => $ends,
            'focus' => null,
            'budget' => null,
        ];

        if ($focus !== null) {
            $own = null;
            foreach ($perLoan as $loan) {
                if ($loan['id'] === $focus->getPublicId()) {
                    $own = $loan;
                }
            }
            $result['focus'] = $own === null ? null : [
                'id' => $own['id'],
                'name' => $own['name'],
                'status' => $own['status'],
                'rated' => $own['rated'],
                'capital' => $own['capital'],
                'payment' => $own['payment'],
                'principal' => $own['principal'],
                'interest' => $own['interest'],
                'insurance' => $own['insurance'],
                'ratio' => $unknown,
            ];
            $result['ends'] = array_values(array_filter($ends, static fn (array $end): bool => $end['loan'] === $focus->getPublicId()));
            $result['starts'] = array_values(array_filter($starts, static fn (array $start): bool => $start['loan'] === $focus->getPublicId()));
            $result['loans'] = [];
        }

        return $result;
    }

    /**
     * Taux d'endettement, reste a vivre et revenus du graphique de l'accueil (BankBudgetEvolution::build), replaces
     * sur les mois des prets. Hors des mois de l'accueil (historique des comptes courants incomplet): inconnus.
     * Fiche d'un pret: sa part du taux = sa mensualite / les revenus du mois.
     *
     * @param array<string, mixed> $data   resultat de build()
     * @param array<string, mixed> $budget resultat de BankBudgetEvolution::build()
     *
     * @return array<string, mixed>
     */
    public function attachBudget(array $data, array $budget): array
    {
        $position = array_flip($budget['months']);
        $count = count($data['months']);
        $income = array_fill(0, $count, null);
        $living = array_fill(0, $count, null);
        $ratio = array_fill(0, $count, null);
        if ($budget['has_accounts']) {
            foreach ($data['months'] as $index => $key) {
                if (!isset($position[$key])) {
                    continue;
                }
                $at = $position[$key];
                $income[$index] = $budget['total']['income'][$at];
                $living[$index] = $budget['total']['living'][$at];
                $ratio[$index] = $budget['total']['ratio'][$at];
            }
        }
        $data['total']['income'] = $income;
        $data['total']['living'] = $living;
        $data['total']['ratio'] = $ratio;
        if ($data['focus'] !== null) {
            $data['focus']['ratio'] = array_map(
                static fn (float $payment, ?float $revenue): ?float => $revenue !== null && $revenue > 0 ? round($payment / $revenue * 100, 1) : null,
                $data['focus']['payment'],
                $income,
            );
        }
        $data['budget'] = [
            'has_accounts' => $budget['has_accounts'],
            'first' => $budget['has_accounts'] ? ($budget['months'][0] ?? null) : null,
            'history_start' => $budget['history_start'],
            'partial_month' => $budget['partial_month'],
            'has_anticipated' => $budget['has_anticipated'] ?? false,
        ];

        return $data;
    }

    /**
     * Debuts connus d'un pret: premiere echeance (pret qui commence plus tard, sans differe), ou fonds verses et
     * debut du remboursement (pret avec differe).
     *
     * @param array<string, mixed> $row ligne de BankLoanCalculator::describe()
     *
     * @return list<array{kind: string, date: \DateTimeImmutable, amount: float, until: ?\DateTimeImmutable}>
     */
    private static function starts(array $row): array
    {
        $starts = [];
        $deferral = $row['deferral'] ?? null;
        if (is_array($deferral) && ($deferral['funds_date'] ?? null) instanceof \DateTimeInterface) {
            $until = $deferral['until'] ?? null;
            $starts[] = [
                'kind' => 'funds',
                'date' => \DateTimeImmutable::createFromInterface($deferral['funds_date'])->setTime(0, 0),
                'amount' => (float) ($deferral['payment'] ?? 0.0),
                'until' => $until instanceof \DateTimeInterface ? \DateTimeImmutable::createFromInterface($until)->setTime(0, 0) : null,
            ];
        }
        $firstCapital = $row['first_capital_date'] ?? null;
        if ($firstCapital instanceof \DateTimeInterface) {
            $starts[] = [
                'kind' => is_array($deferral) ? 'repayment' : 'first',
                'date' => \DateTimeImmutable::createFromInterface($firstCapital)->setTime(0, 0),
                'amount' => (float) ($row['monthly'] ?? 0.0),
                'until' => null,
            ];
        }

        return $starts;
    }

    /**
     * Mois d'un pret: echeances realisees (passe) puis echeancier (avenir).
     *
     * @param array<string, mixed> $row ligne de BankLoanCalculator::describe()
     *
     * @return array<string, mixed>|null null quand le pret n'a ni echeance realisee ni echeance a venir
     */
    private function loanSeries(array $row, \DateTimeImmutable $today): ?array
    {
        $rate = $row['rate'] !== null ? (float) $row['rate'] : null;
        $insurance = (float) ($row['insurance'] ?? 0.0);
        $referenceCapital = $row['reference_capital'] !== null ? (float) $row['reference_capital'] : null;
        $referenceDate = $row['reference_date'] !== null ? \DateTimeImmutable::createFromInterface($row['reference_date'])->setTime(0, 0) : null;

        /** @var list<BankTransaction> $realized */
        $realized = $row['realized'];
        $events = [];
        // Capital avant et apres chaque echeance depuis le constat, tel que le calcule le pret (differe compris:
        // un prelevement de differe ne rembourse pas de capital, les interets non payes s'y ajoutent).
        $known = [];
        $accruals = [];
        foreach ($row['history'] ?? [] as $entry) {
            if ($entry['transaction'] !== null) {
                $known[spl_object_id($entry['transaction'])] = $entry;
            } else {
                $accruals[] = $entry;
            }
        }
        $deferralPaysInsurance = (bool) ($row['deferral']['insurance_paid'] ?? false);
        foreach ($realized as $transaction) {
            $entry = $known[spl_object_id($transaction)] ?? null;
            $events[] = ['date' => \DateTimeImmutable::createFromInterface($transaction->getDate())->setTime(0, 0), 'payment' => $transaction->getAbsoluteAmount(), 'before' => null, 'after' => null, 'kind' => $entry['kind'] ?? BankLoanCalculator::KIND_CAPITAL, 'known' => $entry];
        }

        if ($referenceCapital !== null) {
            $capital = $referenceCapital;
            foreach ($events as $index => $event) {
                if ($referenceDate === null || $event['date'] > $referenceDate) {
                    if ($event['known'] !== null) {
                        $events[$index]['before'] = (float) $event['known']['before'];
                        $events[$index]['after'] = (float) $event['known']['after'];
                        $capital = (float) $event['known']['after'];
                        continue;
                    }
                    $events[$index]['before'] = $capital;
                    $capital = max(0.0, round($capital - BankLoanAmortization::capitalPart($capital, $rate, $event['payment'], $insurance), 2));
                    $events[$index]['after'] = $capital;
                }
            }
            $capital = $referenceCapital;
            for ($index = count($events) - 1; $index >= 0; --$index) {
                if ($referenceDate !== null && $events[$index]['date'] <= $referenceDate) {
                    $events[$index]['after'] = $capital;
                    $capital = self::capitalBefore($capital, $rate, $events[$index]['payment'], $insurance);
                    $events[$index]['before'] = $capital;
                }
            }
        }

        $months = [];
        $add = static function (string $key, float $payment, float $principal, float $interest, float $insuranceShare, ?float $capitalAfter) use (&$months): void {
            $months[$key] ??= ['payment' => 0.0, 'principal' => 0.0, 'interest' => 0.0, 'insurance' => 0.0, 'capital' => null];
            $months[$key]['payment'] += $payment;
            $months[$key]['principal'] += $principal;
            $months[$key]['interest'] += $interest;
            $months[$key]['insurance'] += $insuranceShare;
            if ($capitalAfter !== null) {
                $months[$key]['capital'] = $capitalAfter;
            }
        };

        // Le pret existe au moins depuis son capital constate: il apparait des ce mois-la, meme sans echeance realisee.
        if ($referenceCapital !== null && $referenceDate !== null) {
            $add($referenceDate->format('Y-m'), 0.0, 0.0, 0.0, 0.0, $referenceCapital);
        }
        foreach ($events as $event) {
            if ($event['kind'] === BankLoanCalculator::KIND_DEFERRAL) {
                // Prelevement de differe: interets et/ou assurance, pas de capital.
                $insuranceShare = $deferralPaysInsurance ? min($insurance, $event['payment']) : 0.0;
                $add($event['date']->format('Y-m'), $event['payment'], 0.0, max(0.0, $event['payment'] - $insuranceShare), $insuranceShare, $event['after']);
                continue;
            }
            $interest = $event['before'] !== null ? BankLoanAmortization::interest($event['before'], $rate) : 0.0;
            $insuranceShare = min($insurance, $event['payment']);
            $interest = min($interest, max(0.0, $event['payment'] - $insuranceShare));
            $add($event['date']->format('Y-m'), $event['payment'], max(0.0, $event['payment'] - $interest - $insuranceShare), $interest, $insuranceShare, $event['after']);
        }
        // Mois de differe sans prelevement (differe total): seul le capital bouge.
        foreach ($accruals as $entry) {
            $add($entry['date']->format('Y-m'), 0.0, 0.0, 0.0, 0.0, (float) $entry['after']);
        }

        // Un pret cloture n'a plus d'avenir, meme si son capital n'etait pas solde a la cloture.
        $active = $row['status'] === BankLoanCalculator::STATUS_ACTIVE && empty($row['closed']);
        $lastDate = $events !== [] ? $events[count($events) - 1]['date'] : null;
        if ($active) {
            foreach ($row['schedule'] as $item) {
                $date = \DateTimeImmutable::createFromInterface($item['date']);
                $insuranceShare = (float) ($item['insurance_paid'] ?? min($insurance, (float) $item['interest']));
                $interest = max(0.0, (float) $item['interest'] - $insuranceShare);
                $add($date->format('Y-m'), (float) $item['payment'], max(0.0, (float) $item['payment'] - $interest - $insuranceShare), $interest, $insuranceShare, (float) $item['remaining']);
                $lastDate = $date;
            }
        }

        if ($months === [] && !($active && $row['remaining'] !== null)) {
            return null;
        }

        $current = $today->modify('first day of this month');
        $firstDate = $events !== [] ? $events[0]['date'] : null;
        if ($referenceCapital !== null && $referenceDate !== null && ($firstDate === null || $referenceDate < $firstDate)) {
            $firstDate = $referenceDate;
        }
        $first = $firstDate !== null ? $firstDate->modify('first day of this month') : $current;
        if ($first > $current && $active) {
            $first = $current;
        }
        // Un debut connu (fonds verses avant le capital constate, par exemple) reste dans la periode du pret.
        $starts = self::starts($row);
        foreach ($starts as $start) {
            $month = $start['date']->modify('first day of this month');
            if ($month < $first) {
                $first = $month;
            }
        }
        $last = $lastDate !== null ? $lastDate->modify('first day of this month') : $current;
        if ($active && $last < $current) {
            $last = $current;
        }
        // Fin marquee: pret termine ou cloture, ou pret en cours dont la fin est calculable. Un pret incomplet
        // (sans echeancier) ou qui ne se rembourse pas (echeance sous les interets) n'a pas de fin connue.
        $ends = $row['status'] === BankLoanCalculator::STATUS_FINISHED || !empty($row['closed'])
            || ($active && $row['end_date'] !== null && !$row['never_ends']);

        return [
            'id' => $row['account']->getPublicId(),
            'name' => $row['name'],
            'status' => !empty($row['closed']) ? 'closed' : $row['status'],
            // Taux renseigne et non nul: sinon la mensualite entiere compte en capital rembourse (note de la fenetre).
            'rated' => $rate !== null && $rate > 0.0,
            'initial' => $row['initial'] !== null ? (float) $row['initial'] : null,
            'months' => $months,
            'first' => $first,
            'last' => $last,
            'current_capital' => $active && $row['remaining'] !== null ? (float) $row['remaining'] : null,
            'capital_unknown' => $referenceCapital === null,
            'ends' => $ends,
            'starts' => $starts,
            'freed' => (float) ($row['monthly'] ?? ($events !== [] ? $events[count($events) - 1]['payment'] : 0.0)),
        ];
    }

    /** Capital avant une echeance, connaissant le capital apres (inverse de BankLoanAmortization::capitalPart). */
    private static function capitalBefore(float $after, ?float $rate, float $payment, float $insurance): float
    {
        $net = $payment - max(0.0, $insurance);
        if ($rate === null || $rate <= 0.0) {
            return round($after + max(0.0, $net), 2);
        }
        $before = ($after + $net) / (1 + $rate / 1200);
        if ($net - $before * $rate / 1200 <= 0.0) {
            return round($after, 2);
        }

        return round($before, 2);
    }
}
