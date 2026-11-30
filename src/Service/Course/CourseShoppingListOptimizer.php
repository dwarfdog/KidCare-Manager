<?php

namespace App\Service\Course;

use App\Entity\CourseProduct;
use App\Entity\CourseShoppingList;
use App\Entity\CourseShoppingListItem;
use App\Entity\User;
use App\Service\BankEncryptionService;

/**
 * Calcule les deux scenarios "ou faire les courses moins cher" a partir du dernier prix connu dans
 * chaque magasin d'habitude (App\Service\Course\CourseProductPriceAnalyticsService::latestPricesByStore):
 * tout dans un seul magasin, ou chaque article la ou il est le moins cher. Pas d'itineraire: la
 * repartition est un regroupement par magasin, pas un trajet.
 *
 * Un prix n'est utilise que s'il se compare a l'article de la liste:
 *  - meme famille d'unite (piece et piece, kg et g, l et ml): calcul direct;
 *  - sinon par le prix au kilo ou au litre, quand la contenance est connue (deux pieces d'un paquet de
 *    500 g chiffrees a partir d'un prix au kilo);
 *  - sinon l'article est signale "non chiffre", jamais multiplie au hasard.
 * Un article libre (hors catalogue) n'a pas de prix: il est toujours "non chiffre".
 */
final class CourseShoppingListOptimizer
{
    /** @var array<int, array<string, array<string, mixed>>> */
    private array $prices = [];

    public function __construct(
        private readonly CourseProductPriceAnalyticsService $priceAnalytics,
        private readonly BankEncryptionService $encryption,
    ) {
    }

    /**
     * Un magasin par ligne, le plus complet d'abord, puis le moins cher.
     *
     * @return array{stores: array<int, array{store:\App\Entity\CourseStore, storeName:string, total:float, coveredCount:int, missingCount:int, missingItems:string[], items:array<int, array<string, mixed>>}>}
     */
    public function bestSingleStore(User $user, CourseShoppingList $list): array
    {
        $stores = [];
        foreach ($list->getItems() as $item) {
            foreach ($this->pricesFor($user, $item->getProduct()) as $storeKey => $entry) {
                $stores[$storeKey] ??= ['store' => $entry['store'], 'storeName' => $entry['storeName'], 'total' => 0.0, 'coveredCount' => 0, 'missingCount' => 0, 'missingItems' => [], 'items' => []];
            }
        }
        foreach ($list->getItems() as $item) {
            $prices = $this->pricesFor($user, $item->getProduct());
            foreach ($stores as $storeKey => $row) {
                $priced = isset($prices[$storeKey]) ? $this->priced($item, $prices[$storeKey]) : null;
                if ($priced === null) {
                    ++$stores[$storeKey]['missingCount'];
                    $stores[$storeKey]['missingItems'][] = $this->name($item);
                    continue;
                }
                $stores[$storeKey]['items'][] = $priced;
                $stores[$storeKey]['total'] = round($row['total'] + $priced['lineTotal'], 2);
                ++$stores[$storeKey]['coveredCount'];
            }
        }
        // Un magasin dont aucun prix n'est comparable n'a rien a proposer.
        $stores = array_filter($stores, static fn (array $row): bool => $row['coveredCount'] > 0);
        uasort($stores, static fn (array $a, array $b): int => $b['coveredCount'] <=> $a['coveredCount'] ?: $a['total'] <=> $b['total']);

        return ['stores' => array_values($stores)];
    }

    /**
     * @return array{groups: array<int, array{store:\App\Entity\CourseStore, storeName:string, items:array<int, array<string, mixed>>, subtotal:float}>, grandTotal:float, unknownItems:string[]}
     */
    public function multiStoreSplit(User $user, CourseShoppingList $list): array
    {
        $groups = [];
        $unknownItems = [];
        $grandTotal = 0.0;

        foreach ($list->getItems() as $item) {
            $best = null;
            $bestKey = null;
            foreach ($this->pricesFor($user, $item->getProduct()) as $storeKey => $entry) {
                $priced = $this->priced($item, $entry);
                if ($priced !== null && ($best === null || $priced['lineTotal'] < $best['lineTotal'])) {
                    $best = $priced;
                    $bestKey = $storeKey;
                }
            }
            if ($best === null || $bestKey === null) {
                $unknownItems[] = $this->name($item);
                continue;
            }
            $entry = $this->pricesFor($user, $item->getProduct())[$bestKey];
            $groups[$bestKey] ??= ['store' => $entry['store'], 'storeName' => $entry['storeName'], 'items' => [], 'subtotal' => 0.0];
            $groups[$bestKey]['items'][] = $best;
            $groups[$bestKey]['subtotal'] = round($groups[$bestKey]['subtotal'] + $best['lineTotal'], 2);
            $grandTotal += $best['lineTotal'];
        }

        return ['groups' => array_values($groups), 'grandTotal' => round($grandTotal, 2), 'unknownItems' => $unknownItems];
    }

    public function name(CourseShoppingListItem $item): string
    {
        $product = $item->getProduct();
        if ($product !== null) {
            return $this->encryption->decrypt($product->getEncryptedName());
        }

        return $item->getEncryptedLabel() !== null ? $this->encryption->decrypt($item->getEncryptedLabel()) : '';
    }

    /**
     * Cout d'un article dans un magasin, ou null si le prix connu ne se compare pas a l'article.
     *
     * @param array<string, mixed> $entry prix du magasin (voir latestPricesByStore)
     *
     * @return array<string, mixed>|null
     */
    private function priced(CourseShoppingListItem $item, array $entry): ?array
    {
        $product = $item->getProduct();
        if ($product === null) {
            return null;
        }
        $quantity = $item->getDesiredQuantity();
        $unit = $item->getUnit();
        $productContent = $this->priceAnalytics->productContent($product);
        $basis = 'unit';
        $lineTotal = null;

        $direct = CourseUnits::convert($quantity, $unit, $entry['unit']);
        // Paquet d'une autre taille dans ce magasin: le prix a la piece ne se compare pas tel quel.
        $otherSize = $unit === CourseProduct::UNIT_PIECE && $productContent !== null && $entry['content'] !== null
            && CourseUnits::convert($entry['content']['quantity'], $entry['content']['unit'], $productContent['unit']) !== null
            && abs((float) CourseUnits::convert($entry['content']['quantity'], $entry['content']['unit'], $productContent['unit']) - $productContent['quantity']) > 0.0005;
        if ($direct !== null && !$otherSize) {
            $lineTotal = $entry['unitPrice'] * $direct;
        } elseif ($entry['referencePrice'] !== null && $entry['referenceUnit'] !== null) {
            // Par le prix au kilo ou au litre.
            $inReference = $unit === CourseProduct::UNIT_PIECE
                ? ($productContent !== null && ($perPiece = CourseUnits::convert($productContent['quantity'], $productContent['unit'], $entry['referenceUnit'])) !== null ? $quantity * $perPiece : null)
                : CourseUnits::convert($quantity, $unit, $entry['referenceUnit']);
            if ($inReference !== null) {
                $lineTotal = $entry['referencePrice'] * $inReference;
                $basis = 'reference';
            }
        }
        if ($lineTotal === null) {
            return null;
        }

        return [
            'label' => $this->name($item),
            'quantity' => $quantity,
            'unit' => $unit,
            'unitPrice' => $basis === 'reference' ? $entry['referencePrice'] : $entry['unitPrice'],
            'priceUnit' => $basis === 'reference' ? $entry['referenceUnit'] : $entry['unit'],
            'basis' => $basis,
            'lineTotal' => round($lineTotal, 2),
            'date' => $entry['date'],
            'old' => $entry['old'],
            'source' => $entry['source'],
            'offerUntil' => $entry['offerUntil'],
            'promoUnitPrice' => $entry['promoUnitPrice'],
        ];
    }

    /** @return array<string, array<string, mixed>> prix par magasin d'habitude */
    private function pricesFor(User $user, ?CourseProduct $product): array
    {
        if ($product === null) {
            return [];
        }

        return $this->prices[spl_object_id($product)] ??= $this->priceAnalytics->latestPricesByStore($user, $product, true);
    }
}
