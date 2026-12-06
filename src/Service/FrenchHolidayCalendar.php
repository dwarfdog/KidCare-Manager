<?php

namespace App\Service;

/**
 * Jours feries francais, calcules sur place (aucun appel exterieur). En Alsace-Moselle, le Vendredi
 * saint et le 26 decembre (Saint-Etienne) sont aussi feries.
 */
final class FrenchHolidayCalendar
{
    /** @return array<string, string> date (AAAA-MM-JJ) => nom du jour ferie, dans l'ordre du calendrier */
    public function forYear(int $year, bool $alsaceMoselle = false): array
    {
        $easter = self::easterSunday($year);
        $days = [
            sprintf('%04d-01-01', $year) => 'Jour de l\'An',
            $easter->modify('+1 day')->format('Y-m-d') => 'Lundi de Pâques',
            sprintf('%04d-05-01', $year) => 'Fête du Travail',
            sprintf('%04d-05-08', $year) => 'Victoire 1945',
            $easter->modify('+39 days')->format('Y-m-d') => 'Ascension',
            $easter->modify('+50 days')->format('Y-m-d') => 'Lundi de Pentecôte',
            sprintf('%04d-07-14', $year) => 'Fête nationale',
            sprintf('%04d-08-15', $year) => 'Assomption',
            sprintf('%04d-11-01', $year) => 'Toussaint',
            sprintf('%04d-11-11', $year) => 'Armistice 1918',
            sprintf('%04d-12-25', $year) => 'Noël',
        ];
        if ($alsaceMoselle) {
            $days[$easter->modify('-2 days')->format('Y-m-d')] = 'Vendredi saint';
            $days[sprintf('%04d-12-26', $year)] = 'Saint-Étienne';
        }
        ksort($days);

        return $days;
    }

    /** @return array<string, string> jours feries compris dans l'intervalle (bornes incluses) */
    public function between(\DateTimeInterface $from, \DateTimeInterface $to, bool $alsaceMoselle = false): array
    {
        $start = $from->format('Y-m-d');
        $end = $to->format('Y-m-d');
        $days = [];
        for ($year = (int) $from->format('Y'); $year <= (int) $to->format('Y'); ++$year) {
            foreach ($this->forYear($year, $alsaceMoselle) as $date => $label) {
                if ($date >= $start && $date <= $end) {
                    $days[$date] = $label;
                }
            }
        }

        return $days;
    }

    /** Dimanche de Paques (calendrier gregorien, algorithme de Meeus). */
    public static function easterSunday(int $year): \DateTimeImmutable
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = (($h + $l - 7 * $m + 114) % 31) + 1;

        return new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day));
    }
}
