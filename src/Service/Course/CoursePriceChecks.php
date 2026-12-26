<?php

namespace App\Service\Course;

use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\User;

/**
 * Tout ce que « Prix à vérifier » montre, un article par ligne: son prix est tres loin de ceux de son type
 * (CoursePriceOutliers), ou il serait vendu ailleurs a un prix trop bas pour etre plausible
 * (CoursePriceAlerts::doubtful()). L'ecran, ses compteurs et la pastille du catalogue lisent la meme liste. « Ce prix
 * est juste » vaut pour les deux.
 */
final class CoursePriceChecks
{
    public function __construct(
        private readonly CourseCatalog $catalog,
        private readonly CoursePriceOutliers $outliers,
        private readonly CoursePriceAlerts $alerts,
    ) {
    }

    /**
     * @return list<array<string, mixed>> les lignes de CoursePriceOutliers::rows(), et « elsewhere »: les deux prix d'un ecart
     *                                    entre magasins, ou null; « reason » est alors vide si c'est la seule raison
     */
    public function rows(User $user): array
    {
        $entries = $this->catalog->build($user)['entries'];
        $rows = [];
        foreach ($this->outliers->rows($entries) as $row) {
            $rows[$row['article']['id']] ??= $row + ['elsewhere' => null];
        }
        $places = [];
        foreach ($entries as $entry) {
            foreach ($entry['articles'] as $article) {
                $places[$article['id']] = [$entry, $article];
            }
        }
        foreach ($this->alerts->doubtful($user) as $gap) {
            $id = $gap['product']->getPublicId();
            [$entry, $article] = $places[$id] ?? [null, null];
            if ($entry === null) {
                continue;
            }
            // Compare a l'unite, un prix vient d'un nombre d'unites; au kilo ou au litre, d'un poids ou d'un volume.
            $byUnit = $gap['measure']['unit'] === CourseProductGroup::COMPARE_UNIT;
            $source = static fn (array $price): ?string => $price[$byUnit ? 'countSource' : 'contentSource'] ?? null;
            $elsewhere = [
                'percent' => $gap['percent'],
                'prices' => array_map(static fn (array $price, float $value): array => [
                    'store' => $price['storeName'],
                    'reference' => $value,
                    'unit' => $gap['measure']['label'],
                    'sold' => $price['unitPrice'],
                    'soldUnit' => $price['unit'],
                    'content' => $byUnit ? self::count($price, $gap['measure']['label']) : self::content($price, $article),
                    'seen' => CoursePriceAlerts::seen($price),
                    'lineId' => $price['lineId'] ?? null,
                ], [$gap['home'], $gap['cheaper']], $gap['measure']['values']),
            ];
            if (isset($rows[$id])) {
                $rows[$id]['elsewhere'] = $elsewhere;
                continue;
            }
            // Ce qui se corrige ici: le contenu de l'article, s'il sert a l'un des deux prix; sinon la ligne du ticket.
            $ofArticle = array_values(array_filter([$gap['home'], $gap['cheaper']], static fn (array $price): bool => $price['unit'] === CourseProduct::UNIT_PIECE && in_array($source($price), ['article', 'assumed'], true)));
            $ofTicket = array_values(array_filter([$gap['cheaper'], $gap['home']], static fn (array $price): bool => ($price['lineId'] ?? null) !== null && in_array($source($price), ['line', 'label'], true)));
            $price = $ofArticle[0] ?? $ofTicket[0] ?? $gap['home'];
            $rows[$id] = [
                'entry' => $entry,
                'article' => $article,
                'price' => $price,
                'reason' => '',
                'fix' => $ofArticle !== [] ? 'article' : ($ofTicket !== [] ? 'ticket' : 'none'),
                'gap' => $gap['measure']['values'][0] / $gap['measure']['values'][1],
                'elsewhere' => $elsewhere,
            ];
        }
        $rows = array_values($rows);
        usort($rows, static fn (array $a, array $b): int => round($b['gap'], 4) <=> round($a['gap'], 4) ?: CourseOrder::compare($a['entry']['name'], $b['entry']['name']));

        return $rows;
    }

    /**
     * Le nombre d'unites qui a servi a ramener ce prix a l'unite, et d'ou il vient.
     *
     * @param array<string, mixed> $price
     */
    private static function count(array $price, string $label): string
    {
        return 'nombre d\'unités utilisé : ' . CoursePackPrices::size($price, $label) . match ($price['countSource'] ?? null) {
            'line' => ', propre à cet achat',
            'label' => ', lu sur le ticket',
            'article' => ', celui de l\'article',
            'assumed' => ', faute de nombre connu',
            default => ', donné avec ce prix',
        };
    }

    /**
     * Le contenu qui a servi a ramener ce prix au kilo ou au litre, et d'ou il vient.
     *
     * @param array<string, mixed> $price
     * @param array<string, mixed> $article
     */
    private static function content(array $price, array $article): string
    {
        if ($price['unit'] !== CourseProduct::UNIT_PIECE) {
            return 'vendu ' . (CourseUnits::family($price['unit']) === 'volume' ? 'au litre' : 'au poids');
        }
        if ($price['content'] === null) {
            return 'contenu inconnu';
        }

        return 'contenu utilisé : ' . CourseUnits::content($price['content']['quantity'], $price['content']['unit']) . match ($price['contentSource'] ?? null) {
            'line' => ', propre à cet achat',
            'label' => ', lu sur le ticket',
            'article' => ', celui de l\'article',
            default => ', donné avec ce prix',
        };
    }
}
