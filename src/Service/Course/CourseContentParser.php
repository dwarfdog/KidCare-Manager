<?php

namespace App\Service\Course;

use App\Entity\CourseProduct;

/**
 * Lit la contenance ecrite dans un libelle de ticket ou un nom de produit: "250G", "1,5kg", "70CL",
 * "6X1.15L" et "1.15L X6" (six fois 1,15 l), "X3 900G" (900 g en tout), "X10" (dix pieces). Sert a ramener un prix a la piece a un prix au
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
        // « 1.000 g », « 1.500 ml »: en grammes ou en millilitres, un point suivi de trois chiffres separe les
        // milliers (personne ne vend 1 g au milligramme pres). Lu comme une decimale, le prix au kilo serait
        // multiplie par mille.
        $label = preg_replace('/(?<![\d.,])([1-9])\.(\d{3})(?=\s?(?:gr|g|ml)(?![a-z]))/u', '$1$2', $label) ?? $label;

        // "6x1,15l", "16 x 125 g", "6*33cl": un lot de n contenants.
        if (preg_match('/(?<![\d.,])(?<count>\d{1,3})\s?[x×*]\s?(?<size>\d{1,4}(?:[.,]\d{1,3})?)\s?(?<unit>kg|gr|g|cl|ml|l)(?![a-z])/u', $label, $m) === 1) {
            return self::content((float) $m['count'] * self::number($m['size']), $m['unit']);
        }
        // "33cl x6", "125 g x 4": la contenance d'un contenant, puis leur nombre. Le total est le produit
        // des deux (1,98 l, 500 g). A l'inverse, "x3 900g" ecrit le nombre puis le poids total du lot: il
        // est lu plus bas comme 900 g.
        if (preg_match('/(?<![\d.,a-z])(?<size>\d{1,4}(?:[.,]\d{1,3})?)\s?(?<unit>kg|gr|g|cl|ml|l)\s?[x×*]\s?(?<count>\d{1,3})(?![\d.,a-z])/u', $label, $m) === 1 && (int) $m['count'] > 1) {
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
