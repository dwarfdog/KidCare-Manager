<?php

namespace App\Service;

use App\Entity\User;
use App\Repository\BankAccountRepository;
use App\Repository\BankRecurringRuleRepository;

/**
 * Capacite a supporter des mensualites: taux d'endettement, reste a vivre apres charges fixes,
 * calendrier de liberation, trajectoire de la dette et simulations (nouveau pret, remboursement anticipe).
 *
 * Revenus et charges fixes: recurrences pas encore terminees (celles qui commencent plus tard comprises), ramenees au mois,
 * des comptes courants, avec la meme regle que le graphique de l'accueil (BankBudgetEvolution::ruleTarget):
 * virements recurrents vers l'epargne comptes en charges; virements entre comptes courants et retraits d'epargne
 * ignores.
 */
final class BankDebtCapacityService
{
    /** Repere usuel des banques: mensualites inferieures ou egales a 35 % des revenus. */
    public const DEBT_RATIO_LIMIT = 35.0;

    public function __construct(
        private readonly BankRecurringRuleRepository $ruleRepository,
        private readonly BankRecurringSchedule $schedule,
        private readonly BankAccountRepository $accountRepository,
        private readonly BankAnticipatedChargeReader $anticipated,
    ) {
    }

    /**
     * @param array<string, mixed> $overview resultat de BankLoanCalculator::overview()
     *
     * @return array{income: float, fixed_charges: float, loans: float, debt_ratio: ?float, limit: float, living_after_fixed: float, max_additional_payment: float, income_rule_count: int}
     */
    public function indicators(User $user, array $overview, ?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $accountIds = BankBudgetEvolution::currentAccountIds($this->accountRepository->findActiveForUser($user));
        $income = 0.0;
        $fixedCharges = 0.0;
        $incomeRules = 0;
        foreach ($this->ruleRepository->findActiveForUser($user) as $rule) {
            if (!BankBudgetEvolution::notEnded($rule, $today)) {
                continue;
            }
            $target = BankBudgetEvolution::ruleTarget($rule, $accountIds);
            if ($target === null) {
                continue;
            }
            $monthly = abs($this->schedule->monthlyEquivalent($rule));
            if ($target === 'income') {
                $income += $monthly;
                ++$incomeRules;
            } else {
                $fixedCharges += $monthly;
            }
        }
        // Charges anticipees pas encore terminees: une annuelle compte pour un douzieme.
        $anticipated = $this->anticipated->monthlyEquivalent($user, $accountIds, $today);
        $fixedCharges += $anticipated;
        $loans = (float) $overview['totals']['monthly'];

        return [
            'income' => round($income, 2),
            'fixed_charges' => round($fixedCharges, 2),
            'anticipated_charges' => $anticipated,
            'loans' => round($loans, 2),
            'debt_ratio' => $income > 0 ? round($loans / $income * 100, 1) : null,
            'limit' => self::DEBT_RATIO_LIMIT,
            'living_after_fixed' => round($income - $fixedCharges - $loans, 2),
            'max_additional_payment' => round(max(0.0, $income * self::DEBT_RATIO_LIMIT / 100 - $loans), 2),
            'income_rule_count' => $incomeRules,
        ];
    }

    /**
     * Prets en cours dans l'ordre ou ils se terminent, avec la mensualite liberee a chaque fin.
     *
     * @param array<string, mixed> $indicators
     * @param array<string, mixed> $overview
     *
     * @return list<array{loan: array<string, mixed>, end_date: ?\DateTimeImmutable, monthly: float, freed_total: float, loans_after: float, ratio_after: ?float}>
     */
    public function releaseCalendar(array $indicators, array $overview): array
    {
        $loans = $overview[BankLoanCalculator::STATUS_ACTIVE];
        usort($loans, static function (array $left, array $right): int {
            if ($left['end_date'] === null || $right['end_date'] === null) {
                return ($left['end_date'] === null) <=> ($right['end_date'] === null);
            }

            return $left['end_date'] <=> $right['end_date'];
        });

        $rows = [];
        $freed = 0.0;
        $payments = self::paymentsByMonth($overview);
        foreach ($loans as $loan) {
            if ($loan['end_date'] !== null) {
                $freed += (float) $loan['monthly'];
                // Mensualites dues le mois qui suit cette fin, d'apres les echeanciers: un pret qui commence plus tard y
                // compte deja s'il a demarre, et une mensualite pas encore due n'est jamais retiree.
                $after = round($payments[$loan['end_date']->modify('first day of next month')->format('Y-m')] ?? 0.0, 2);
            } else {
                $after = round($indicators['loans'] - $freed, 2);
            }
            $rows[] = [
                'loan' => $loan,
                'end_date' => $loan['end_date'],
                'monthly' => (float) $loan['monthly'],
                'freed_total' => $loan['end_date'] !== null ? round($freed, 2) : 0.0,
                'loans_after' => $after,
                'ratio_after' => $loan['end_date'] !== null && $indicators['income'] > 0 ? round($after / $indicators['income'] * 100, 1) : null,
            ];
        }

        return $rows;
    }

    /**
     * Total des echeances de tous les prets en cours, par mois (AAAA-MM), d'apres leurs echeanciers: prelevements de
     * differe et echeances de capital, mois reportes exclus.
     *
     * @param array<string, mixed> $overview
     *
     * @return array<string, float>
     */
    private static function paymentsByMonth(array $overview): array
    {
        $payments = [];
        foreach ($overview[BankLoanCalculator::STATUS_ACTIVE] as $loan) {
            foreach ($loan['schedule'] as $item) {
                $key = $item['date']->format('Y-m');
                $payments[$key] = ($payments[$key] ?? 0.0) + (float) $item['payment'];
            }
        }
        ksort($payments);

        return $payments;
    }

    /**
     * Dette totale mois par mois jusqu'a la fin du dernier pret.
     *
     * @param array<string, mixed> $overview
     *
     * @return array{labels: list<string>, keys: list<string>, values: list<float>, monthly: list<float>, debt_free: ?\DateTimeImmutable, truncated: bool}
     */
    public function trajectory(array $overview, int $maxMonths = 480): array
    {
        $loans = $overview[BankLoanCalculator::STATUS_ACTIVE];
        $start = (new \DateTimeImmutable('today'))->modify('first day of this month');

        $lastMonth = $start;
        $series = [];
        foreach ($loans as $index => $loan) {
            $byMonth = [];
            $paymentByMonth = [];
            foreach ($loan['schedule'] as $item) {
                $key = $item['date']->format('Y-m');
                $byMonth[$key] = $item['remaining'];
                $paymentByMonth[$key] = ($paymentByMonth[$key] ?? 0.0) + $item['payment'];
                if ($item['date'] > $lastMonth) {
                    $lastMonth = $item['date']->modify('first day of this month');
                }
            }
            $series[$index] = ['start' => (float) $loan['remaining'], 'remaining' => $byMonth, 'payments' => $paymentByMonth];
        }

        $labels = [];
        $keys = [];
        $values = [];
        $monthly = [];
        $current = array_map(static fn (array $serie): float => $serie['start'], $series);
        $truncated = false;
        $debtFree = null;
        for ($month = $start, $count = 0; $month <= $lastMonth; $month = $month->modify('+1 month'), ++$count) {
            if ($count >= $maxMonths) {
                $truncated = true;
                break;
            }
            $key = $month->format('Y-m');
            $payments = 0.0;
            foreach ($series as $index => $serie) {
                if (isset($serie['remaining'][$key])) {
                    $current[$index] = $serie['remaining'][$key];
                }
                $payments += $serie['payments'][$key] ?? 0.0;
            }
            $labels[] = $month->format('m/Y');
            $keys[] = $key;
            $values[] = round(array_sum($current), 2);
            $monthly[] = round($payments, 2);
        }

        if (!$truncated && $loans !== [] && !$overview['totals']['has_open_ended']) {
            $debtFree = $overview['totals']['debt_free_date'];
        }

        return ['labels' => $labels, 'keys' => $keys, 'values' => $values, 'monthly' => $monthly, 'debt_free' => $debtFree, 'truncated' => $truncated];
    }

    /**
     * Premier mois du nouveau pret (de $start, sur $months mois) ou les echeances deja prevues plus sa mensualite
     * depassent le repere, avec le taux atteint; null si chaque mois tient.
     *
     * @param array<string, float> $payments echeances prevues par mois AAAA-MM (paymentsByMonth)
     *
     * @return ?array{month: \DateTimeImmutable, ratio: float}
     */
    private static function firstBreach(array $payments, float $monthly, float $income, \DateTimeImmutable $start, int $months): ?array
    {
        if ($income <= 0) {
            return null;
        }
        $first = $start->format('Y-m');
        $last = $start->modify('+' . ($months - 1) . ' months')->format('Y-m');
        foreach ($payments as $key => $amount) {
            if ($key < $first || $key > $last) {
                continue;
            }
            $ratio = round(($amount + $monthly) / $income * 100, 1);
            if ($ratio > self::DEBT_RATIO_LIMIT) {
                return ['month' => new \DateTimeImmutable($key . '-01'), 'ratio' => $ratio];
            }
        }

        return null;
    }

    /**
     * Effet d'un nouveau pret sur le taux d'endettement et le reste a vivre.
     * Deux valeurs suffisent parmi montant, duree et mensualite; la troisieme est calculee.
     *
     * @param array<string, mixed> $indicators
     * @param array<string, mixed> $overview
     *
     * @return array<string, mixed>
     */
    public function simulateNewLoan(array $indicators, array $overview, ?float $amount, ?int $months, ?float $rate, ?float $monthly): array
    {
        $amount = $amount !== null && $amount > 0 ? $amount : null;
        $months = $months !== null && $months > 0 ? min($months, 600) : null;
        $monthly = $monthly !== null && $monthly > 0 ? $monthly : null;
        $rate = $rate !== null && $rate > 0 ? min($rate, 30.0) : null;

        if ($monthly === null && $amount !== null && $months !== null) {
            $monthly = self::annuity($amount, $rate, $months);
        } elseif ($months === null && $amount !== null && $monthly !== null) {
            $months = BankLoanAmortization::monthsToRepay($amount, $monthly, $rate);
            if ($months === null) {
                throw new \InvalidArgumentException('Cette mensualité ne couvre pas les intérêts : le prêt ne se rembourserait jamais.');
            }
        } elseif ($amount === null && $monthly !== null && $months !== null) {
            $amount = self::principal($monthly, $rate, $months);
        }
        if ($monthly === null || $months === null || $amount === null) {
            throw new \InvalidArgumentException('Renseignez au moins deux valeurs parmi le montant, la durée et la mensualité.');
        }

        $loansAfter = round($indicators['loans'] + $monthly, 2);
        $income = (float) $indicators['income'];
        $ratioAfter = $income > 0 ? round($loansAfter / $income * 100, 1) : null;
        $today = new \DateTimeImmutable('today');

        // « Supportable » seulement si chaque mois du nouveau pret reste sous le repere, prets qui commencent plus tard
        // compris. Sinon: dernier mois supportable et taux atteint le mois suivant.
        $payments = $income > 0 ? self::paymentsByMonth($overview) : [];
        $start = $today->modify('first day of next month');
        $feasibleNow = $ratioAfter !== null && $ratioAfter <= self::DEBT_RATIO_LIMIT;
        $breach = $feasibleNow ? self::firstBreach($payments, $monthly, $income, $start, $months) : null;
        $feasibleUntil = null;
        if ($breach !== null) {
            $feasibleNow = false;
            if ($breach['month'] > $start) {
                $feasibleUntil = $breach['month']->modify('-1 month');
            }
        }

        // Premiere date a partir de laquelle la mensualite tient sous le repere, compte tenu des prets qui se terminent.
        $feasibleFrom = null;
        if (!$feasibleNow && $income > 0) {
            foreach ($this->releaseCalendar($indicators, $overview) as $release) {
                if ($release['end_date'] === null) {
                    continue;
                }
                $from = $release['end_date']->modify('first day of next month');
                // La mensualite doit tenir chaque mois du nouveau pret: un pret qui commence plus tard peut faire
                // remonter le taux apres cette fin.
                $fits = $monthly / $income * 100 <= self::DEBT_RATIO_LIMIT && self::firstBreach($payments, $monthly, $income, $from, $months) === null;
                if ($fits) {
                    $feasibleFrom = $from;
                    break;
                }
            }
        }

        return [
            'amount' => round($amount, 2),
            'months' => $months,
            'rate' => $rate,
            'monthly' => round($monthly, 2),
            'total_repaid' => round($monthly * $months, 2),
            'cost' => round(max(0.0, $monthly * $months - $amount), 2),
            'end_date' => $today->modify('first day of next month')->modify('+' . ($months - 1) . ' months'),
            'loans_after' => $loansAfter,
            'ratio_before' => $indicators['debt_ratio'],
            'ratio_after' => $ratioAfter,
            'living_before' => $indicators['living_after_fixed'],
            'living_after' => round($indicators['living_after_fixed'] - $monthly, 2),
            'feasible_now' => $feasibleNow,
            'feasible_until' => $feasibleUntil,
            'breach_month' => $breach['month'] ?? null,
            'breach_ratio' => $breach['ratio'] ?? null,
            'feasible_from' => $feasibleFrom,
            'limit' => self::DEBT_RATIO_LIMIT,
        ];
    }

    /**
     * Effet d'un versement ponctuel ou d'une mensualite augmentee sur un pret en cours.
     *
     * @param array<string, mixed> $loan ligne de BankLoanCalculator::describe()
     *
     * @return array<string, mixed>
     */
    public function simulateEarlyRepayment(array $loan, float $lumpSum, float $extraMonthly): array
    {
        $remaining = (float) $loan['remaining'];
        $monthly = (float) $loan['monthly'];
        $rate = $loan['rate'];
        $lumpSum = max(0.0, min($lumpSum, $remaining));
        $extraMonthly = max(0.0, $extraMonthly);

        $monthsBefore = $loan['months_left'];
        $interestBefore = (float) $loan['interest_left'];

        // Rythme de remboursement du capital aujourd'hui: celui du modele retenu pour ce pret.
        $hasRate = $rate !== null && $rate > 0;
        if ($hasRate) {
            [$monthsAfter, $interestAfter] = self::amortize($remaining - $lumpSum, $monthly + $extraMonthly, $rate);
            if ($monthsBefore === null) {
                [$monthsBefore, $interestBefore] = self::amortize($remaining, $monthly, $rate);
            }
        } else {
            $capitalPerMonth = $loan['end_date_entered'] && $monthsBefore ? $remaining / $monthsBefore : $monthly;
            $monthsAfter = ($capitalPerMonth + $extraMonthly) > 0 ? (int) ceil(round(($remaining - $lumpSum) / ($capitalPerMonth + $extraMonthly), 6)) : null;
            $interestAfter = 0.0;
        }

        // Pret en differe ou pas encore commence: le capital se rembourse a partir de sa premiere echeance de capital.
        $first = $loan['next_payment_date'];
        if (($loan['first_capital_date'] ?? null) instanceof \DateTimeImmutable && ($first === null || $loan['first_capital_date'] > $first)) {
            $first = $loan['first_capital_date'];
        }
        $endAfter = $first !== null && $monthsAfter !== null && $monthsAfter > 0
            ? BankLoanCalculator::paymentDate($first->modify('first day of this month')->modify('+' . ($monthsAfter - 1) . ' months'), (int) $loan['payment_day'])
            : ($monthsAfter === 0 ? new \DateTimeImmutable('today') : null);

        return [
            'lump_sum' => round($lumpSum, 2),
            'extra_monthly' => round($extraMonthly, 2),
            'months_before' => $monthsBefore,
            'months_after' => $monthsAfter,
            'months_gained' => $monthsBefore !== null && $monthsAfter !== null ? max(0, $monthsBefore - $monthsAfter) : null,
            'end_before' => $loan['end_date'],
            'end_after' => $endAfter,
            'interest_before' => round($interestBefore, 2),
            'interest_after' => round($interestAfter, 2),
            'interest_saved' => $hasRate ? round(max(0.0, $interestBefore - $interestAfter), 2) : null,
            'has_rate' => $hasRate,
        ];
    }

    /**
     * Ordre conseille pour rembourser par anticipation: le taux le plus eleve d'abord quand des taux
     * sont connus (c'est ce qui economise le plus d'interets), sinon le plus petit capital restant
     * (c'est ce qui libere une mensualite le plus vite).
     *
     * @param array<string, mixed> $overview
     *
     * @return array{method: string, rows: list<array<string, mixed>>}
     */
    public function payoffOrder(array $overview): array
    {
        $loans = $overview[BankLoanCalculator::STATUS_ACTIVE];
        $withRate = array_filter($loans, static fn (array $loan): bool => $loan['rate'] !== null && $loan['rate'] > 0);
        $method = $withRate !== [] ? 'rate' : 'smallest';

        usort($loans, static function (array $left, array $right) use ($method): int {
            if ($method === 'rate') {
                $byRate = ($right['rate'] ?? 0.0) <=> ($left['rate'] ?? 0.0);
                if ($byRate !== 0) {
                    return $byRate;
                }
            }

            return $left['remaining'] <=> $right['remaining'];
        });

        return ['method' => $method, 'rows' => $loans];
    }

    /** Mensualite constante d'un pret amortissable. */
    public static function annuity(float $amount, ?float $annualRate, int $months): float
    {
        if ($annualRate === null || $annualRate <= 0) {
            return round($amount / $months, 2);
        }
        $monthlyRate = $annualRate / 1200;

        return round($amount * $monthlyRate / (1 - (1 + $monthlyRate) ** -$months), 2);
    }

    /** Capital empruntable pour une mensualite et une duree donnees. */
    public static function principal(float $monthly, ?float $annualRate, int $months): float
    {
        if ($annualRate === null || $annualRate <= 0) {
            return round($monthly * $months, 2);
        }
        $monthlyRate = $annualRate / 1200;

        return round($monthly * (1 - (1 + $monthlyRate) ** -$months) / $monthlyRate, 2);
    }

    /** @return array{0: ?int, 1: float} nombre d'echeances et total des interets */
    private static function amortize(float $remaining, float $payment, ?float $annualRate): array
    {
        $months = 0;
        $interestTotal = 0.0;
        while ($remaining > 0.005 && $months < 1200) {
            $interest = BankLoanAmortization::interest($remaining, $annualRate);
            $capital = min($remaining, round($payment - $interest, 2));
            if ($capital <= 0) {
                return [null, $interestTotal];
            }
            $interestTotal += $interest;
            $remaining = round($remaining - $capital, 2);
            ++$months;
        }

        return [$remaining > 0.005 ? null : $months, round($interestTotal, 2)];
    }

    /**
     * Que devient la mensualite d'un pret une fois celui-ci termine ?
     * Reportee sur un autre pret, elle l'eteint plus tot; mise de cote, elle s'accumule.
     *
     * @param array<string, mixed>      $from pret qui se termine (ligne de BankLoanCalculator::describe())
     * @param array<string, mixed>|null $to   pret qui recoit la mensualite liberee; null pour une mise de cote
     *
     * @return array<string, mixed>|null null si la fin du pret n'est pas connue
     */
    public function simulateReallocation(array $from, ?array $to): ?array
    {
        if ($from['end_date'] === null || (float) $from['monthly'] <= 0) {
            return null;
        }
        $freed = (float) $from['monthly'];
        $date = $from['end_date'];
        $result = ['from' => $from, 'to' => $to, 'freed' => $freed, 'date' => $date, 'yearly' => round($freed * 12, 2)];
        if ($to === null) {
            return $result;
        }

        // Etat du pret cible le jour ou la mensualite se libere.
        $remaining = (float) $to['remaining'];
        $elapsed = 0;
        foreach ($to['schedule'] as $item) {
            if ($item['date'] > $date) {
                break;
            }
            $remaining = (float) $item['remaining'];
            ++$elapsed;
        }
        $monthsBefore = count($to['schedule']) - $elapsed;
        if ($remaining <= 0.005 || $monthsBefore <= 0) {
            return $result + ['finished_before' => true];
        }
        $insurance = (float) ($to['insurance'] ?? 0.0);
        $monthsAfter = BankLoanAmortization::monthsToRepay($remaining, (float) $to['monthly'] + $freed, $to['rate'], 1200, $insurance);
        if ($monthsAfter === null) {
            return $result + ['finished_before' => false, 'months_before' => $monthsBefore, 'months_after' => null];
        }
        $interestSaved = null;
        if ($to['rate'] !== null && $to['rate'] > 0) {
            [, $interestBefore] = self::amortize($remaining, (float) $to['monthly'] - $insurance, $to['rate']);
            [, $interestAfter] = self::amortize($remaining, (float) $to['monthly'] + $freed - $insurance, $to['rate']);
            $interestSaved = round(max(0.0, $interestBefore - $interestAfter), 2);
        }

        return $result + [
            'finished_before' => false,
            'remaining_at_date' => round($remaining, 2),
            'months_before' => $monthsBefore,
            'months_after' => $monthsAfter,
            'months_saved' => max(0, $monthsBefore - $monthsAfter),
            'new_end_date' => $date->modify('first day of this month')->modify('+' . $monthsAfter . ' months'),
            'interest_saved' => $interestSaved,
        ];
    }
}
