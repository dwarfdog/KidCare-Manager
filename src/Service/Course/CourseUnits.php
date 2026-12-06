<?php

namespace App\Service\Course;

use App\Entity\CourseProduct;

/**
 * Unites de la partie Courses: libelles, conversions (kg et g, l et ml) et mise en forme.
 * Une quantite a la piece ne se convertit jamais en poids ou en volume: le prix au kilo d'un produit
 * ne dit rien du prix d'une piece.
 */
final class CourseUnits
{
    private const LABELS = [
        CourseProduct::UNIT_PIECE => 'pièce',
        CourseProduct::UNIT_KG => 'kg',
        CourseProduct::UNIT_G => 'g',
        CourseProduct::UNIT_L => 'l',
        CourseProduct::UNIT_ML => 'ml',
    ];

    /** Famille de l'unite et nombre d'unites de base (g ou ml) qu'elle contient. */
    private const FAMILIES = [
        CourseProduct::UNIT_KG => ['mass', 1000.0],
        CourseProduct::UNIT_G => ['mass', 1.0],
        CourseProduct::UNIT_L => ['volume', 1000.0],
        CourseProduct::UNIT_ML => ['volume', 1.0],
    ];

    public static function label(string $unit): string
    {
        return self::LABELS[$unit] ?? $unit;
    }

    /** Famille d'une unite de contenance: « mass » (g, kg), « volume » (ml, l), ou null. */
    public static function family(string $unit): ?string
    {
        return self::FAMILIES[$unit][0] ?? null;
    }

    /** Quantite exprimee dans une autre unite, ou null si les deux unites ne se comparent pas. */
    public static function convert(float $quantity, string $from, string $to): ?float
    {
        if ($from === $to) {
            return $quantity;
        }
        $source = self::FAMILIES[$from] ?? null;
        $target = self::FAMILIES[$to] ?? null;
        if ($source === null || $target === null || $source[0] !== $target[0]) {
            return null;
        }

        return $quantity * $source[1] / $target[1];
    }

    /** "3" pour trois pieces, "0,596 kg" pour un poids. */
    public static function quantity(float|string|null $quantity, string $unit): string
    {
        $number = self::trimmed((float) $quantity, 3);

        return $unit === CourseProduct::UNIT_PIECE ? $number : $number . ' ' . self::label($unit);
    }

    /** "12,95 € / kg": deux decimales; quatre seulement pour un tout petit prix qui en a besoin (prix au gramme). */
    public static function unitPrice(float|string|null $price, string $unit): string
    {
        if ($price === null || $price === '') {
            return '—';
        }
        $price = (float) $price;
        $decimals = abs($price) < 0.1 && abs(round($price, 2) - $price) >= 0.00005 ? 4 : 2;

        return number_format($price, $decimals, ',', ' ') . ' € / ' . self::label($unit);
    }

    /**
     * Prix ramene au kilo ou au litre. Pour un produit vendu au poids ou au volume, c'est son prix a
     * l'unite converti; pour un produit vendu a la piece, il faut connaitre sa contenance.
     *
     * @param array{quantity: float, unit: string}|null $content contenance d'une piece
     * @return array{price: float, unit: string}|null null quand le prix ne peut pas etre ramene au kilo ou au litre
     */
    public static function reference(float $unitPrice, string $unit, ?array $content): ?array
    {
        $family = self::FAMILIES[$unit] ?? null;
        if ($family !== null) {
            // 1 kg = 1000 g: un prix au gramme vaut mille fois plus au kilo.
            return ['price' => round($unitPrice * 1000.0 / $family[1], 4), 'unit' => $family[0] === 'mass' ? CourseProduct::UNIT_KG : CourseProduct::UNIT_L];
        }
        $contentFamily = $content !== null ? (self::FAMILIES[$content['unit']] ?? null) : null;
        if ($unit !== CourseProduct::UNIT_PIECE || $content === null || $contentFamily === null || $content['quantity'] <= 0) {
            return null;
        }

        return ['price' => round($unitPrice / ($content['quantity'] * $contentFamily[1] / 1000.0), 4), 'unit' => $contentFamily[0] === 'mass' ? CourseProduct::UNIT_KG : CourseProduct::UNIT_L];
    }

    /**
     * Prix ramene a l'unite de comparaison d'un nom usuel, pour que tous ses articles se lisent dans la
     * meme unite quelle que soit la facon dont l'enseigne les vend:
     *  - "kg" ou "l": par la contenance (un fromage de 250 g a 3,00 € vaut 12,00 € le kilo);
     *  - "unit": a l'unite comptee (une boite de 6 œufs a 1,80 € vaut 0,30 € l'œuf);
     *  - "piece": a la piece, tel que vendu;
     *  - aucune unite choisie: au kilo ou au litre si la contenance le permet, sinon tel que vendu.
     *
     * @param array{quantity: float, unit: string}|null $content contenance d'une piece
     * @return array{price: float, unit: string, label: string, exact: bool}|null null quand il manque une information
     *                                                                           (contenance, nombre d'unites) pour ramener le prix a l'unite demandee
     */
    public static function compare(float $unitPrice, string $soldUnit, ?array $content, ?float $unitCount, ?string $compareUnit, ?string $compareLabel = null): ?array
    {
        if ($unitPrice <= 0) {
            return null;
        }
        if ($compareUnit === CourseProduct::UNIT_KG || $compareUnit === CourseProduct::UNIT_L) {
            $reference = self::reference($unitPrice, $soldUnit, $content);

            return $reference !== null && $reference['unit'] === $compareUnit
                ? ['price' => $reference['price'], 'unit' => $compareUnit, 'label' => self::label($compareUnit), 'exact' => true]
                : null;
        }
        if ($compareUnit === 'unit') {
            // "Lot de 6" tient lieu de nombre d'unites quand celui-ci n'est pas saisi a part.
            $count = $unitCount ?? ($content !== null && $content['unit'] === CourseProduct::UNIT_PIECE ? $content['quantity'] : null);

            return $soldUnit === CourseProduct::UNIT_PIECE && $count !== null && $count > 0
                ? ['price' => round($unitPrice / $count, 4), 'unit' => 'unit', 'label' => $compareLabel !== null && $compareLabel !== '' ? $compareLabel : 'unité', 'exact' => true]
                : null;
        }
        if ($compareUnit === CourseProduct::UNIT_PIECE) {
            return $soldUnit === CourseProduct::UNIT_PIECE ? ['price' => $unitPrice, 'unit' => CourseProduct::UNIT_PIECE, 'label' => self::label(CourseProduct::UNIT_PIECE), 'exact' => true] : null;
        }
        $reference = self::reference($unitPrice, $soldUnit, $content);
        if ($reference !== null) {
            return ['price' => $reference['price'], 'unit' => $reference['unit'], 'label' => self::label($reference['unit']), 'exact' => false];
        }

        return ['price' => $unitPrice, 'unit' => $soldUnit, 'label' => self::label($soldUnit), 'exact' => false];
    }

    /** "12,00 € / kg", "0,30 € / œuf". */
    public static function price(float|string|null $price, string $label): string
    {
        if ($price === null || $price === '') {
            return '—';
        }
        $price = (float) $price;
        $decimals = abs($price) < 0.1 && abs(round($price, 2) - $price) >= 0.00005 ? 3 : 2;

        return number_format($price, $decimals, ',', ' ') . ' € / ' . $label;
    }

    /** "250 g", "1,5 kg", "lot de 10". */
    public static function content(float|string|null $quantity, ?string $unit): string
    {
        if ($quantity === null || $quantity === '' || $unit === null || (float) $quantity <= 0) {
            return '';
        }

        return $unit === CourseProduct::UNIT_PIECE ? 'lot de ' . self::trimmed((float) $quantity, 0) : self::trimmed((float) $quantity, 3) . ' ' . self::label($unit);
    }

    private static function trimmed(float $value, int $decimals): string
    {
        $text = number_format($value, $decimals, ',', ' ');

        return str_contains($text, ',') ? rtrim(rtrim($text, '0'), ',') : $text;
    }
}
