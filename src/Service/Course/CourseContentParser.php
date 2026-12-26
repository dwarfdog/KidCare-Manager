<?php

namespace App\Service\Course;

use App\Entity\CourseProduct;

/**
 * Lit la contenance ecrite dans un libelle de ticket ou un nom de produit: "250G", "1,5kg", "70CL",
 * "6X1.15L" et "1.15L X6" (six fois 1,15 l), "X3 900G" (900 g en tout), "X10" (dix pieces). Sert a ramener un prix a la
 * piece a un prix au kilo ou au litre, pour comparer deux paquets de tailles differentes.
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
        $read = self::read($label);

        return $read !== null ? ['quantity' => $read['quantity'], 'unit' => $read['unit']] : null;
    }

    /**
     * Nombre d'unites du paquet ecrit dans un libelle: seul (« X10 »), ou colle a la taille d'une unite (« 12X33CL »,
     * « 33CL X6 »). « X3 900G » ecrit un nombre et le poids total: seul le poids est lu.
     */
    public static function units(string $label): ?float
    {
        return self::read($label)['count'] ?? null;
    }

    /**
     * @return array{quantity: float, unit: string, count: ?float}|null count: nombre d'unites ecrit, s'il depasse 1
     */
    private static function read(string $label): ?array
    {
        $label = mb_strtolower($label);
        // « 1.000 g », « 1,500 ml »: en grammes ou en millilitres, un point ou une virgule suivi de trois chiffres
        // separe les milliers (le milligramme n'est pas une precision de vente). Lu comme une decimale, le prix au kilo
        // serait multiplie par mille.
        $label = preg_replace('/(?<![\d.,])([1-9])[.,](\d{3})(?=\s?(?:gr|g|ml)(?![a-z]))/u', '$1$2', $label) ?? $label;

        // « 1kg500 », « 1 kg 500 g »: un kilo et demi.
        $label = preg_replace('/(?<![\d.,])(\d{1,2})\s?kg(?:(\d{3})(?:\s?gr?)?|\s(\d{3})\s?gr?)(?![\da-z])/u', '$1.$2$3kg', $label) ?? $label;
        // Contenus dont le total est incertain: rien n'est lu (celui de l'article sert).
        //  - deux contenus ajoutes (« 500 g + 100 g gratuit »);
        //  - plus d'un multiplicateur (« 6 x 4 x 125g », « 2 x (6 x 33cl) », « 6x33cl x2 »);
        //  - une fraction ou un lot ecrit avec une barre (« 6/33cl », « 1/2l »);
        //  - « 1 500 g »: mille cinq cents grammes, ou un paquet de 500 g.
        $size = '\d{1,4}(?:[.,]\d{1,3})?\s?(?:kg|gr|g|cl|ml|l)(?![a-z])';
        foreach ([
            '/' . $size . '\s?\+\s?' . $size . '/u',
            '/\d\s?[x×*]\s?\(?\s?\d{1,3}\s?[x×*]\s?' . $size . '/u',
            '/(?<![\d.,])\d{1,3}\s?[x×*]\s?' . $size . '\s?\)?\s?[x×*]\s?\d/u',
            '/\d\/' . $size . '/u',
            '/(?<![\d.,\/a-z])1\s\d{3}\s?(?:gr|g|ml)(?![a-z])/u',
        ] as $unsure) {
            if (preg_match($unsure, $label) === 1) {
                return null;
            }
        }

        // Un lot et un autre total (« 1l 6x1l »): aucun n'est retenu.
        if (self::contradictory($label, true)) {
            return null;
        }

        // "6x1,15l", "16 x 125 g", "6*33cl": un lot de n contenants.
        if (preg_match('/(?<![\d.,])(?<count>\d{1,3})\s?[x×*]\s?(?<size>\d{1,4}(?:[.,]\d{1,3})?)\s?(?<unit>kg|gr|g|cl|ml|l)(?![a-z])/u', $label, $m) === 1) {
            return self::pack((float) $m['count'], self::number($m['size']), $m['unit']);
        }
        // "33cl x6", "125 g x 4": la contenance d'un contenant, puis leur nombre. Le total est le produit
        // des deux (1,98 l, 500 g). A l'inverse, "x3 900g" ecrit le nombre puis le poids total du lot: il
        // est lu plus bas comme 900 g.
        if (preg_match('/(?<![\d.,a-z])(?<size>\d{1,4}(?:[.,]\d{1,3})?)\s?(?<unit>kg|gr|g|cl|ml|l)\s?[x×*]\s?(?<count>\d{1,3})(?![\d.,a-z])/u', $label, $m) === 1 && (int) $m['count'] > 1) {
            return self::pack((float) $m['count'], self::number($m['size']), $m['unit']);
        }
        // « ST YORRE 6 1,15L »: un nombre seul colle a la contenance est sans doute un lot dont le ticket a perdu le
        // « x ». Ni 1,15 l ni 6,9 l n'est certain: la contenance n'est pas lue (celle de l'article sert). « 1/4 420G »
        // n'est pas ce cas.
        $lost = preg_match('/(?<![\d.,\/a-z])(?:[2-9]|[1-9]\d)\s+\d{1,4}(?:[.,]\d{1,3})?\s?(?:kg|gr|g|cl|ml|l)(?![a-z])/u', $label) === 1;
        if (!$lost && preg_match('/(?<![\d.,a-z])(?<size>\d{1,4}(?:[.,]\d{1,3})?)\s?(?<unit>kg|gr|g|cl|ml|l)(?![a-z])/u', $label, $m) === 1) {
            return self::withBonus($label) ?? self::pack(1.0, self::number($m['size']), $m['unit']);
        }
        // "x10", "x 6": un lot de n pieces.
        if (preg_match('/(?<![a-z\d])x\s?(?<count>\d{1,3})(?![\d.,])/u', $label, $m) === 1 && (int) $m['count'] > 1) {
            return ['quantity' => (float) $m['count'], 'unit' => CourseProduct::UNIT_PIECE, 'count' => (float) $m['count']];
        }

        return null;
    }

    /**
     * Le contenu ecrit sur une fiche d'Open Food Facts. « 6 bouteilles de 1,5 L », « 4 pots x 125 g », « 6 canettes 33
     * cl »: un nombre de choses, puis la taille d'une seule. Le total n'est pas devine: rien n'est rendu. « 1 500 g » y
     * est un seul nombre, ecrit avec l'espace des milliers. Les unites en toutes lettres, les decilitres et les
     * milligrammes se lisent aussi. Deux totaux differents (« 1 l (6 x 1 l) »): rien n'est rendu.
     *
     * @return array{quantity: float, unit: string}|null
     */
    public static function parseRecord(string $written): ?array
    {
        $written = self::plainRecord($written);
        // Cinq chiffres et plus: seul sur la fiche, le nombre est le contenu.
        if (preg_match('/^(\d{5,6})\s?(gr|g|ml)(?:\s?[e℮])?$/iu', $written, $m) === 1) {
            return self::content((float) $m[1], mb_strtolower($m[2]));
        }

        return preg_match('/\d\s*(?!(?:kg|gr|cl|ml)\b)\p{L}{2,}[\p{L}\s\'’.]*?[x×*]?\s*\d/iu', $written) === 1 || self::contradictory($written) ? null : self::parse($written);
    }

    /**
     * Le contenu d'une fiche avec les ecritures que parse() connait: unites en abrege, nombres sans separateur de
     * milliers.
     */
    private static function plainRecord(string $written): string
    {
        $number = '(\d+(?:[.,]\d+)?)';
        $scaled = static fn (float $factor, string $unit): \Closure => static fn (array $m): string => rtrim(rtrim(number_format(self::number($m[1]) * $factor, 3, '.', ''), '0'), '.') . ' ' . $unit;
        $written = trim($written);
        // « .5 L »: un demi-litre.
        $written = preg_replace('/(?<![\d.,\p{L}])[.,](?=\d)/u', '0.', $written) ?? $written;
        foreach (['kg' => 'kilogrammes?|kilogramm|kilos?', 'g' => 'grammes?|gramm', 'cl' => 'centilitres?|zentiliter', 'ml' => 'millilitres?|milliliter', 'l' => 'litres?|liters?'] as $unit => $words) {
            $written = preg_replace('/(?<=\d)\s*(?:' . $words . ')(?!\p{L})/iu', ' ' . $unit, $written) ?? $written;
        }
        $written = preg_replace_callback('/' . $number . '\s?dl(?![\p{L}\d])/iu', $scaled(100.0, 'ml'), $written) ?? $written;
        $written = preg_replace_callback('/' . $number . '\s?mg(?![\p{L}\d])/iu', $scaled(0.001, 'g'), $written) ?? $written;
        // Milliers: « 1 500 g », « 2 500 g », « 12 000 ml », « 1,000 g ». Apres un autre chiffre que 1, des centaines
        // rondes seulement: « 4 125 g » est peut-etre un lot de quatre dont le signe manque.
        $written = preg_replace('/(?<![\d.,\/])(1[\s\x{00A0}\x{202F}]\d{3}|[1-9]\d{0,2}[\s\x{00A0}\x{202F}]\d00|[1-9]\d{0,2}[.,]\d{3})(?=\s?(?:gr|g|ml)(?!\p{L}))/iu', '<$1>', $written) ?? $written;
        $written = preg_replace_callback('/<([^>]*)>/u', static fn (array $m): string => preg_replace('/\D/u', '', $m[1]) ?? $m[1], $written) ?? $written;

        // « 1kg500 », « 3 kg 500 »: les grammes apres les kilos.
        return preg_replace('/(?<![\d.,])(\d{1,2})\s?kg\s?(\d{3})(?:\s?gr?)?(?![\d\p{L}])/iu', '$1.$2 kg', $written) ?? $written;
    }

    /**
     * Vrai quand une fiche ou un libelle ecrit deux totaux differents, en poids ou en volume: « 1 l (6 x 1 l) », « 500 g / 750 g ».
     * Une part du contenu (« dont 100 g gratuit », « 240 g égoutté ») n'est pas un total. Un poids et un volume ne se
     * comparent pas. Les arrondis sont admis (1 %).
     *
     * @param bool $pack vrai: seulement quand l'un des totaux est celui d'un lot (« 6 x 1 l »); deux tailles sans lot sur une
     *                   ligne de ticket sont peut-etre deux articles
     */
    private static function contradictory(string $written, bool $pack = false): bool
    {
        $text = mb_strtolower($written);
        if (self::withBonus($text) !== null) {
            return false;
        }
        $size = '(\d{1,6}(?:[.,]\d{1,3})?)\s?(kg|gr|g|cl|ml|l)(?![\p{L}])';
        $part = '(?:égoutt\p{L}*|abtropf\p{L}*|drained|gratuits?|offerts?|gratis)';
        $text = preg_replace(['/(?:dont|davon|incl\p{L}*\.?|including|' . $part . ')\s*:?\s*' . $size . '/u', '/(?<![\d.,])' . $size . '\s*' . $part . '/u'], ' ', $text) ?? $text;
        $totals = [];
        $packed = false;
        $keep = static function (float $count, string $each, string $unit) use (&$totals, &$packed): string {
            $packed = $packed || $count > 1;
            [$normalized, $factor] = self::UNITS[$unit];
            $base = CourseUnits::family($normalized) === 'mass' ? CourseProduct::UNIT_G : CourseProduct::UNIT_ML;
            $totals[$base][] = (float) CourseUnits::convert($count * self::number($each) * $factor, $normalized, $base);

            return ' ';
        };
        $text = preg_replace_callback('/(?<![\d.,])(\d{1,3})\s?[x×*]\s?' . $size . '/u', static fn (array $m): string => $keep((float) $m[1], $m[2], $m[3]), $text) ?? $text;
        $text = preg_replace_callback('/(?<![\d.,])' . $size . '\s?[x×*]\s?(\d{1,3})(?![\d.,\p{L}])/u', static fn (array $m): string => $keep((float) $m[3], $m[1], $m[2]), $text) ?? $text;
        preg_replace_callback('/(?<![\d.,])' . $size . '/u', static fn (array $m): string => $keep(1.0, $m[1], $m[2]), $text);
        foreach ($totals as $values) {
            if (($packed || !$pack) && max($values) - min($values) > 0.0101 * max($values)) {
                return true;
            }
        }

        return false;
    }

    /**
     * « 500G +50% 750G »: le contenu apres le supplement, quand le calcul le confirme (500 g et la moitie font 750 g).
     * Null sinon.
     *
     * @return array{quantity: float, unit: string, count: null}|null
     */
    private static function withBonus(string $label): ?array
    {
        $size = '(\d{1,4}(?:[.,]\d{1,3})?)\s?(kg|gr|g|cl|ml|l)(?![\p{L}])';
        if (preg_match('/(?<![\d.,\p{L}])' . $size . '\s?\+\s?(\d{1,3})\s?%[\s\p{L}=:(]{0,20}?(?<!\p{L})' . $size . '/u', $label, $m) !== 1) {
            return null;
        }
        [$before, $after] = [self::content(self::number($m[1]), $m[2]), self::content(self::number($m[4]), $m[5])];
        $expected = $before !== null && $after !== null ? CourseUnits::convert($before['quantity'] * (1 + (int) $m[3] / 100), $before['unit'], $after['unit']) : null;

        return $expected !== null && abs($expected - $after['quantity']) <= 0.01 * $after['quantity'] ? $after + ['count' => null] : null;
    }

    /**
     * Le contenu total d'un paquet de $count unites de cette taille, et ce nombre quand il depasse 1.
     *
     * @return array{quantity: float, unit: string, count: ?float}|null
     */
    private static function pack(float $count, float $size, string $unit): ?array
    {
        $content = self::content($count * $size, $unit);

        return $content !== null ? $content + ['count' => $count > 1 ? $count : null] : null;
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
