<?php

namespace App\Service;

use App\Entity\BankRecurringRule;
use App\Entity\User;
use App\Repository\BankRecurringRuleRepository;
use Doctrine\DBAL\Connection;

/**
 * Periodes de paie: d'un salaire a la veille du suivant, comme la tuile « Reste à vivre » de l'accueil.
 *
 * Les bornes sont les dates reelles des occurrences du repere de salaire (une occurrence deplacee deplace la borne),
 * a defaut ses dates theoriques, prolongees avant son debut et apres sa fin. Sans repere de salaire mensuel, le revenu
 * recurrent mensuel le plus eleve joue ce role, comme pour l'accueil et Courses; sans revenu
 * recurrent mensuel, une periode est un mois civil.
 *
 * Cle d'une periode (AAAA-MM): le mois ou se termine sa periode theorique. Salaire le 25: du 25/11 au 24/12 = 2026-12.
 * Salaire le 1er: du 01/12 au 31/12 = 2026-12. Elle ne change pas quand un salaire est deplace.
 */
final class BankPayPeriods
{
    public const BASIS_SALARY = 'salary';
    public const BASIS_INCOME = 'income';
    public const BASIS_CALENDAR = 'calendar';

    /** @var array<int, ?array{day: int, dates: array<string, string>, basis: string}> */
    private array $references = [];

    public function __construct(
        private readonly BankRecurringRuleRepository $ruleRepository,
        private readonly Connection $connection,
    ) {
    }

    /** @return array{key: string, start: \DateTimeImmutable, end: \DateTimeImmutable} */
    public function forKey(User $user, string $key): array
    {
        $reference = $this->reference($user);
        if ($reference === null) {
            $start = new \DateTimeImmutable($key . '-01');

            return ['key' => $key, 'start' => $start, 'end' => $start->modify('last day of this month')];
        }
        // Salaire le 1er: la periode qui se termine en decembre est fermee par le salaire de janvier.
        $closing = $reference['day'] === 1 ? self::shift($key, 1) : $key;

        return [
            'key' => $key,
            'start' => $this->salaryDate($reference, self::shift($closing, -1)),
            'end' => $this->salaryDate($reference, $closing)->modify('-1 day'),
        ];
    }

    /** @return array{key: string, start: \DateTimeImmutable, end: \DateTimeImmutable} */
    public function forDate(User $user, \DateTimeInterface $date): array
    {
        $day = \DateTimeImmutable::createFromInterface($date)->setTime(0, 0);
        $period = $this->forKey($user, $day->format('Y-m'));
        for ($guard = 0; $guard < 3; ++$guard) {
            if ($day < $period['start']) {
                $period = $this->forKey($user, self::shift($period['key'], -1));
            } elseif ($day > $period['end']) {
                $period = $this->forKey($user, self::shift($period['key'], 1));
            } else {
                break;
            }
        }

        return $period;
    }

    /**
     * Periodes de la cle $from a la cle $to incluses.
     *
     * @return list<array{key: string, start: \DateTimeImmutable, end: \DateTimeImmutable}>
     */
    public function between(User $user, string $from, string $to): array
    {
        $periods = [];
        for ($key = $from; $key <= $to && count($periods) < 400; $key = self::shift($key, 1)) {
            $periods[] = $this->forKey($user, $key);
        }

        return $periods;
    }

    /**
     * Vrai quand les periodes suivent un salaire (repere, ou a defaut le plus gros revenu mensuel); sinon: mois civils.
     */
    public function followsSalary(User $user): bool
    {
        return $this->reference($user) !== null;
    }

    /**
     * Ce qui borne les periodes: BASIS_SALARY (repere de salaire), BASIS_INCOME (plus gros revenu mensuel) ou
     * BASIS_CALENDAR.
     */
    public function basis(User $user): string
    {
        return $this->reference($user)['basis'] ?? self::BASIS_CALENDAR;
    }

    /**
     * Revenu qui borne les periodes quand aucun repere de salaire n'est coche: la recurrence de revenu mensuelle la
     * plus elevee, la plus ancienne a montant egal. Meme regle pour l'accueil et Courses
     * (BankStatisticsService::nextSalaryDate / previousSalaryDate).
     *
     * @param iterable<BankRecurringRule> $rules recurrences actives
     */
    public static function fallbackIncomeRule(iterable $rules): ?BankRecurringRule
    {
        $best = null;
        foreach ($rules as $rule) {
            if (!$rule->isIncome() || $rule->getAmount() <= 0 || $rule->getFrequency() !== BankRecurringRule::FREQUENCY_MONTHLY) {
                continue;
            }
            if ($best === null || $rule->getAmount() > $best->getAmount()
                || ($rule->getAmount() === $best->getAmount() && (int) $rule->getId() < (int) $best->getId())) {
                $best = $rule;
            }
        }

        return $best;
    }

    /** Oublie les dates lues (apres une modification du salaire dans la meme requete). */
    public function reset(): void
    {
        $this->references = [];
    }

    public static function shift(string $key, int $months): string
    {
        return (new \DateTimeImmutable($key . '-01'))->modify(sprintf('%+d months', $months))->format('Y-m');
    }

    /** @param array{day: int, dates: array<string, string>, basis: string} $reference */
    private function salaryDate(array $reference, string $slot): \DateTimeImmutable
    {
        if (isset($reference['dates'][$slot])) {
            return new \DateTimeImmutable($reference['dates'][$slot]);
        }
        $first = new \DateTimeImmutable($slot . '-01');

        return $first->setDate((int) $first->format('Y'), (int) $first->format('m'), min($reference['day'], (int) $first->format('t')));
    }

    /** @return ?array{day: int, dates: array<string, string>, basis: string} jour habituel du salaire et dates reelles par mois d'occurrence */
    private function reference(User $user): ?array
    {
        $userId = (int) $user->getId();
        if (array_key_exists($userId, $this->references)) {
            return $this->references[$userId];
        }
        $rule = null;
        $basis = self::BASIS_SALARY;
        $rules = $this->ruleRepository->findActiveForUser($user);
        foreach ($rules as $candidate) {
            if ($candidate->isSalaryReference() && $candidate->getFrequency() === BankRecurringRule::FREQUENCY_MONTHLY) {
                $rule = $candidate;
                break;
            }
        }
        if ($rule === null) {
            $rule = self::fallbackIncomeRule($rules);
            $basis = self::BASIS_INCOME;
        }
        if ($rule === null || $rule->getId() === null) {
            return $this->references[$userId] = null;
        }
        $dates = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT occurrence_date, transaction_date FROM bank_transaction WHERE recurring_rule_id = :rule AND occurrence_date IS NOT NULL AND archived_at IS NULL',
            ['rule' => $rule->getId()],
        ) as $row) {
            $dates[substr((string) $row['occurrence_date'], 0, 7)] = substr((string) $row['transaction_date'], 0, 10);
        }

        return $this->references[$userId] = ['day' => (int) $rule->getStartDate()->format('j'), 'dates' => $dates, 'basis' => $basis];
    }
}
