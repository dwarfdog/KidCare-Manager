<?php

namespace App\Service\Course\Label;

use App\Entity\CourseProduct;
use App\Service\Course\CoursePriceBook;
use App\Service\Course\CourseUnits;
use App\Service\FrenchNumber;

/**
 * Ce que les ecrans montrent d'une etiquette lue (assets/controllers/course_label_controller.js): chaque valeur avec ce
 * qu'elle est exactement.
 *
 * Rien n'est prerempli: chacune se prend par son bouton « Reprendre ».
 *
 * @phpstan-import-type Reading from CourseLabelParser
 * @phpstan-import-type Price from CourseLabelParser
 */
final class CourseLabelView
{
    private const SAYS = [
        CourseLabelParser::MAIN => 'prix lu sur l\'étiquette',
        CourseLabelParser::OTHER => 'un des prix lus sur l\'étiquette (l\'un d\'eux peut être barré)',
        CourseLabelParser::OLD => 'ancien prix, d\'après l\'étiquette',
        CourseLabelParser::CARD => 'avec la carte, d\'après l\'étiquette',
        CourseLabelParser::NO_CARD => 'sans la carte, d\'après l\'étiquette',
        CourseLabelParser::BY_WEIGHT => 'seul prix lu : celui du kilo ou du litre',
    ];

    /**
     * @param array<string, mixed> $stored une lecture (Reading), avec « language » et « by » (local ou claude)
     *
     * @return array{prices: list<array{value: string, text: string, unit: string, says: string, check: ?string, agrees: ?bool}>, content: ?array{count: string, each: string, unit: string, text: string}, article: string, contentState: 'same'|'different'|'missing'|null, base: ?string, warning: ?string, deposit: ?string, promo: bool, by: string, empty: bool}
     */
    public static function present(array $stored, CourseProduct $product): array
    {
        $content = is_array($stored['content'] ?? null) ? $stored['content'] : null;
        $base = is_array($stored['base'] ?? null) ? $stored['base'] : null;
        $size = $content !== null ? CourseUnits::pack($content['count'], $content['quantity'], $content['unit']) : '';
        $prices = [];
        $agreed = null;
        // Plusieurs prix sans mot qui les distingue: aucun n'est dit etre « le » prix.
        $several = in_array(CourseLabelParser::OTHER, array_column((array) ($stored['prices'] ?? []), 'kind'), true);
        foreach ((array) ($stored['prices'] ?? []) as $price) {
            $check = CourseLabelParser::check($price, $content, $base);
            $text = self::money((float) $price['value']);
            $prices[] = [
                'value' => number_format((float) $price['value'], 2, ',', ''),
                'text' => $text . ($price['unit'] === CourseProduct::UNIT_KG ? ' le kilo' : ($price['unit'] === CourseProduct::UNIT_L ? ' le litre' : '')),
                'unit' => $price['unit'],
                'says' => self::SAYS[$several && $price['kind'] === CourseLabelParser::MAIN ? CourseLabelParser::OTHER : $price['kind']] ?? self::SAYS[CourseLabelParser::MAIN],
                'check' => $check === null || $base === null ? ($price['sure'] ? null : 'Aucune virgule n\'a été lue : vérifiez sur l\'étiquette.')
                    : sprintf('%s pour %s font %s ; l\'étiquette indique %s%s', $text, $size, CourseUnits::unitPrice($check['computed'], $base['unit']), CourseUnits::unitPrice($base['value'], $base['unit']), $check['agrees'] ? ' : cela concorde.' : '.'),
                'agrees' => $check['agrees'] ?? null,
            ];
            if ($check !== null) {
                $agreed = $agreed === true || $check['agrees'];
            }
        }

        return [
            'prices' => $prices,
            'content' => $content !== null ? ['count' => $content['count'] !== null ? self::plain($content['count']) : '', 'each' => self::plain($content['each']), 'unit' => $content['unit'], 'text' => $size] : null,
            'article' => CourseUnits::pack($product->getUnitCount(), $product->getPackageQuantity(), $product->getContentUnit()),
            'contentState' => $content !== null && $product->getDefaultUnit() === CourseProduct::UNIT_PIECE ? self::contentState($content, $product) : null,
            'base' => $base !== null ? CourseUnits::unitPrice($base['value'], $base['unit']) : null,
            'warning' => $agreed === false ? 'Aucun prix lu ne concorde avec le prix au kilo ou au litre écrit sur l\'étiquette : le prix ou le contenu a peut-être été mal lu, comparez avec l\'étiquette.' : null,
            'deposit' => isset($stored['deposit']) ? self::money((float) $stored['deposit']) : null,
            'promo' => (bool) ($stored['promo'] ?? false),
            'by' => ($stored['by'] ?? 'local') === 'claude' ? 'Lu par Claude' : 'Lu sur le serveur, ' . (($stored['language'] ?? 'fra') === 'deu' ? 'en allemand (magasin en Allemagne)' : 'en français'),
            'empty' => $prices === [],
        ];
    }

    /**
     * @param array{count: ?float, each: float, unit: string, quantity: float} $content
     *
     * @return 'same'|'different'|'missing'
     */
    private static function contentState(array $content, CourseProduct $product): string
    {
        $known = CoursePriceBook::productContent($product);
        if ($known === null) {
            return 'missing';
        }
        $read = CourseUnits::convert((float) $content['quantity'], $content['unit'], $known['unit']);
        // Le meme poids en un ou plusieurs contenants est le meme contenu, sauf si l'article dit un autre nombre.
        $sameCount = $content['count'] === null || $product->getUnitCount() === null || abs($content['count'] - $product->getUnitCount()) < 0.001;

        return $read !== null && abs($read - $known['quantity']) < 0.005 * $known['quantity'] && $sameCount ? 'same' : 'different';
    }

    private static function money(float $value): string
    {
        return FrenchNumber::money($value);
    }

    private static function plain(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, ',', ''), '0'), ',');
    }
}
