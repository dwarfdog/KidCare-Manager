<?php

namespace App\Service;

use App\Entity\BankRecurringRule;

/**
 * Calendrier theorique d'une recurrence.
 *
 * C'est le seul endroit ou les dates d'occurrence sont calculees: generation, statistiques,
 * previsions et charges fixes passent toutes par ici, avec des parcours bornes.
 */
final class BankRecurringSchedule
{
    /** Garde-fou: aucun horizon utilise par l'application n'approche ce nombre d'occurrences. */
    private const MAX_OCCURRENCES = 5000;

    /** Occurrence suivante sur la grille, a partir d'une date qui est elle-meme sur la grille. */
    public function nextOccurrence(BankRecurringRule $rule, \DateTimeImmutable $date): \DateTimeImmutable
    {
        return match ($rule->getFrequency()) {
            BankRecurringRule::FREQUENCY_YEARLY => $this->addYearAnchored($rule, $date),
            default => $this->addMonthAnchored($rule, $date),
        };
    }

    /** Premiere occurrence theorique a la date donnee ou apres, dans les bornes de la regle. */
    public function firstOnOrAfter(BankRecurringRule $rule, \DateTimeInterface $date): ?\DateTimeImmutable
    {
        $start = self::day($rule->getStartDate());
        $date = self::day($date);

        if ($date <= $start) {
            $candidate = $start;
        } else {
            $candidate = match ($rule->getFrequency()) {
                BankRecurringRule::FREQUENCY_YEARLY => $this->alignYear($start, $date, true),
                default => $this->alignMonth($start, $date, true),
            };
        }

        $end = $rule->getEndDate() !== null ? self::day($rule->getEndDate()) : null;

        return $end !== null && $candidate > $end ? null : $candidate;
    }

    /** Premiere occurrence theorique strictement apres la date donnee. */
    public function firstAfter(BankRecurringRule $rule, \DateTimeInterface $date): ?\DateTimeImmutable
    {
        return $this->firstOnOrAfter($rule, self::day($date)->modify('+1 day'));
    }

    /** Derniere occurrence theorique a la date donnee ou avant, dans les bornes de la regle. */
    public function lastOnOrBefore(BankRecurringRule $rule, \DateTimeInterface $date): ?\DateTimeImmutable
    {
        $start = self::day($rule->getStartDate());
        $date = self::day($date);
        $end = $rule->getEndDate() !== null ? self::day($rule->getEndDate()) : null;
        if ($end !== null && $date > $end) {
            $date = $end;
        }
        if ($date < $start) {
            return null;
        }

        return match ($rule->getFrequency()) {
            BankRecurringRule::FREQUENCY_YEARLY => $this->alignYear($start, $date, false),
            default => $this->alignMonth($start, $date, false),
        };
    }

    /**
     * Occurrences theoriques comprises entre deux dates incluses.
     *
     * @return list<\DateTimeImmutable>
     */
    public function between(BankRecurringRule $rule, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $to = self::day($to);
        $end = $rule->getEndDate() !== null ? self::day($rule->getEndDate()) : null;
        if ($end !== null && $end < $to) {
            $to = $end;
        }

        $dates = [];
        $cursor = $this->firstOnOrAfter($rule, $from);
        while ($cursor !== null && $cursor <= $to && count($dates) < self::MAX_OCCURRENCES) {
            $dates[] = $cursor;
            $cursor = $this->nextOccurrence($rule, $cursor);
        }

        return $dates;
    }

    /**
     * Identifiant de la periode a laquelle appartient une occurrence (mois ou annee).
     * Deux occurrences d'une meme regle ne peuvent pas partager une periode: c'est ce qui evite un
     * doublon quand le jour de la regle a change entre-temps.
     */
    public function slotKey(BankRecurringRule $rule, \DateTimeInterface $date): string
    {
        $date = self::day($date);

        return match ($rule->getFrequency()) {
            BankRecurringRule::FREQUENCY_YEARLY => $date->format('Y'),
            default => $date->format('Y-m'),
        };
    }

    /** Montant ramene a un mois moyen (une annuelle compte pour un douzieme). */
    public function monthlyEquivalent(BankRecurringRule $rule): float
    {
        return round($rule->getAmount() * $this->occurrencesPerYear($rule) / 12, 2);
    }

    public function yearlyEquivalent(BankRecurringRule $rule): float
    {
        return round($rule->getAmount() * $this->occurrencesPerYear($rule), 2);
    }

    public function occurrencesPerYear(BankRecurringRule $rule): float
    {
        return match ($rule->getFrequency()) {
            BankRecurringRule::FREQUENCY_YEARLY => 1.0,
            default => 12.0,
        };
    }

    private function alignMonth(\DateTimeImmutable $start, \DateTimeImmutable $date, bool $forward): \DateTimeImmutable
    {
        $anchorDay = (int) $start->format('d');
        $candidate = $this->setClampedDay($date->modify('first day of this month'), $anchorDay);
        if ($forward && $candidate < $date) {
            $candidate = $this->setClampedDay($date->modify('first day of next month'), $anchorDay);
        } elseif (!$forward && $candidate > $date) {
            $candidate = $this->setClampedDay($date->modify('first day of previous month'), $anchorDay);
        }

        return $candidate;
    }

    private function alignYear(\DateTimeImmutable $start, \DateTimeImmutable $date, bool $forward): \DateTimeImmutable
    {
        $month = (int) $start->format('m');
        $anchorDay = (int) $start->format('d');
        $year = (int) $date->format('Y');
        $candidate = $this->setClampedDay($date->setDate($year, $month, 1), $anchorDay);
        if ($forward && $candidate < $date) {
            $candidate = $this->setClampedDay($date->setDate($year + 1, $month, 1), $anchorDay);
        } elseif (!$forward && $candidate > $date) {
            $candidate = $this->setClampedDay($date->setDate($year - 1, $month, 1), $anchorDay);
        }

        return $candidate;
    }

    private function addMonthAnchored(BankRecurringRule $rule, \DateTimeImmutable $date): \DateTimeImmutable
    {
        $anchorDay = (int) $rule->getStartDate()->format('d');
        $target = $date->modify('first day of this month')->modify('+1 month');

        return $this->setClampedDay($target, $anchorDay);
    }

    private function addYearAnchored(BankRecurringRule $rule, \DateTimeImmutable $date): \DateTimeImmutable
    {
        $start = $rule->getStartDate();
        $targetYear = ((int) $date->format('Y')) + 1;
        $target = $date->setDate($targetYear, (int) $start->format('m'), 1);

        return $this->setClampedDay($target, (int) $start->format('d'));
    }

    private function setClampedDay(\DateTimeImmutable $date, int $day): \DateTimeImmutable
    {
        $lastDay = (int) $date->format('t');

        return $date->setDate((int) $date->format('Y'), (int) $date->format('m'), min($day, $lastDay));
    }

    private static function day(\DateTimeInterface $date): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($date)->setTime(0, 0);
    }
}
