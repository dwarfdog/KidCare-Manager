<?php

namespace App\Service;

use App\Entity\BankBudget;
use App\Entity\User;
use App\Repository\BankBudgetRepository;
use App\Repository\BankReportingRepository;

/**
 * Evalue les budgets actifs de l'utilisateur.
 *
 * Un budget hebdomadaire/mensuel/annuel est permanent: il se reconduit automatiquement
 * et s'evalue sur la periode en cours (semaine, mois ou annee du jour). Un budget
 * personnalise s'evalue sur ses dates fixes.
 *
 * Seules les depenses realisees consomment un budget. L'estimation de fin de periode additionne ce
 * qui est connu (depenses fixes deja passees et depenses prevues restantes) et ne prolonge "au rythme
 * actuel" que les depenses variables: une charge fixe de debut de mois ne fausse plus la projection.
 */
final class BankBudgetCalculator
{
    public const STATUS_OK = 'ok';
    public const STATUS_RISK = 'risk';
    public const STATUS_OVER = 'over';
    public const STATUS_UPCOMING = 'upcoming';
    public const STATUS_ENDED = 'ended';

    public function __construct(
        private readonly BankBudgetRepository $budgetRepository,
        private readonly BankReportingRepository $reporting,
    ) {
    }

    /**
     * @return array<int, array{
     *     budget: BankBudget,
     *     period_start: \DateTimeImmutable,
     *     period_end: \DateTimeImmutable,
     *     spent: float,
     *     remaining: float,
     *     rate: float,
     *     projected: ?float,
     *     planned: float,
     *     status: string,
     * }>
     */
    public function rows(User $user, ?\DateTimeImmutable $today = null): array
    {
        $today = $today ?? new \DateTimeImmutable('today');
        $spentCache = [];
        $rows = [];

        foreach ($this->budgetRepository->findActiveForUser($user) as $budget) {
            [$start, $end] = $this->currentPeriod($budget, $today);
            $spending = $this->spending($user, $start, $end, $spentCache)[$budget->getCategory()->getId()] ?? ['fixed' => 0.0, 'variable' => 0.0, 'planned' => 0.0];
            $spent = round($spending['fixed'] + $spending['variable'], 2);
            $amount = $budget->getAmount();
            $projected = $this->projected($spending, $start, $end, $today);

            $rows[] = [
                'budget' => $budget,
                'period_start' => $start,
                'period_end' => $end,
                'spent' => $spent,
                'remaining' => round($amount - $spent, 2),
                'rate' => $amount > 0 ? round($spent / $amount * 100, 1) : 0.0,
                'projected' => $projected,
                'planned' => $spending['planned'],
                'status' => $this->status($budget, $spent, $projected, $start, $end, $today),
            ];
        }

        // Ordre alphabetique des categories: un budget permanent n'a pas de date qui fasse sens pour le tri.
        usort($rows, static fn (array $left, array $right): int => strnatcasecmp(
            (string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $left['budget']->getCategory()->getName()),
            (string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $right['budget']->getCategory()->getName()),
        ));

        return $rows;
    }

    /** @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable} */
    private function currentPeriod(BankBudget $budget, \DateTimeImmutable $today): array
    {
        return match ($budget->getPeriodType()) {
            BankBudget::PERIOD_WEEK => [$today->modify('monday this week'), $today->modify('monday this week')->modify('+6 days')],
            BankBudget::PERIOD_MONTH => [$today->modify('first day of this month'), $today->modify('last day of this month')],
            BankBudget::PERIOD_YEAR => [$today->setDate((int) $today->format('Y'), 1, 1), $today->setDate((int) $today->format('Y'), 12, 31)],
            default => [
                \DateTimeImmutable::createFromInterface($budget->getPeriodStart()),
                \DateTimeImmutable::createFromInterface($budget->getPeriodEnd()),
            ],
        };
    }

    /**
     * Depenses par categorie sur la fenetre donnee, memoisees par fenetre
     * (les budgets d'un meme type partagent la meme periode).
     *
     * @param array<string, array<int, array{fixed: float, variable: float, planned: float}>> $cache
     *
     * @return array<int, array{fixed: float, variable: float, planned: float}>
     */
    private function spending(User $user, \DateTimeImmutable $from, \DateTimeImmutable $to, array &$cache): array
    {
        $key = $from->format('Y-m-d') . '|' . $to->format('Y-m-d');

        return $cache[$key] ??= $this->reporting->budgetSpending($user, $from, $to);
    }

    /**
     * Estimation de la depense en fin de periode: le connu, plus les depenses variables au rythme actuel.
     *
     * @param array{fixed: float, variable: float, planned: float} $spending
     */
    private function projected(array $spending, \DateTimeImmutable $start, \DateTimeImmutable $end, \DateTimeImmutable $today): ?float
    {
        if ($today < $start || $today > $end) {
            return null;
        }

        $totalDays = (int) $start->diff($end)->days + 1;
        $elapsedDays = (int) $start->diff($today)->days + 1;
        if ($elapsedDays <= 0 || $totalDays <= 0) {
            return null;
        }

        return round($spending['fixed'] + $spending['planned'] + $spending['variable'] / $elapsedDays * $totalDays, 2);
    }

    private function status(BankBudget $budget, float $spent, ?float $projected, \DateTimeImmutable $start, \DateTimeImmutable $end, \DateTimeImmutable $today): string
    {
        if ($today < $start) {
            return self::STATUS_UPCOMING;
        }
        if ($today > $end) {
            return $spent > $budget->getAmount() ? self::STATUS_OVER : self::STATUS_ENDED;
        }
        if ($spent > $budget->getAmount()) {
            return self::STATUS_OVER;
        }
        if ($projected !== null && $projected > $budget->getAmount()) {
            return self::STATUS_RISK;
        }

        return self::STATUS_OK;
    }

}
