<?php

namespace App\Service\Course;

use App\Entity\CourseProduct;

/**
 * Les regles des « Rapprochements proposés », sans base ni chiffrement, pour etre les memes partout:
 *  - withdrawal(): une paire que les regles en vigueur excluent (elle est retiree d'office, et n'est jamais proposee);
 *  - contents(): ce que valent, l'un par rapport a l'autre, les contenus de paquet des deux fiches.
 */
final class CourseSuggestionRules
{
    public const WITHDRAW_ARCHIVED = 'archived';
    public const WITHDRAW_BRAND = 'brand';
    public const WITHDRAW_PRECISION = 'precision';

    /** Les deux contenus sont connus et sont les memes. */
    public const CONTENT_SAME = 'same';
    /** Aucune des deux fiches n'a de contenu. */
    public const CONTENT_UNKNOWN = 'unknown';
    /** Une seule des deux fiches a un contenu. */
    public const CONTENT_MISSING = 'missing';
    /** Les deux contenus ne se comparent pas: un poids et un volume, un poids et un nombre de pieces. */
    public const CONTENT_INCOHERENT = 'incoherent';
    /** Deux contenus connus, comparables et differents: deux formats. */
    public const CONTENT_DIFFERENT = 'different';

    /**
     * Pourquoi cette paire n'a pas a etre proposee, ou null quand elle peut l'etre:
     *  - une des deux fiches est archivee;
     *  - les deux marques sont donnees et differentes;
     *  - les deux precisions sont donnees et differentes (deux gouts, deux parfums, deux tailles).
     * Deux fiches en service qui portent le meme code-barres restent proposees quoi qu'il en soit.
     * Deux contenus connus et differents ne retirent rien: la paire reste, signalee a l'ecran.
     *
     * @param array{brand?: ?string, precision?: ?string, barcode?: ?string, archived?: bool} $a
     * @param array{brand?: ?string, precision?: ?string, barcode?: ?string, archived?: bool} $b
     */
    public static function withdrawal(array $a, array $b): ?string
    {
        if (($a['archived'] ?? false) || ($b['archived'] ?? false)) {
            return self::WITHDRAW_ARCHIVED;
        }
        // Deux ecritures du meme code (avec ou sans zeros devant) designent le meme article.
        [$codeA, $codeB] = [ltrim(trim((string) ($a['barcode'] ?? '')), '0'), ltrim(trim((string) ($b['barcode'] ?? '')), '0')];
        if ($codeA !== '' && $codeA === $codeB) {
            return null;
        }
        foreach ([self::WITHDRAW_BRAND => 'brand', self::WITHDRAW_PRECISION => 'precision'] as $reason => $field) {
            [$one, $two] = [CourseProductOrganizer::key((string) ($a[$field] ?? '')), CourseProductOrganizer::key((string) ($b[$field] ?? ''))];
            if ($one !== '' && $two !== '' && $one !== $two) {
                return $reason;
            }
        }

        return null;
    }

    /**
     * Le contenu du paquet d'un article, ramene a de quoi le comparer: poids en grammes ou volume en millilitres, et
     * nombre d'unites.
     *
     * Un ancien « lot de N » est un nombre d'unites.
     *
     * @return array{quantity: ?float, family: ?string, count: ?float}
     */
    public static function content(CourseProduct $product): array
    {
        $count = $product->getUnitCount() !== null && $product->getUnitCount() > 0 ? (float) $product->getUnitCount() : null;
        $quantity = $product->getPackageQuantity() !== null && $product->getPackageQuantity() > 0 ? (float) $product->getPackageQuantity() : null;
        $unit = $product->getContentUnit();
        if ($quantity !== null && $unit === CourseProduct::UNIT_PIECE) {
            return ['quantity' => null, 'family' => null, 'count' => $count ?? $quantity];
        }
        $family = $unit !== null ? CourseUnits::family($unit) : null;
        if ($quantity === null || $family === null) {
            return ['quantity' => null, 'family' => null, 'count' => $count];
        }

        return ['quantity' => CourseUnits::convert($quantity, (string) $unit, $family === 'mass' ? CourseProduct::UNIT_G : CourseProduct::UNIT_ML), 'family' => $family, 'count' => $count];
    }

    /**
     * Cle d'un contenu connu (« meme contenu de paquet »), ou null quand rien n'est connu.
     *
     * @param array{quantity: ?float, family: ?string, count: ?float} $content
     */
    public static function contentKey(array $content): ?string
    {
        if ($content['quantity'] === null && $content['count'] === null) {
            return null;
        }

        return sprintf('%s:%s:%s', $content['family'] ?? 'count', $content['quantity'] !== null ? (string) round($content['quantity']) : '', $content['count'] !== null ? rtrim(rtrim(number_format($content['count'], 3, '.', ''), '0'), '.') : '');
    }

    /**
     * @param array{quantity: ?float, family: ?string, count: ?float} $a
     * @param array{quantity: ?float, family: ?string, count: ?float} $b
     *
     * @return string une des constantes CONTENT_*
     */
    public static function contents(array $a, array $b): string
    {
        $knownA = $a['quantity'] !== null || $a['count'] !== null;
        $knownB = $b['quantity'] !== null || $b['count'] !== null;
        if (!$knownA && !$knownB) {
            return self::CONTENT_UNKNOWN;
        }
        if (!$knownA || !$knownB) {
            return self::CONTENT_MISSING;
        }
        // Un poids, un volume, ou un simple nombre de pieces: trois choses qui ne se comparent pas entre elles.
        $kindA = $a['quantity'] !== null ? $a['family'] : 'count';
        $kindB = $b['quantity'] !== null ? $b['family'] : 'count';
        if ($kindA !== $kindB) {
            return self::CONTENT_INCOHERENT;
        }
        if ($a['quantity'] !== null && $b['quantity'] !== null && abs($a['quantity'] - $b['quantity']) >= 0.5) {
            return self::CONTENT_DIFFERENT;
        }
        // Meme total: « 2 × 100 g » et « 200 g » ne different que si les deux nombres d'unites sont donnes.
        if ($a['count'] !== null && $b['count'] !== null && abs($a['count'] - $b['count']) >= 0.0005) {
            return self::CONTENT_DIFFERENT;
        }

        return self::CONTENT_SAME;
    }
}
