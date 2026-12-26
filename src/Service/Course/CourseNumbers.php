<?php

namespace App\Service\Course;

use App\Service\FrenchNumber;

/**
 * Lecture d'un nombre saisi a la main ou ecrit par un tableur: « 12,5 », « 12.5 », « 1 234,56 », « 1.234,56 »,
 * « 1,234.56 ». Une seule regle pour la relecture d'un ticket, le total saisi et les fichiers CSV/XLSX.
 */
final class CourseNumbers
{
    /** Le nombre lu; comme un transtypage, 0.0 quand le texte n'en porte aucun, ou un nombre trop grand (« 1e309 »). */
    public static function parse(string $value): float
    {
        $number = (float) FrenchNumber::canonical($value);

        return is_finite($number) ? $number : 0.0;
    }

    /** Le nombre lu, ou null quand le texte n'est pas un nombre. */
    public static function tryParse(string $value): ?float
    {
        return FrenchNumber::parse($value);
    }
}
