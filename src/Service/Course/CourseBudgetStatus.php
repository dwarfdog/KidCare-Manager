<?php

namespace App\Service\Course;

use App\Entity\CourseBudget;
use App\Entity\CourseReceipt;
use App\Entity\User;
use App\Repository\BankBudgetRepository;
use App\Repository\CourseBudgetRepository;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseReceiptRepository;
use App\Service\BankPayPeriods;
use App\Service\FrenchNumber;
use Symfony\Contracts\Service\ResetInterface;

/**
 * « Budget courses »: ou en est l'objectif de depenses d'une periode de paie. Un seul calcul pour tous les ecrans
 * (Depenses, Mes courses, pastille « Budget », menu, Accueil). Sans objectif: null, et rien ne s'affiche.
 *
 * Compte: les tickets confirmes de la periode, comme la « Dépense de la période », moins les familles « hors budget ».
 * Les tickets a relire ne sont pas comptes: ils sont dits a part.
 *
 * @phpstan-type BudgetFamily array{id: string, name: string, color: string, counted: bool, spent: int, target: ?int, remaining: ?int, state: string, message: ?string}
 * @phpstan-type BudgetState array{
 *     period: array{key: string, start: \DateTimeImmutable, end: \DateTimeImmutable}, current: bool, asOf: \DateTimeImmutable,
 *     target: int, spent: int, outside: int, remaining: int, state: string, message: ?string,
 *     families: list<BudgetFamily>, outsideFamilies: list<BudgetFamily>, excluded: list<string>, familyTargets: int,
 *     pending: array{count: int, cents: int, unread: int},
 *     estimate: ?array{total: int, spent: int, usual: int, days: int}, pastPeriods: int, signals: list<array{family: ?string, message: string, over: bool}>
 * }
 */
final class CourseBudgetStatus implements ResetInterface
{
    public const OK = 'ok';
    public const RISK = 'risk';
    public const OVER = 'over';

    /** @var array<string, BudgetState|null> */
    private array $cache = [];

    public function __construct(
        private readonly CourseBudgetRepository $budgets,
        private readonly CourseReceiptRepository $receipts,
        private readonly CourseCategoryRepository $categories,
        private readonly BankPayPeriods $periods,
        private readonly BankBudgetRepository $bankBudgets,
    ) {
    }

    public function reset(): void
    {
        $this->cache = [];
    }

    /** L'objectif en vigueur (ou retire: montant null) pour la periode en cours. */
    public function inForce(User $user, ?\DateTimeImmutable $today = null): ?CourseBudget
    {
        return $this->budgets->findInForce($user, $this->periods->forDate($user, $today ?? new \DateTimeImmutable('today'))['key']);
    }

    /**
     * @param ?string $key periode voulue (AAAA-MM); null: celle en cours
     * @return BudgetState|null
     */
    public function status(User $user, ?string $key = null, ?\DateTimeImmutable $today = null): ?array
    {
        $today = ($today ?? new \DateTimeImmutable('today'))->setTime(0, 0);
        $slot = $user->getId() . '|' . $key . '|' . $today->format('Y-m-d');
        if (!array_key_exists($slot, $this->cache)) {
            $this->cache[$slot] = $this->compute($user, $key, $today);
        }

        return $this->cache[$slot];
    }

    /**
     * Pour « Mes courses »: de quoi ecrire la ligne sous le total de la liste, sans reseau compris
     * (assets/alpine/shop/budget.js).
     *
     * @return array<string, mixed>|null
     */
    public function client(User $user): ?array
    {
        $status = $this->status($user);

        return $status === null ? null : [
            'target' => $status['target'] / 100,
            'spent' => $status['spent'] / 100,
            'message' => $status['state'] === self::RISK ? $status['message'] : null,
            'end' => $status['period']['end']->format('Y-m-d'),
            'day' => $status['asOf']->format('Y-m-d'),
            'at' => time(),
            'excluded' => $status['excluded'],
        ];
    }

    /**
     * La pastille « Budget » de la rangee « À voir »: null tant qu'aucun objectif n'est depasse ni en passe de l'etre.
     *
     * @return array{count: int, label: string, title: string, end: string}|null
     */
    public function pill(User $user): ?array
    {
        $status = $this->status($user);
        if ($status === null || $status['signals'] === []) {
            return null;
        }
        $first = $status['signals'][0];
        // Apres « Budget : », la phrase continue en minuscule.
        $message = mb_strtolower(mb_substr($first['message'], 0, 1)) . mb_substr($first['message'], 1);
        $label = match (true) {
            $first['family'] === null => $message,
            count($status['signals']) === 1 => $first['family'] . ', ' . $message,
            default => sprintf('objectif dépassé, ou qui le serait à ce rythme, pour %d familles', count($status['signals'])),
        };

        return [
            'count' => count($status['signals']),
            'label' => $label,
            'title' => implode(' · ', array_map(static fn (array $signal): string => ($signal['family'] !== null ? $signal['family'] . ' : ' : '') . $signal['message'], $status['signals'])),
            'end' => $status['period']['end']->format('Y-m-d'),
        ];
    }

    /**
     * Categories de la Banque qui ont un budget en cours et portent des familles des Courses: la Banque en donne un
     * autre chiffre.
     *
     * @return list<string>
     */
    public function bankBudgetNames(User $user): array
    {
        $linked = $this->categories->namesByBankCategory($user);
        $names = [];
        foreach ($this->bankBudgets->findActiveForUser($user) as $budget) {
            $category = $budget->getCategory();
            if ($category !== null && isset($linked[(int) $category->getId()])) {
                $names[$category->getName()] = true;
            }
        }

        return array_map('strval', array_keys($names));
    }

    /** « 23 € »; les centimes seulement en dessous d'un euro. */
    public static function euros(int $cents): string
    {
        return FrenchNumber::money($cents / 100, abs($cents) < 100 && $cents !== 0 ? 2 : 0);
    }

    /** @return BudgetState|null */
    private function compute(User $user, ?string $key, \DateTimeImmutable $today): ?array
    {
        $now = $this->periods->forDate($user, $today);
        $period = $key === null || $key >= $now['key'] ? $now : $this->periods->forKey($user, $key);
        $current = $period['key'] === $now['key'];
        $budget = $this->budgets->findInForce($user, $period['key']);
        $target = $budget?->getAmountCents();
        if ($budget === null || $target === null) {
            return null;
        }
        $excluded = array_fill_keys($budget->getExcludedFamilies(), true);
        $spent = $this->byFamily($user, $period);

        // Ce qui se depense d'habitude: seulement pour la periode en cours, d'apres des periodes entierement couvertes
        // par des tickets.
        $past = [];
        if ($current) {
            $first = $this->receipts->firstConfirmedDate($user);
            for ($back = 1; $back <= CourseBudgetCalculator::PAST_PERIODS; ++$back) {
                $one = $this->periods->forKey($user, BankPayPeriods::shift($period['key'], -$back));
                if ($first === null || $one['start'] < $first) {
                    break;
                }
                $past[] = ['families' => $this->byFamily($user, $one), 'days' => CourseBudgetCalculator::days($one['start'], $one['end']) + 1];
            }
        }
        $days = CourseBudgetCalculator::days($today, $period['end']);
        $usual = static fn (callable $amount): ?int => $current
            ? CourseBudgetCalculator::usual(array_map(static fn (array $one): array => ['cents' => $amount($one['families']), 'days' => $one['days']], $past), $days)
            : null;
        $counted = static fn (array $families): int => (int) array_sum(array_diff_key($families, $excluded));

        $total = $counted($spent);
        $usually = $usual($counted);
        [$state, $message] = self::judge($total, $target, $usually);
        $signals = $message !== null ? [['family' => null, 'message' => $message, 'over' => $state === self::OVER]] : [];

        $rows = [];
        $outsideRows = [];
        $familyTargets = 0;
        foreach ($this->categories->findBy(['user' => $user]) as $category) {
            $id = $category->getPublicId();
            $isCounted = !isset($excluded[$id]);
            $goal = $isCounted ? ($budget->getFamilyAmounts()[$id] ?? null) : null;
            $amount = $spent[$id] ?? 0;
            if ($amount === 0 && $goal === null) {
                continue;
            }
            $row = ['id' => $id, 'name' => $category->getName(), 'color' => $category->getColor(), 'counted' => $isCounted, 'spent' => $amount, 'target' => $goal, 'remaining' => null, 'state' => self::OK, 'message' => null];
            if ($goal !== null) {
                $familyTargets += $goal;
                $row['remaining'] = $goal - $amount;
                [$row['state'], $row['message']] = self::judge($amount, $goal, $usual(static fn (array $families): int => (int) ($families[$id] ?? 0)));
            }
            $isCounted ? $rows[] = $row : $outsideRows[] = $row;
        }
        if (($spent[CourseBudgetCalculator::NO_FAMILY] ?? 0) !== 0) {
            $rows[] = ['id' => '', 'name' => 'Sans famille', 'color' => '#64748b', 'counted' => true, 'spent' => $spent[CourseBudgetCalculator::NO_FAMILY], 'target' => null, 'remaining' => null, 'state' => self::OK, 'message' => null];
        }
        // Les familles qui ont un objectif d'abord, puis de la plus grosse depense a la plus petite.
        $order = static fn (array $a, array $b): int => [$b['target'] !== null, $b['spent']] <=> [$a['target'] !== null, $a['spent']] ?: CourseOrder::compare($a['name'], $b['name']);
        usort($rows, $order);
        usort($outsideRows, $order);
        foreach ($rows as $row) {
            if ($row['message'] !== null) {
                $signals[] = ['family' => $row['name'], 'message' => $row['message'], 'over' => $row['state'] === self::OVER];
            }
        }

        return [
            'period' => $period,
            'current' => $current,
            'asOf' => $today,
            'target' => $target,
            'spent' => $total,
            'outside' => (int) array_sum($spent) - $total,
            'remaining' => $target - $total,
            'state' => $state,
            'message' => $message,
            'families' => $rows,
            'outsideFamilies' => $outsideRows,
            'excluded' => array_keys($excluded),
            'familyTargets' => $familyTargets,
            'pending' => $this->pending($user, $period, $current),
            // Euros entiers des deux termes, puis leur somme: la phrase affichee tombe juste.
            'estimate' => $usually !== null ? ['spent' => self::whole($total), 'usual' => self::whole($usually), 'total' => self::whole($total) + self::whole($usually), 'days' => $days] : null,
            'pastPeriods' => count($past),
            'signals' => $signals,
        ];
    }

    /** @return array{0: string, 1: ?string} etat, et la phrase qui le dit */
    private static function judge(int $spent, int $target, ?int $usual): array
    {
        if ($spent > $target) {
            return [self::OVER, 'Objectif dépassé de ' . self::euros($spent - $target)];
        }
        $excess = $usual !== null ? $spent + $usual - $target : 0;
        // Moins d'un euro: une estimation n'est pas si precise.
        if ($excess >= 100) {
            return [self::RISK, 'À ce rythme, l\'objectif serait dépassé d\'environ ' . self::euros($excess)];
        }

        return [self::OK, null];
    }

    private static function whole(int $cents): int
    {
        return (int) round($cents / 100) * 100;
    }

    /**
     * @param array{key: string, start: \DateTimeImmutable, end: \DateTimeImmutable} $period
     * @return array<string, int> centimes par famille
     */
    private function byFamily(User $user, array $period): array
    {
        $receipts = [];
        foreach ($this->receipts->familyTotalsForUserPeriod($user, $period['start'], $period['end']) as $row) {
            $receipts[$row['receipt']] ??= ['total' => (int) round($row['total'] * 100), 'families' => []];
            if ($row['family'] !== null) {
                $receipts[$row['receipt']]['families'][$row['family']] = (int) round($row['paid'] * 100);
            }
        }
        $sums = [];
        foreach ($receipts as $receipt) {
            foreach (CourseBudgetCalculator::spread($receipt['total'], $receipt['families']) as $family => $cents) {
                $sums[$family] = ($sums[$family] ?? 0) + $cents;
            }
        }

        return $sums;
    }

    /**
     * Tickets a relire de la periode (ceux dont la date n'est pas lue comptent avec la periode en cours).
     *
     * @param array{key: string, start: \DateTimeImmutable, end: \DateTimeImmutable} $period
     * @return array{count: int, cents: int, unread: int}
     */
    private function pending(User $user, array $period, bool $current): array
    {
        $out = ['count' => 0, 'cents' => 0, 'unread' => 0];
        foreach ($this->receipts->findPendingReviewForUser($user) as $receipt) {
            $day = $receipt->getPurchaseDate()?->format('Y-m-d');
            if ($day === null ? !$current : ($day < $period['start']->format('Y-m-d') || $day > $period['end']->format('Y-m-d'))) {
                continue;
            }
            $total = self::readTotal($receipt);
            ++$out['count'];
            $out['cents'] += $total;
            $out['unread'] += $total === 0 ? 1 : 0;
        }

        return $out;
    }

    private static function readTotal(CourseReceipt $receipt): int
    {
        return (int) round(($receipt->getTotalAmount() > 0 ? $receipt->getTotalAmount() : (float) $receipt->getDetectedTotal()) * 100);
    }
}
