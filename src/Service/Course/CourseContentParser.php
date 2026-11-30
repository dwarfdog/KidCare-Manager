<?php

namespace App\Service\Course;

use App\Entity\CourseProduct;

/**
 * Lit la contenance ecrite dans un libelle de ticket ou un nom de produit: "250G", "1,5kg", "70CL",
 * "6X1.15L" (six fois 1,15 l), "X10" (dix pieces). Sert a ramener un prix a la piece a un prix au
 * kilo ou au litre, pour comparer deux paquets de tailles differentes.
 */
final class CourseContentParser
{
    private const UNITS = [
        'kg' => [CourseProduct::UNIT_KG, 1.0],
        'g' => [CourseProduct::UNIT_G, 1.0],
        'gr' => [CourseProduct::UNIT_G, 1.0],
        'l' => [CourseProduct::UNIT_L, 1.0],
        'cl' => [CourseProduct::UNIT_ML, 10.0],
        'ml' => [CourseProduct::UNIT_ML, 1.0],
    ];

    /**
     * @return array{quantity: float, unit: string}|null contenance totale d'une piece, ou null si le libelle n'en dit rien
     */
    public static function parse(string $label): ?array
    {
        $label = mb_strtolower($label);

        // "6x1,15l", "16 x 125 g": un lot de n contenants.
        if (preg_match('/(?<![\d.,])(?<count>\d{1,3})\s?x\s?(?<size>\d{1,4}(?:[.,]\d{1,3})?)\s?(?<unit>kg|gr|g|cl|ml|l)(?![a-z])/u', $label, $m) === 1) {
            return self::content((float) $m['count'] * self::number($m['size']), $m['unit']);
        }
        if (preg_match('/(?<![\d.,a-z])(?<size>\d{1,4}(?:[.,]\d{1,3})?)\s?(?<unit>kg|gr|g|cl|ml|l)(?![a-z])/u', $label, $m) === 1) {
            return self::content(self::number($m['size']), $m['unit']);
        }
        // "x10", "x 6": un lot de n pieces.
        if (preg_match('/(?<![a-z\d])x\s?(?<count>\d{1,3})(?![\d.,])/u', $label, $m) === 1 && (int) $m['count'] > 1) {
            return ['quantity' => (float) $m['count'], 'unit' => CourseProduct::UNIT_PIECE];
        }

        return null;
    }

    /**
     * @return array{quantity: float, unit: string}|null
     */
    private static function content(float $quantity, string $unit): ?array
    {
        [$normalized, $factor] = self::UNITS[$unit];
        $quantity *= $factor;

        return $quantity > 0 ? ['quantity' => round($quantity, 3), 'unit' => $normalized] : null;
    }

    private static function number(string $value): float
    {
        return (float) str_replace(',', '.', $value);
    }
}
