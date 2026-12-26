<?php

namespace App\Service\Course;

/**
 * Ce que « habituel » veut dire dans toute la partie Courses: achete au moins DAYS jours differents dans les MONTHS
 * derniers mois (plusieurs lignes le meme jour ne comptent que pour un jour d'achat). La regle n'est ecrite qu'ici:
 * le filtre « Mes habituels » et l'ordre des recherches (CourseCatalog, qui envoie « usual » a la page), le releve
 * des prix a imprimer (CoursePriceSurveyBuilder) et les alertes de prix (CoursePriceAlerts) la lisent.
 */
final class CourseHabit
{
    public const MONTHS = 6;
    public const DAYS = 2;

    /** Premier jour compte. */
    public static function since(\DateTimeImmutable $today): \DateTimeImmutable
    {
        return $today->modify('-' . self::MONTHS . ' months');
    }

    /** @param int $days jours d'achat differents depuis since() */
    public static function isUsual(int $days): bool
    {
        return $days >= self::DAYS;
    }

    /** « au moins 2 jours différents en 6 mois »: la regle, dite partout avec les memes mots. */
    public static function words(): string
    {
        return sprintf('au moins %d jours différents en %d mois', self::DAYS, self::MONTHS);
    }
}
