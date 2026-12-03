<?php

namespace App\Service\Course;

use App\Entity\CourseProduct;
use App\Entity\CourseShoppingList;
use App\Entity\CourseShoppingListItem;
use App\Entity\User;
use App\Repository\CourseSettingsRepository;
use App\Service\BankEncryptionService;

/**
 * Chiffre une liste de courses dans les magasins d'habitude: tout dans un seul magasin, ou en deux ou
 * trois magasins quand cela fait gagner assez (reglages: nombre de magasins au plus, gain minimal qui
 * justifie un magasin de plus). Pas d'itineraire: la repartition est un regroupement par magasin, pas
 * un trajet. Seuls les prix recents comptent: un prix plus vieux que le delai des reglages ne chiffre
 * rien, il est rendu a part pour etre verifie.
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
    /** Nombre de magasins au plus dans un parcours: au-dela, on ne fait plus ses courses, on fait une tournee. */
    public const MAX_ROUTE_STORES = 3;

    public function __construct(
        private readonly CourseCatalog $catalog,
        private readonly BankEncryptionService $encryption,
        private readonly CourseSettingsRepository $settings,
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
     *     routes: list<array<string, mixed>>,
     *     advised: int, maxStores: int, minGain: float,
     *     stale: list<array<string, mixed>>, unpriced: list<string>,
     *     count: int, checked: int
     * }
     */
    public function plan(User $user, CourseShoppingList $list): array
    {
        $catalog = $this->catalog->build($user);
        $usual = array_filter($catalog['stores'], static fn (array $store): bool => $store['usual']);
        $settings = $this->settings->forUser($user);

        $items = [];
        foreach ($list->getItems() as $item) {
            $entry = $this->entryOf($user, $item);
            $narrowed = $this->narrowing($item, $entry);
            $prices = [];
            $olds = [];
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
                    $row = [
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
                    // Un prix ancien ne chiffre rien: il est montre a part, « a verifier ».
                    if ($row['old']) {
                        $olds[$storeId] = $row;
                    } else {
                        $prices[$storeId] = $row;
                    }
                }
            }
            uasort($prices, static fn (array $a, array $b): int => $a['total'] <=> $b['total']);
            uasort($olds, static fn (array $a, array $b): int => $b['date'] <=> $a['date']);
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
                'familyId' => $entry['family'] ?? null,
                'prices' => $prices,
                'olds' => $olds,
                'best' => $prices !== [] ? array_key_first($prices) : null,
            ];
        }
        usort($items, static fn (array $a, array $b): int => [$a['family'] === 'Hors catalogue', $a['family'], mb_strtolower($a['name'])] <=> [$b['family'] === 'Hors catalogue', $b['family'], mb_strtolower($b['name'])]);

        // Ce qui n'entre dans aucun total: les articles dont tous les prix sont anciens, et ceux qui n'en ont aucun.
        $stale = [];
        $unpriced = [];
        foreach ($items as $item) {
            if ($item['prices'] !== []) {
                continue;
            }
            if ($item['olds'] === []) {
                $unpriced[] = $item['name'];
                continue;
            }
            $last = $item['olds'][array_key_first($item['olds'])];
            $stale[] = ['id' => $item['id'], 'name' => $item['name'], 'storeId' => $last['storeId'], 'store' => $usual[$last['storeId']]['name'], 'sold' => $last['sold'], 'sizePhrase' => $last['sizePhrase'], 'total' => $last['total'], 'date' => $last['date']];
        }

        // Lecture 1: tout dans un seul magasin.
        $single = [];
        foreach ($usual as $storeId => $store) {
            $row = ['store' => $store, 'storeId' => $storeId, 'total' => 0.0, 'covered' => 0, 'missing' => [], 'elsewhere' => [], 'old' => 0, 'borrowed' => 0];
            foreach ($items as $item) {
                if (isset($item['prices'][$storeId])) {
                    $row['total'] += $item['prices'][$storeId]['total'];
                    ++$row['covered'];
                    $row['borrowed'] += $item['prices'][$storeId]['borrowed'] !== null ? 1 : 0;
                } else {
                    $row['missing'][] = $item['name'];
                    $row['old'] += isset($item['olds'][$storeId]) ? 1 : 0;
                    if ($item['best'] !== null) {
                        $row['elsewhere'][] = ['name' => $item['name'], 'store' => $usual[$item['best']]['name']];
                    }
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

        $routes = $this->routes($items, $single, $usual);
        // Le parcours conseille: un magasin de plus seulement tant qu'il fait gagner le gain minimal, dans la limite des reglages.
        $advised = $routes === [] ? 0 : 1;
        while ($advised > 0 && $advised < min($settings->getRouteMaxStores(), count($routes)) && $routes[$advised]['gain'] >= $settings->getRouteMinGain()) {
            ++$advised;
        }

        return [
            'items' => $items,
            'single' => $single,
            'routes' => $routes,
            'advised' => $advised,
            'maxStores' => $settings->getRouteMaxStores(),
            'minGain' => $settings->getRouteMinGain(),
            'stale' => $stale,
            'unpriced' => $unpriced,
            'count' => count($items),
            'checked' => count(array_filter($items, static fn (array $item): bool => $item['checked'])),
        ];
    }

    /**
     * Les parcours en un, deux et trois magasins.
     *
     * Le parcours en un magasin est le magasin le plus complet, puis le moins cher. Les suivants se comparent
     * tous sur le meme panier, celui des articles chiffres dans ce premier magasin: un parcours en deux ou
     * trois magasins doit les couvrir tous, chacun de ses magasins doit y prendre au moins un article, et
     * c'est le moins cher sur ce panier qui est retenu. Son gain est l'ecart avec le parcours qui compte un
     * magasin de moins, sur ce meme panier. Les articles que le premier magasin ne chiffre pas, mais qu'un
     * magasin du parcours chiffre, y sont pris en plus: ils s'ajoutent au total, jamais au gain. Un parcours
     * qui ne fait rien gagner n'est pas rendu, ni ceux qui le suivraient.
     *
     * @param list<array<string, mixed>>      $items
     * @param list<array<string, mixed>>      $single
     * @param array<int, array<string, mixed>> $usual
     * @return list<array<string, mixed>>
     */
    private function routes(array $items, array $single, array $usual): array
    {
        if ($single === []) {
            return [];
        }
        $order = array_column($single, 'storeId');
        $base = $order[0];
        $basket = array_keys(array_filter($items, static fn (array $item): bool => isset($item['prices'][$base])));
        $routes = [$this->route($items, [$base], $basket, $usual)];
        for ($count = 2; $count <= min(self::MAX_ROUTE_STORES, count($order)); ++$count) {
            $previous = $routes[$count - 2];
            $best = null;
            foreach (self::subsets($order, $count) as $stores) {
                $route = $this->route($items, $stores, $basket, $usual);
                if ($route === null) {
                    continue;
                }
                if ($best === null || [$route['same'], -$route['extra']] < [$best['same'], -$best['extra']]) {
                    $best = $route;
                }
            }
            $gain = $best !== null ? round($previous['same'] - $best['same'], 2) : 0.0;
            if ($best === null || $gain < 0.01) {
                break;
            }
            $best['gain'] = $gain;
            $best['saving'] = round($routes[0]['same'] - $best['same'], 2);
            $routes[] = $best;
        }

        return $routes;
    }

    /**
     * Un parcours dans les magasins donnes: chaque article la ou il est le moins cher parmi eux (a prix egal,
     * le magasin le mieux classe). Null si un article du panier n'y a pas de prix, ou si un des magasins n'y
     * prend aucun article du panier.
     *
     * @param list<array<string, mixed>>       $items
     * @param list<int>                        $stores magasins, du mieux classe au moins bien
     * @param list<int>                        $basket positions, dans $items, des articles du panier de reference
     * @param array<int, array<string, mixed>> $usual
     * @return array<string, mixed>|null
     */
    private function route(array $items, array $stores, array $basket, array $usual): ?array
    {
        $rows = [];
        $assign = [];
        $same = 0.0;
        $extraTotal = 0.0;
        $extra = 0;
        $missing = [];
        $elsewhere = [];
        $used = [];
        $inBasket = array_flip($basket);
        foreach ($items as $position => $item) {
            $chosen = null;
            foreach ($stores as $storeId) {
                if (isset($item['prices'][$storeId]) && ($chosen === null || $item['prices'][$storeId]['total'] < $item['prices'][$chosen]['total'])) {
                    $chosen = $storeId;
                }
            }
            if ($chosen === null) {
                if (isset($inBasket[$position])) {
                    return null;
                }
                $missing[] = $item['name'];
                if ($item['best'] !== null) {
                    $elsewhere[] = ['name' => $item['name'], 'store' => $usual[$item['best']]['name']];
                }
                continue;
            }
            $total = $item['prices'][$chosen]['total'];
            if (isset($inBasket[$position])) {
                $same += $total;
                $used[$chosen] = true;
            } else {
                $extraTotal += $total;
                ++$extra;
            }
            $assign[$item['id']] = $chosen;
            $rows[$chosen] ??= ['store' => $usual[$chosen], 'storeId' => $chosen, 'total' => 0.0, 'items' => []];
            $rows[$chosen]['items'][] = $item['id'];
            $rows[$chosen]['total'] = round($rows[$chosen]['total'] + $total, 2);
        }
        if (count($used) < count($stores)) {
            return null;
        }
        usort($rows, static fn (array $a, array $b): int => $b['total'] <=> $a['total']);

        return [
            'count' => count($stores),
            'stores' => $rows,
            'assign' => $assign,
            'total' => round($same + $extraTotal, 2),
            'same' => round($same, 2),
            'extra' => $extra,
            'extraTotal' => round($extraTotal, 2),
            'missing' => $missing,
            'elsewhere' => $elsewhere,
            'gain' => null,
            'saving' => null,
        ];
    }

    /**
     * @param list<int> $values
     * @return iterable<list<int>> les parties de $values a $size elements, dans l'ordre de $values
     */
    private static function subsets(array $values, int $size, int $from = 0): iterable
    {
        if ($size === 0) {
            yield [];

            return;
        }
        for ($index = $from; $index <= count($values) - $size; ++$index) {
            foreach (self::subsets($values, $size - 1, $index + 1) as $rest) {
                yield [$values[$index], ...$rest];
            }
        }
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
                || ($price['comparable'] === $best['comparable'] && $price['old'] !== $best['old'] && !$price['old'])
                || ($price['comparable'] === $best['comparable'] && $price['old'] === $best['old'] && ($price['comparable'] ? $price['compare']['price'] < $best['compare']['price'] : $price['date'] > $best['date']))) {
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
