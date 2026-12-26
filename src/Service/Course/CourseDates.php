<?php

namespace App\Service\Course;

/**
 * Regle commune des dates des Courses, lues ou saisies: une date ecrite « 2026-11-07 » doit exister au calendrier (le
 * 31 fevrier n'est pas reporte au mois suivant) et tomber entre 2000 et 2099.
 */
final class CourseDates
{
    public const FIRST_YEAR = 2000;
    public const LAST_YEAR = 2099;

    /** Le jour ecrit au format AAAA-MM-JJ; null quand il n'existe pas ou sort des bornes. */
    public static function day(mixed $text): ?\DateTimeImmutable
    {
        return is_string($text) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $text, $part) === 1 ? self::of((int) $part[1], (int) $part[2], (int) $part[3]) : null;
    }

    /** Le jour donne par ses nombres; null quand il n'existe pas ou sort des bornes. */
    public static function of(int $year, int $month, int $day): ?\DateTimeImmutable
    {
        return $year >= self::FIRST_YEAR && $year <= self::LAST_YEAR && checkdate($month, $day, $year)
            ? new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day))
            : null;
    }

    /**
     * Date d'un achat: un jour deja passe ou en cours; un jour d'avance est admis pour un serveur en retard sur le
     * fuseau du magasin.
     */
    public static function purchase(?\DateTimeImmutable $day): ?\DateTimeImmutable
    {
        return $day !== null && $day <= new \DateTimeImmutable('+1 day') ? $day : null;
    }
}
