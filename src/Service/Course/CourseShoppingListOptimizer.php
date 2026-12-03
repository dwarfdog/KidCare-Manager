<?php

namespace App\Service\Course;

use App\Entity\CourseProduct;
use App\Entity\CourseShoppingList;
use App\Entity\CourseShoppingListItem;
use App\Entity\User;
use App\Service\BankEncryptionService;

/**
 * Chiffre une liste de courses dans les magasins d'habitude, de deux facons: tout dans un seul magasin,
 * ou chaque article la ou il est le moins cher. Pas d'itineraire: la repartition est un regroupement
 * par magasin, pas un trajet.
 *
 * Une ligne de la liste designe un nom usuel (App\Entity\CourseProductGroup): dans chaque magasin,
 * c'est son article le moins cher dans l'unite de comparaison qui est retenu, sauf si la ligne est
 * restreinte a un article ou a une marque. Regles de chiffrage:
 *  - quantite en pieces et article vendu a la piece: quantite x prix de la piece;
 *  - quantite en poids ou en volume: par le prix au kilo ou au litre (un paquet de 500 g a 1,00 € vaut
 *    2,00 € le kilo), sans arrondir au paquet entier;
 *  - quantite en pieces pour un article vendu au poids: non chiffre, jamais multiplie au hasard.
 * Quand un magasin n'a pas de prix pour un article mais qu'un autre magasin de la meme enseigne en a
 * un, ce prix est repris et signale. Un article libre (hors catalogue) n'est jamais chiffre.
 */
final class CourseShoppingListOptimizer
{
    public function __construct(
        private readonly CourseCatalog $catalog,
        private readonly BankEncryptionService $encryption,
    ) {
    }

    /** Nom affiche d'une ligne: le nom usuel, l'article sans nom usuel, ou le texte libre. */
    public function name(CourseShoppingListItem $item): string
    {
        $group = $item->getGroup();
        if ($group !== null) {
            return $this->encryption->decrypt($group->getEncryptedName());
        }
        $product = $item->getProduct();
        if ($product !== null) {
            $productGroup = $product->getGroup();

            return $this->encryption->decrypt($productGroup !== null && !$productGroup->isArchived() ? $productGroup->getEncryptedName() : $product->getEncryptedName());
        }

        return $item->getEncryptedLabel() !== null ? $this->encryption->decrypt($item->getEncryptedLabel()) : '';
    }

    /**
     * @return array{
     *     items: list<array<string, mixed>>,
     *     single: list<array<string, mixed>>,
     *     split: array{stores: list<array<string, mixed>>, total: float, unpriced: list<string>, saving: ?float, against: ?string},
     *     count: int, checked: int
     * }
     */
    public function plan(User $user, CourseShoppingList $list): array
    {
        $catalog = $this->catalog->build($user);
        $usual = array_filter($catalog['stores'], static fn (array $store): bool => $store['usual']);

        $items = [];
        foreach ($list->getItems() as $item) {
            $entry = $this->entryOf($user, $item);
            $narrowed = $this->narrowing($item, $entry);
            $prices = [];
            if ($entry !== null) {
                foreach ($usual as $storeId => $store) {
                    $price = $this->storePrice($entry, $narrowed, $storeId);
                    $borrowed = null;
                    if ($price === null) {
                        // A defaut, le prix d'un autre magasin de la meme enseigne.
                        foreach ($catalog['stores'] as $otherId => $other) {
                            if ($otherId !== $storeId && $other['chainKey'] === $store['chainKey'] && ($candidate = $this->storePrice($entry, $narrowed, $otherId)) !== null && ($price === null || $candidate['date'] > $price['date'])) {
                                $price = $candidate;
                                $borrowed = $other['name'];
                            }
                        }
                    }
                    $total = $price !== null ? $this->cost($item, $price) : null;
                    if ($price === null || $total === null) {
                        continue;
                    }
                    $row = $this->catalog->priceRow($price, $entry, $catalog);
                    $prices[$storeId] = [
                        'storeId' => $storeId,
                        'total' => $total,
                        'text' => $row['text'],
                        'sold' => $row['sold'],
                        'size' => $row['size'],
                        'sizePhrase' => $row['sizePhrase'],
                        'article' => $row['articleText'],
                        'date' => $row['date'],
                        'old' => $row['old'],
                        'source' => $row['source'],
                        'borrowed' => $borrowed,
                    ];
                }
            }
            uasort($prices, static fn (array $a, array $b): int => $a['total'] <=> $b['total']);
            $detail = '';
            if ($item->getProduct() !== null && $entry !== null && $entry['named']) {
                foreach ($entry['articles'] as $article) {
                    if ($article['product'] === $item->getProduct()) {
                        $detail = trim(($article['brand'] ?? '') . ' ' . $article['contentText']) ?: $article['name'];
                    }
                }
            } elseif ($item->getEncryptedBrand() !== null) {
                $detail = $this->encryption->decrypt($item->getEncryptedBrand());
            }
            $items[] = [
                'item' => $item,
                'id' => $item->getPublicId(),
                'key' => $entry['key'] ?? null,
                'name' => $this->name($item),
                'detail' => $detail,
                'free' => $entry === null,
                'quantity' => $item->getDesiredQuantity(),
                'unit' => $item->getUnit(),
                'quantityText' => CourseUnits::quantity($item->getDesiredQuantity(), $item->getUnit()),
                'checked' => $item->isChecked(),
                'image' => $entry['image'] ?? null,
                'family' => $entry['familyName'] ?? 'Hors catalogue',
                'prices' => $prices,
                'best' => $prices !== [] ? array_key_first($prices) : null,
            ];
        }
        usort($items, static fn (array $a, array $b): int => [$a['family'] === 'Hors catalogue', $a['family'], mb_strtolower($a['name'])] <=> [$b['family'] === 'Hors catalogue', $b['family'], mb_strtolower($b['name'])]);

        // Lecture 1: tout dans un seul magasin.
        $single = [];
        foreach ($usual as $storeId => $store) {
            $row = ['store' => $store, 'storeId' => $storeId, 'total' => 0.0, 'covered' => 0, 'missing' => [], 'old' => 0, 'borrowed' => 0];
            foreach ($items as $item) {
                if (isset($item['prices'][$storeId])) {
                    $row['total'] += $item['prices'][$storeId]['total'];
                    ++$row['covered'];
                    $row['old'] += $item['prices'][$storeId]['old'] ? 1 : 0;
                    $row['borrowed'] += $item['prices'][$storeId]['borrowed'] !== null ? 1 : 0;
                } else {
                    $row['missing'][] = $item['name'];
                }
            }
            if ($row['covered'] > 0) {
                $row['total'] = round($row['total'], 2);
                $single[] = $row;
            }
        }
        usort($single, static fn (array $a, array $b): int => [$b['covered'], $a['total'], $a['borrowed']] <=> [$a['covered'], $b['total'], $b['borrowed']]);
        // Deux magasins de la meme enseigne au meme total (l'un reprend les prix de l'autre) ne font qu'une ligne.
        $seen = [];
        $single = array_values(array_filter($single, static function (array $row) use (&$seen): bool {
            $key = $row['store']['chainKey'] . '|' . $row['covered'] . '|' . number_format($row['total'], 2, '.', '');
            if (isset($seen[$key]) && $row['borrowed'] > 0) {
                return false;
            }

            return $seen[$key] = true;
        }));

        // Lecture 2: chaque article la ou il est le moins cher.
        $split = [];
        $unpriced = [];
        $splitTotal = 0.0;
        foreach ($items as $item) {
            if ($item['best'] === null) {
                $unpriced[] = $item['name'];
                continue;
            }
            $storeId = $item['best'];
            $split[$storeId] ??= ['store' => $usual[$storeId], 'storeId' => $storeId, 'total' => 0.0, 'items' => []];
            $split[$storeId]['items'][] = $item['id'];
            $split[$storeId]['total'] = round($split[$storeId]['total'] + $item['prices'][$storeId]['total'], 2);
            $splitTotal += $item['prices'][$storeId]['total'];
        }
        usort($split, static fn (array $a, array $b): int => $b['total'] <=> $a['total']);
        // L'economie ne se dit que face a un magasin qui a tous les articles chiffres: sinon on comparerait deux paniers differents.
        $priced = count($items) - count($unpriced);
        $reference = $single !== [] && $single[0]['covered'] === $priced ? $single[0] : null;

        return [
            'items' => $items,
            'single' => $single,
            'split' => [
                'stores' => $split,
                'total' => round($splitTotal, 2),
                'unpriced' => $unpriced,
                'saving' => $reference !== null && count($split) > 1 ? round($reference['total'] - $splitTotal, 2) : null,
                'against' => $reference['store']['name'] ?? null,
            ],
            'count' => count($items),
            'checked' => count(array_filter($items, static fn (array $item): bool => $item['checked'])),
        ];
    }

    /** @return array<string, mixed>|null fiche du catalogue de la ligne */
    private function entryOf(User $user, CourseShoppingListItem $item): ?array
    {
        if ($item->getGroup() !== null) {
            return $this->catalog->entry($user, 'g' . $item->getGroup()->getPublicId());
        }

        return $item->getProduct() !== null ? $this->catalog->entry($user, $this->catalog->keyOf($item->getProduct())) : null;
    }

    /**
     * Articles auxquels la ligne est restreinte (un article precis, ou une marque), ou null: tous.
     *
     * @param array<string, mixed>|null $entry
     * @return list<string>|null identifiants publics des articles admis
     */
    private function narrowing(CourseShoppingListItem $item, ?array $entry): ?array
    {
        if ($entry === null) {
            return null;
        }
        if ($item->getProduct() !== null) {
            return [$item->getProduct()->getPublicId()];
        }
        if ($item->getEncryptedBrand() === null) {
            return null;
        }
        $brand = CourseChains::fold($this->encryption->decrypt($item->getEncryptedBrand()));
        $ids = [];
        foreach ($entry['articles'] as $article) {
            if (CourseChains::fold((string) $article['brand']) === $brand) {
                $ids[] = $article['id'];
            }
        }

        return $ids;
    }

    /**
     * Prix retenu dans un magasin: le moins cher dans l'unite de comparaison parmi les articles admis.
     *
     * @param array<string, mixed> $entry
     * @param list<string>|null    $narrowed
     * @return array<string, mixed>|null
     */
    private function storePrice(array $entry, ?array $narrowed, int $storeId): ?array
    {
        if ($narrowed === null) {
            return $entry['byStore'][$storeId] ?? null;
        }
        $best = null;
        foreach ($entry['articles'] as $article) {
            $price = in_array($article['id'], $narrowed, true) ? ($article['prices'][$storeId] ?? null) : null;
            if ($price === null) {
                continue;
            }
            $price['comparable'] = $price['compare'] !== null && $price['compare']['unit'] === $entry['unit'];
            if ($best === null
                || ($price['comparable'] && !$best['comparable'])
                || ($price['comparable'] === $best['comparable'] && ($price['comparable'] ? $price['compare']['price'] < $best['compare']['price'] : $price['date'] > $best['date']))) {
                $best = $price;
            }
        }

        return $best;
    }

    /**
     * @param array<string, mixed> $price
     */
    private function cost(CourseShoppingListItem $item, array $price): ?float
    {
        $quantity = $item->getDesiredQuantity();
        $unit = $item->getUnit();
        $direct = CourseUnits::convert($quantity, $unit, $price['unit']);
        if ($direct !== null) {
            return round($price['unitPrice'] * $direct, 2);
        }
        // Quantite en poids ou en volume, article vendu a la piece: par sa contenance.
        if ($unit !== CourseProduct::UNIT_PIECE && $price['unit'] === CourseProduct::UNIT_PIECE && $price['content'] !== null && $price['content']['quantity'] > 0) {
            $wanted = CourseUnits::convert($quantity, $unit, $price['content']['unit']);

            return $wanted !== null ? round($price['unitPrice'] * $wanted / $price['content']['quantity'], 2) : null;
        }

        return null;
    }
}
