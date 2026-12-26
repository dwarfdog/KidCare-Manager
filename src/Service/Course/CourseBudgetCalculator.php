<?php

namespace App\Service\Course;

/**
 * Les calculs du « Budget courses », en centimes et sans base de donnees: ce que chaque famille pese dans un ticket, et
 * l'estimation de fin de periode. La lecture des tickets et des objectifs est dans CourseBudgetStatus.
 */
final class CourseBudgetCalculator
{
    /** Cle de ce qu'aucune famille ne porte (ticket sans aucune ligne rangee): toujours compte dans le budget. */
    public const NO_FAMILY = '';

    /** Nombre de periodes de paie completes dont la moyenne donne « d'habitude ». */
    public const PAST_PERIODS = 3;

    /**
     * La depense d'un ticket par famille: chaque ligne dans la sienne, et le reste (ajustements sans famille) au
     * prorata des familles du ticket, comme la repartition vers la Banque (CourseBankDistribution). La somme rendue est
     * exactement le total du ticket. Une famille au solde nul ou negatif (consigne rendue) garde son montant et ne
     * recoit rien du reste.
     *
     * @param array<string, int> $families centimes payes par famille, d'apres les lignes
     * @return array<string, int>
     */
    public static function spread(int $totalCents, array $families): array
    {
        $rest = $totalCents - array_sum($families);
        if ($rest === 0) {
            return $families;
        }
        $weights = array_filter($families, static fn (int $cents): bool => $cents > 0);
        $weight = array_sum($weights);
        if ($weight === 0) {
            $families[self::NO_FAMILY] = ($families[self::NO_FAMILY] ?? 0) + $rest;

            return $families;
        }
        // Sans perdre un centime: les centimes restants vont aux plus gros restes.
        $sign = $rest < 0 ? -1 : 1;
        $rest = abs($rest);
        $given = 0;
        $fractions = [];
        foreach ($weights as $family => $cents) {
            $share = intdiv($rest * $cents, $weight);
            $fractions[$family] = ($rest * $cents) % $weight;
            $families[$family] += $sign * $share;
            $given += $share;
        }
        arsort($fractions);
        foreach (array_slice(array_keys($fractions), 0, $rest - $given) as $family) {
            $families[$family] += $sign;
        }

        return $families;
    }

    /**
     * Ce qui se depense d'habitude sur un nombre de jours: la depense moyenne par jour des dernieres periodes
     * completes. Null quand il n'y en a pas assez.
     *
     * @param list<array{cents: int, days: int}> $past
     */
    public static function usual(array $past, int $remainingDays): ?int
    {
        $days = array_sum(array_column($past, 'days'));
        if (count($past) < self::PAST_PERIODS || $days <= 0) {
            return null;
        }

        return max(0, (int) round(array_sum(array_column($past, 'cents')) * $remainingDays / $days));
    }

    /** Nombre de jours d'une date a l'autre, bornes non comprises au debut (du 15 au 24: 9). */
    public static function days(\DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        return max(0, (int) $from->setTime(0, 0)->diff($to->setTime(0, 0))->format('%r%a'));
    }
}
