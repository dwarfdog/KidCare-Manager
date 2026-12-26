<?php

namespace App\Service\Course;

use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;

/**
 * Prix d'un meme article releves sur des paquets differents (« 150 g » et « 300 g », boite de 6 et boite de 12).
 *
 * Tels que vendus, ils ne se comparent pas: l'ecart serait celui des paquets. Ils se ramenent au kilo, au litre ou a
 * l'unite, et l'ecran ecrit les deux contenus. Des paquets egaux, ou dont un contenu est inconnu, se comparent tels que
 * vendus.
 *
 * Un prix est un point ou un dernier prix du releve (CoursePriceBook): unit, unitPrice, content, count, referencePrice
 * et referenceUnit.
 */
final class CoursePackPrices
{
    /**
     * Vrai quand deux prix a la piece portent deux contenus connus et differents, ou deux nombres d'unites connus et differents.
     *
     * @param array<string, mixed> $one
     * @param array<string, mixed> $two
     */
    public static function differ(array $one, array $two): bool
    {
        if ($one['unit'] !== CourseProduct::UNIT_PIECE || $two['unit'] !== CourseProduct::UNIT_PIECE) {
            return false;
        }

        return ($one['content'] !== null && $two['content'] !== null && !CourseUnits::sameContent($one['content'], $two['content']))
            || (($one['count'] ?? null) !== null && ($two['count'] ?? null) !== null && !CourseUnits::sameCount((float) $one['count'], (float) $two['count']));
    }

    /**
     * Vrai quand deux au moins de ces prix portent sur des paquets differents.
     *
     * @param array<int|string, array<string, mixed>> $prices
     */
    public static function mixed(array $prices): bool
    {
        $prices = array_values($prices);
        foreach ($prices as $index => $one) {
            foreach (array_slice($prices, $index + 1) as $two) {
                if (self::differ($one, $two)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Ces prix ramenes a une seule mesure, celle ou $anchor se lit: a l'unite quand le type se compare a l'unite et que
     * les nombres d'unites sont connus (ou quand ils different et qu'il n'y a ni poids ni volume), sinon au kilo ou au
     * litre.
     *
     * Un prix qui ne s'y ramene pas est absent de « values ». Null quand $anchor lui-meme ne se ramene a rien.
     *
     * @param array<int|string, array<string, mixed>> $prices
     * @param array<string, mixed>                    $anchor
     *
     * @return array{unit: string, label: string, values: array<int|string, float>, sizes: array<int|string, float>}|null
     *                                                                                                                 sizes: ce que contient chaque paquet, dans « unit »
     */
    public static function bring(array $prices, array $anchor, CourseProduct $product): ?array
    {
        $by = $product->getGroup() ?? $product;
        $byUnit = self::byUnit($product);
        $prices = array_map(static fn (array $price): array => self::known($price, $product), $prices);
        $anchor = self::known($anchor, $product);
        $counted = array_filter($prices, static fn (array $price): bool => self::counted($price));
        $weighed = ($anchor['referencePrice'] ?? null) !== null
            ? array_filter($prices, static fn (array $price): bool => ($price['referencePrice'] ?? null) !== null && $price['referencePrice'] > 0 && $price['referenceUnit'] === $anchor['referenceUnit'])
            : [];
        $counts = array_map(static fn (array $price): string => number_format((float) $price['count'], 3, '.', ''), $counted);
        $several = count(array_unique($counts)) > 1;
        $perUnit = self::counted($anchor) && ($byUnit ? $several || count($counted) >= count($weighed) : $several && $weighed === []);
        if ($perUnit) {
            return [
                'unit' => CourseProductGroup::COMPARE_UNIT,
                'label' => CourseUnits::countLabel($by->getCompareLabel()),
                'values' => array_map(static fn (array $price): float => round($price['unitPrice'] / (float) $price['count'], 4), $counted),
                'sizes' => array_map(static fn (array $price): float => (float) $price['count'], $counted),
            ];
        }
        if ($weighed === []) {
            return null;
        }

        return [
            'unit' => (string) $anchor['referenceUnit'],
            'label' => CourseUnits::label((string) $anchor['referenceUnit']),
            'values' => array_map(static fn (array $price): float => (float) $price['referencePrice'], $weighed),
            'sizes' => array_map(static fn (array $price): float => $price['unitPrice'] / $price['referencePrice'], $weighed),
        ];
    }

    /**
     * Ce prix avec le nombre d'unites qui sert a le comparer: compare « à l'unité » sans nom d'unite, un paquet au nombre
     * inconnu vaut 1 piece (« countSource »: « assumed »), comme sur la fiche (CourseUnits::compare()). Avec un nom
     * d'unite, le nombre reste inconnu.
     *
     * @param array<string, mixed> $price
     *
     * @return array<string, mixed>
     */
    public static function known(array $price, CourseProduct $product): array
    {
        $label = ($product->getGroup() ?? $product)->getCompareLabel();
        $named = ($product->getGroup() ?? $product)->getCompareUnit() === CourseProductGroup::COMPARE_UNIT && CourseUnits::isNamedUnit($label);

        return ($price['count'] ?? null) === null && $price['unit'] === CourseProduct::UNIT_PIECE && self::byUnit($product) && !$named
            ? ['count' => 1.0, 'countSource' => 'assumed'] + $price
            : $price;
    }

    /**
     * Le nom de l'unite dans laquelle dire le contenu de paquets ramenes par bring(): null (leur poids ou leur volume)
     * quand ils ne se comparent pas a l'unite, ou quand ils en comptent tous autant.
     *
     * @param array{unit: string, label: string, values: array<int|string, float>, sizes: array<int|string, float>} $brought
     */
    public static function sizeLabel(array $brought): ?string
    {
        return $brought['unit'] === CourseProductGroup::COMPARE_UNIT && max($brought['sizes']) - min($brought['sizes']) >= 0.0005 ? $brought['label'] : null;
    }

    /** Vrai quand le type de l'article, ou l'article sans type, se compare a l'unite. */
    public static function byUnit(CourseProduct $product): bool
    {
        return in_array(($product->getGroup() ?? $product)->getCompareUnit(), [CourseProductGroup::COMPARE_UNIT, CourseProduct::UNIT_PIECE], true);
    }

    /**
     * La mesure commune a deux prix d'un article: a l'unite quand son type se compare ainsi et que les deux paquets ont
     * un nombre d'unites connu, sinon au kilo ou au litre. Null quand ils n'en ont pas.
     *
     * @param array<string, mixed> $one
     * @param array<string, mixed> $two
     *
     * @return array{unit: string, label: string, values: array{0: float, 1: float}}|null unit: COMPARE_UNIT, « kg » ou « l »
     */
    public static function common(array $one, array $two, CourseProduct $product): ?array
    {
        [$one, $two] = [self::known($one, $product), self::known($two, $product)];
        if (self::byUnit($product) && self::counted($one) && self::counted($two)) {
            return [
                'unit' => CourseProductGroup::COMPARE_UNIT,
                'label' => CourseUnits::countLabel(($product->getGroup() ?? $product)->getCompareLabel()),
                'values' => [$one['unitPrice'] / (float) $one['count'], $two['unitPrice'] / (float) $two['count']],
            ];
        }
        if (($one['referencePrice'] ?? null) === null || ($two['referencePrice'] ?? null) === null || $one['referencePrice'] <= 0 || $two['referencePrice'] <= 0 || $one['referenceUnit'] !== $two['referenceUnit']) {
            return null;
        }

        return ['unit' => (string) $one['referenceUnit'], 'label' => CourseUnits::label((string) $one['referenceUnit']), 'values' => [(float) $one['referencePrice'], (float) $two['referencePrice']]];
    }

    /**
     * Ce que contient le paquet d'un prix, dans la mesure qui le compare: « 150 g », « 6 œufs »; chaine vide si rien n'est connu.
     *
     * @param array<string, mixed> $price
     * @param string|null          $label nom de l'unite comptee, quand la comparaison se fait a l'unite
     */
    public static function size(array $price, ?string $label = null): string
    {
        if ($label !== null && self::counted($price)) {
            return CourseUnits::quantity((float) $price['count'], CourseProduct::UNIT_PIECE) . ' ' . CourseUnits::plural($label, (float) $price['count']);
        }

        return $price['content'] !== null ? CourseUnits::content($price['content']['quantity'], $price['content']['unit']) : '';
    }

    /**
     * Ce que contiennent deux paquets differents: leur nombre d'unites quand la comparaison se fait a l'unite et que les
     * nombres different, sinon leur poids ou leur volume.
     *
     * @param array<string, mixed> $one
     * @param array<string, mixed> $two
     * @param string|null          $label nom de l'unite comptee, quand la comparaison se fait a l'unite
     *
     * @return array{0: string, 1: string}
     */
    public static function sizes(array $one, array $two, ?string $label): array
    {
        $label = $label !== null && CourseUnits::sameCount($one['count'] ?? null, $two['count'] ?? null) ? null : $label;

        return [self::size($one, $label), self::size($two, $label)];
    }

    /** @param array<string, mixed> $price */
    private static function counted(array $price): bool
    {
        return $price['unit'] === CourseProduct::UNIT_PIECE && ($price['count'] ?? null) !== null && $price['count'] > 0 && $price['unitPrice'] > 0;
    }
}
