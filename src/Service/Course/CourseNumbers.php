<?php

namespace App\Service\Course;

/**
 * Lecture d'un nombre ecrit par quelqu'un ou par un tableur: « 12,5 », « 12.5 », « 1 234,56 », « 1.234,56 »,
 * « 1,234.56 ». Une seule regle pour la relecture d'un ticket, le total saisi et les fichiers CSV/XLSX, qui
 * en avaient chacun une (et « 1,234.56 » y donnait 1,23456 a un endroit, 1234,56 a un autre).
 */
final class CourseNumbers
{
    /** Le nombre lu; comme un transtypage, 0.0 quand le texte n'en porte aucun. */
    public static function parse(string $value): float
    {
        return (float) self::clean($value);
    }

    /** Le nombre lu, ou null quand le texte n'est pas un nombre. */
    public static function tryParse(string $value): ?float
    {
        $clean = self::clean($value);

        return is_numeric($clean) ? (float) $clean : null;
    }

    private static function clean(string $value): string
    {
        // Espaces de milliers (y compris insecables) retires; le vrai signe moins (U+2212) vaut un tiret.
        $value = str_replace("\u{2212}", '-', trim(str_replace(["\xc2\xa0", "\xe2\x80\xaf", ' '], '', $value)));
        if (str_contains($value, ',') && str_contains($value, '.')) {
            // Le dernier des deux signes est celui des decimales: « 1.234,56 » comme « 1,234.56 ».
            $value = strrpos($value, ',') > strrpos($value, '.') ? str_replace('.', '', $value) : str_replace(',', '', $value);
        }

        return str_replace(',', '.', $value);
    }
}
