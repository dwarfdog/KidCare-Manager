<?php

namespace App\Service\Course;

use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\CourseShoppingList;
use App\Entity\CourseShoppingListItem;
use App\Entity\User;
use App\Repository\CourseSettingsRepository;
use App\Service\BankEncryptionService;

/**
 * Chiffre une liste de courses dans les magasins d'habitude: tout dans un seul magasin, ou en deux ou trois magasins
 * quand cela fait gagner assez (reglages: nombre de magasins au plus, gain minimal qui justifie un magasin de plus).
 *
 * Pas d'itineraire: la repartition est un regroupement par magasin, pas un trajet. Seuls les prix recents comptent: un
 * prix plus vieux que le delai des reglages ne chiffre rien, il est rendu a part pour etre verifie.
 *
 * Une ligne de la liste designe un type de produit (App\Entity\CourseProductGroup): dans chaque magasin, c'est son
 * article le moins cher dans l'unite de comparaison qui est retenu, sauf si la ligne est restreinte a un article ou a
 * une marque. Regles de chiffrage:
 *  - quantite en pieces et article vendu a la piece: quantite x prix de la piece;
 *  - quantite en poids ou en volume, article vendu au poids ou au volume: en proportion;
 *  - quantite en poids ou en volume, article vendu en paquets: en paquets entiers, arrondis au-dessus (300 g voulus,
 *    paquets de 200 g: deux paquets comptes);
 *  - quantite en pieces pour un article vendu au poids: non chiffre, aucune conversion n'etant possible.
 * Quand un magasin n'a pas de prix pour un article, ou n'en a qu'un trop ancien, mais qu'un autre magasin
 * de la meme enseigne en a un, ce prix est repris et signale (« prix vu chez ... »); un prix d'ici, meme ancien,
 * ne cede qu'a un prix recent. Un article libre (hors catalogue) n'est jamais chiffre.
 */
final class CourseShoppingListOptimizer
{
    /** Nombre de magasins au plus dans un parcours. */
    public const MAX_ROUTE_STORES = 3;
    /** Une unite de chaque sorte: d'une sorte a l'autre, un prix peut cesser de chiffrer la quantite. */
    private const UNIT_KINDS = ['piece' => CourseProduct::UNIT_PIECE, 'mass' => CourseProduct::UNIT_G, 'volume' => CourseProduct::UNIT_ML];

    public function __construct(
        private readonly CourseCatalog $catalog,
        private readonly BankEncryptionService $encryption,
        private readonly CourseSettingsRepository $settings,
        private readonly CourseTypeSuccession $succession,
    ) {
    }

    /** Nom affiche d'une ligne: le type de produit, l'article sans type, ou le texte libre. */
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

        // Unites demandees pour chaque produit encore a prendre.
        $units = [];
        $same = static fn (CourseShoppingListItem $item): string => $item->getGroup()?->getId() . '|' . $item->getProduct()?->getId();
        foreach ($list->getItems() as $item) {
            if (!$item->isChecked() && $same($item) !== '|') {
                $units[$same($item)][$item->getUnit()] = true;
            }
        }
        $items = [];
        foreach ($list->getItems() as $item) {
            $entry = $this->entryOf($user, $item);
            $narrowed = $this->narrowing($item, $entry);
            [$prices, $olds, $uncosted, $byUnit] = $this->pricesOf($catalog, $usual, $item, $entry, $narrowed);
            $detail = '';
            if ($item->getProduct() !== null && $entry !== null && $entry['named']) {
                foreach ($entry['articles'] as $article) {
                    if ($article['product'] === $item->getProduct()) {
                        $detail = $this->articleLabel($article, true);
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
                'split' => $entry === null && $item->getGroup() !== null ? $this->succession->choices($user, $item->getGroup()) : [],
                'otherUnit' => !$item->isChecked() && count($units[$same($item)] ?? []) > 1,
                'quantity' => $item->getDesiredQuantity(),
                'unit' => $item->getUnit(),
                'quantityText' => CourseUnits::quantity($item->getDesiredQuantity(), $item->getUnit()),
                'checked' => $item->isChecked(),
                'image' => $entry['image'] ?? null,
                'family' => $entry['familyName'] ?? 'Hors catalogue',
                'familyId' => $entry['family'] ?? null,
                'prices' => $prices,
                'olds' => $olds,
                'uncosted' => $uncosted,
                'byUnit' => $byUnit,
                'best' => $prices !== [] ? array_key_first($prices) : null,
            ];
        }
        // Les familles dans l'ordre de tous les ecrans; ce qui n'en a pas, puis ce qui n'est pas au catalogue, a la
        // fin.
        $last = ['Sans famille' => 1, 'Hors catalogue' => 2];
        usort($items, fn (array $a, array $b): int => ($last[$a['family']] ?? 0) <=> ($last[$b['family']] ?? 0) ?: CourseOrder::compare($a['family'], $b['family']) ?: CourseOrder::compare($a['name'], $b['name']));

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
                $row['total'] = CourseUnits::cents($row['total']);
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
        // Le parcours conseille: un magasin de plus seulement tant qu'il fait gagner le gain minimal, dans la limite
        // des reglages.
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
            $gain = $best !== null ? CourseUnits::cents($previous['same'] - $best['same']) : 0.0;
            if ($best === null || $gain < 0.01) {
                break;
            }
            $best['gain'] = $gain;
            $best['saving'] = CourseUnits::cents($routes[0]['same'] - $best['same']);
            $routes[] = $best;
        }

        return $routes;
    }

    /**
     * Un parcours dans les magasins donnes: chaque article la ou il est le moins cher parmi eux (a prix egal, le
     * magasin le mieux classe).
     *
     * Null si un article du panier n'y a pas de prix, ou si un des magasins n'y prend aucun article du panier.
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
            $rows[$chosen]['total'] = CourseUnits::cents($rows[$chosen]['total'] + $total);
        }
        if (count($used) < count($stores)) {
            return null;
        }
        usort($rows, static fn (array $a, array $b): int => $b['total'] <=> $a['total']);

        return [
            'count' => count($stores),
            'stores' => $rows,
            'assign' => $assign,
            'total' => CourseUnits::cents($same + $extraTotal),
            'same' => CourseUnits::cents($same),
            'extra' => $extra,
            'extraTotal' => CourseUnits::cents($extraTotal),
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
     * Les prix d'une ligne dans chaque magasin d'habitude: ceux qui la chiffrent (le moins cher d'abord), les prix
     * anciens (montres « à vérifier », jamais comptes) et ceux qui ne chiffrent pas la quantite voulue.
     *
     * « byUnit »: le prix que la ligne prendrait dans une autre sorte d'unite (UNIT_KINDS), la ou ce n'est pas le meme. Un
     * prix ancien laisse la place a celui d'un magasin de la meme enseigne seulement si celui-ci chiffre la quantite: le
     * choix depend donc de l'unite, et l'appareil doit pouvoir la changer sans reseau (assets/alpine/shop/pricing.js).
     *
     * @param array<string, mixed>           $catalog
     * @param array<int, array<string, mixed>> $usual
     * @param array<string, mixed>|null      $entry
     * @param list<string>|null              $narrowed
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>, 2: array<int, array<string, mixed>>, 3: array<int, array<string, array<string, mixed>>>}
     */
    private function pricesOf(array $catalog, array $usual, CourseShoppingListItem $item, ?array $entry, ?array $narrowed): array
    {
        $prices = [];
        $olds = [];
        $uncosted = [];
        $byUnit = [];
        if ($entry !== null) {
            foreach ($usual as $storeId => $store) {
                $own = $this->storePrice($entry, $narrowed, $storeId);
                // Aucun prix ici, ou seulement un prix trop ancien: ceux des autres magasins de la meme enseigne.
                $others = [];
                foreach ($own === null || $own['old'] ? $catalog['stores'] : [] as $otherId => $other) {
                    $candidate = $otherId !== $storeId && $other['chainKey'] === $store['chainKey'] ? $this->storePrice($entry, $narrowed, $otherId) : null;
                    if ($candidate !== null) {
                        $others[] = [$candidate, $other['name']];
                    }
                }
                [$price, $borrowed] = $this->chosen($item, $own, $others);
                if ($price === null) {
                    continue;
                }
                $row = $this->priced($item, $storeId, $price, $borrowed, $entry, $catalog);
                foreach ($own !== null && $others !== [] ? self::UNIT_KINDS : [] as $kind => $unit) {
                    $line = (new CourseShoppingListItem())->setDesiredQuantity(1)->setUnit($unit);
                    $choice = $this->chosen($line, $own, $others);
                    if ($kind !== (CourseUnits::family($item->getUnit()) ?? $item->getUnit()) && $choice !== [$price, $borrowed]) {
                        $byUnit[$storeId][$kind] = $this->priced($line, $storeId, $choice[0], $choice[1], $entry, $catalog);
                    }
                }
                if ($row['total'] === null) {
                    $uncosted[$storeId] = $row;
                } elseif ($row['old']) {
                    // Un prix ancien ne chiffre rien: il est montre a part, « à vérifier ».
                    $olds[$storeId] = $row;
                } else {
                    $prices[$storeId] = $row;
                }
            }
        }
        uasort($prices, static fn (array $a, array $b): int => $a['total'] <=> $b['total']);
        uasort($olds, static fn (array $a, array $b): int => $b['date'] <=> $a['date']);

        return [$prices, $olds, $uncosted, $byUnit];
    }

    /**
     * Le prix retenu dans un magasin, et le nom du magasin de la meme enseigne d'ou il vient (null: d'ici). Le plus recent
     * des autres; quand un prix ancien est connu ici, seulement un prix recent qui chiffre la quantite voulue.
     *
     * @param array<string, mixed>|null                    $own
     * @param list<array{0: array<string, mixed>, 1: string}> $others
     *
     * @return array{0: array<string, mixed>|null, 1: ?string}
     */
    private function chosen(CourseShoppingListItem $item, ?array $own, array $others): array
    {
        $price = $own;
        $borrowed = null;
        foreach ($others as [$candidate, $name]) {
            if ($own !== null && ($candidate['old'] || $this->cost($item, $candidate) === null)) {
                continue;
            }
            if ($borrowed === null || [!$candidate['old'], $candidate['date']] > [!$price['old'], $price['date']]) {
                $price = $candidate;
                $borrowed = $name;
            }
        }

        return [$price, $borrowed];
    }

    /**
     * Un prix pour la quantite de la ligne. Total null: prix connu, mais qui ne chiffre pas la quantite voulue; il est
     * montre avec sa raison, jamais compte.
     *
     * @param array<string, mixed> $price
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $catalog
     * @return array<string, mixed>
     */
    private function priced(CourseShoppingListItem $item, int $storeId, array $price, ?string $borrowed, array $entry, array $catalog): array
    {
        $total = $this->cost($item, $price);
        $row = ['storeId' => $storeId, 'total' => $total, 'borrowed' => $borrowed] + $this->describe($price, $entry, $catalog);
        if ($total === null) {
            $row['reason'] = $price['unit'] !== CourseProduct::UNIT_PIECE
                ? 'Quantité en pièces, article vendu au ' . (CourseUnits::family($price['unit']) === 'volume' ? 'volume' : 'poids') . ' : ligne non chiffrée'
                : ($price['content'] === null ? 'Contenu de l\'article à compléter : ligne non chiffrée pour cette quantité' : 'Quantité et contenu de l\'article dans deux unités différentes : ligne non chiffrée');
        }

        return $row;
    }

    /**
     * Tous les prix d'une ligne, ou d'une fiche du releve: ceux de son unite et ceux des autres sortes d'unite.
     *
     * @param array<string, mixed> $row ligne de plan(), ou fiche de book()
     *
     * @return list<array<string, mixed>>
     */
    public static function rowsOf(array $row): array
    {
        return [...$row['prices'], ...$row['olds'], ...$row['uncosted'], ...array_merge(...array_map('array_values', array_values($row['byUnit'])))];
    }

    /** Total de la ligne avec un article precis dans un magasin precis; null: pas de prix qui la chiffre. */
    public function articleTotal(User $user, CourseShoppingListItem $item, ?string $articleId, int $storeId): ?float
    {
        $catalog = $this->catalog->build($user);
        if ($articleId === null || !isset($catalog['stores'][$storeId])) {
            return null;
        }
        [$prices] = $this->pricesOf($catalog, [$storeId => $catalog['stores'][$storeId]], $item, $this->entryOf($user, $item), [$articleId]);

        return $prices[$storeId]['total'] ?? null;
    }

    /**
     * Releve des prix garde sur l'appareil pour chiffrer une ligne ajoutee sans reseau (assets/alpine/shop/offline.js):
     * pour chaque fiche du catalogue, les prix d'une unite (l'unite de la fiche) dans les magasins d'habitude, pour la
     * fiche entiere et pour chacun de ses articles quand elle en a plusieurs.
     *
     * Le meme calcul que plan(): l'ecran refait le total pour la quantite de la ligne. Une fiche sans aucun prix y est
     * aussi: une offre peut lui en donner un plus tard.
     *
     * @return array<string, array{unit: string, prices: array<int, array<string, mixed>>, olds: array<int, array<string, mixed>>, uncosted: array<int, array<string, mixed>>, articles: array<string, array{prices: array<int, array<string, mixed>>, olds: array<int, array<string, mixed>>, uncosted: array<int, array<string, mixed>>}>}>
     */
    public function book(User $user): array
    {
        $catalog = $this->catalog->build($user);
        $usual = array_filter($catalog['stores'], static fn (array $store): bool => $store['usual']);
        $book = [];
        foreach ($catalog['entries'] as $key => $entry) {
            $unit = in_array($entry['unit'], [CourseProduct::UNIT_KG, CourseProduct::UNIT_L], true) ? $entry['unit'] : CourseProduct::UNIT_PIECE;
            $line = (new CourseShoppingListItem())->setDesiredQuantity(1)->setUnit($unit);
            [$prices, $olds, $uncosted, $byUnit] = $this->pricesOf($catalog, $usual, $line, $entry, null);
            $articles = [];
            if (count($entry['articles']) > 1) {
                foreach ($entry['articles'] as $article) {
                    [$own, $ownOlds, $ownUncosted, $ownByUnit] = $this->pricesOf($catalog, $usual, $line, $entry, [$article['id']]);
                    $articles[$article['id']] = ['prices' => $own, 'olds' => $ownOlds, 'uncosted' => $ownUncosted, 'byUnit' => $ownByUnit];
                }
            }
            $book[(string) $key] = ['unit' => $unit, 'prices' => $prices, 'olds' => $olds, 'uncosted' => $uncosted, 'byUnit' => $byUnit, 'articles' => $articles];
        }

        return $book;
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
        $rivals = 0;
        foreach ($entry['articles'] as $article) {
            $price = in_array($article['id'], $narrowed, true) ? ($article['prices'][$storeId] ?? null) : null;
            if ($price === null) {
                continue;
            }
            $price['comparable'] = $price['compare'] !== null && $price['compare']['unit'] === $entry['unit'];
            $rivals += $price['comparable'] ? 1 : 0;
            if ($best === null
                || ($price['comparable'] && !$best['comparable'])
                || ($price['comparable'] === $best['comparable'] && $price['old'] !== $best['old'] && !$price['old'])
                || ($price['comparable'] === $best['comparable'] && $price['old'] === $best['old'] && ($price['comparable'] ? $price['compare']['price'] < $best['compare']['price'] : $price['date'] > $best['date']))) {
                $best = $price;
            }
        }

        // « Le moins cher » se dit a partir de deux prix comparables, comme dans CourseCatalog::build().
        return $best !== null ? ['cheapest' => $best['comparable'] && $rivals > 1] + $best : null;
    }

    /**
     * Ce qui se dit d'un prix de la liste: le prix de l'article tel qu'il est vendu (« sold »), le meme ramene
     * a l'unite de mesure (« unitText », ou « unitNote »: pourquoi il ne l'est pas), l'article concerne, et ce
     * qu'il faut savoir du prix (ancien, promotion, source).
     *
     * @param array<string, mixed> $price
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $catalog
     * @return array<string, mixed>
     */
    private function describe(array $price, array $entry, array $catalog): array
    {
        $row = $this->catalog->priceRow($price, $entry, $catalog);
        [$unitText, $unitNote] = $this->measurePrice($price, $entry, (bool) $row['comparable'], $row['size']);
        $until = $row['until'] !== null ? ' jusqu\'au ' . $row['until']->format('d/m/Y') : '';
        $promo = null;
        if ($row['source'] === CoursePriceObservation::SOURCE_OFFER) {
            $promo = 'Promotion' . $until;
        } elseif ($price['discounted'] ?? false) {
            $promo = 'Promotion vue sur le web';
        } elseif ($row['promoText'] !== null) {
            // Le prix compte reste le prix normal: la remise du dernier ticket peut ne plus avoir cours.
            $promo = 'Prix normal, hors promotion : payé ' . $row['promoText'] . ' le ' . $row['date']->format('d/m/Y');
        }

        return [
            'text' => $row['text'],
            'sold' => $row['sold'],
            'size' => $row['size'],
            'sizePhrase' => $row['sizePhrase'],
            'article' => $row['article'] !== null ? $this->articleLabel($row['article'], $entry['named'], $row['size']) : $row['articleText'],
            'articleId' => $row['article']['id'] ?? null,
            'comparable' => (bool) $row['comparable'],
            // Le moins cher d'au moins deux articles aux prix comparables dans ce magasin.
            'cheapest' => (bool) $row['cheapest'],
            'unitText' => $unitText,
            'unitNote' => $unitNote,
            'weighed' => $price['unit'] !== CourseProduct::UNIT_PIECE,
            // Consigne d'un paquet de cet article, dite a cote du prix: jamais dans un total ni dans le choix du moins
            // cher.
            'deposit' => $price['unit'] === CourseProduct::UNIT_PIECE && $row['article'] !== null && (float) $row['article']['product']->getDepositAmount() > 0 ? $row['article']['product']->getDepositAmount() : null,
            'promo' => $promo,
            'date' => $row['date'],
            'old' => $row['old'],
            'source' => $row['source'],
            // Dernier jour d'une offre: ce que le prix devient ensuite est joint a la copie de l'appareil
            // (CourseOfferEnds).
            'until' => $row['until'],
            // De quoi recalculer le total d'une ligne sans reseau (assets/alpine/shop/pricing.js).
            'unitPrice' => $price['unitPrice'],
            'priceUnit' => $price['unit'],
            'content' => $price['content'],
        ];
    }

    /**
     * Nom d'un article dans la liste, « Marque · précision · contenu », pour la ligne comme pour ses prix. $size: le
     * contenu du prix montre, quand le ticket en donne un autre que la fiche.
     *
     * @param array<string, mixed> $article article d'une fiche de CourseCatalog::build()
     */
    private function articleLabel(array $article, bool $named, string $size = ''): string
    {
        // Sans marque ni precision, son libelle; un article sans type de produit le porte deja en titre de ligne.
        return CourseUnits::article($article['brand'], $article['precision'], $size !== '' ? $size : $article['contentText'], $named ? $article['name'] : '');
    }

    /**
     * Prix ramene a l'unite de mesure, et ce qu'il faut en dire.
     *
     * Un prix « à la pièce » faute de contenu n'est pas un prix ramene: il repeterait le prix de l'article.
     *
     * @param array<string, mixed> $price
     * @param array<string, mixed> $entry
     * @return array{0: ?string, 1: ?string} le prix ecrit (« 4,20 € / kg ») ou null, et la remarque ou null
     */
    private function measurePrice(array $price, array $entry, bool $comparable, string $size): array
    {
        $compare = $price['compare'];
        if ($compare !== null && ($compare['exact'] || CourseUnits::family($compare['unit']) !== null)) {
            return [CourseUnits::price($compare['price'], $compare['label']), $comparable ? null : 'Prix non comparé : les autres articles de ce type se comparent ' . CourseUnits::per($entry['unitLabel'])];
        }
        // L'unite de la fiche ne convient pas a ce prix: au kilo ou au litre s'il s'y prete, sinon a l'unite comptee.
        $reference = CourseUnits::reference($price['unitPrice'], $price['unit'], $price['content']);
        if ($reference !== null) {
            return [CourseUnits::price($reference['price'], CourseUnits::label($reference['unit'])), 'Prix non comparé : les autres articles de ce type se comparent ' . CourseUnits::per($entry['unitLabel'])];
        }
        $counted = $price['count'] ?? ($price['content'] !== null && $price['content']['unit'] === CourseProduct::UNIT_PIECE ? $price['content']['quantity'] : null);
        if (!$entry['unitChosen'] && $counted !== null && $counted > 0) {
            return [CourseUnits::price(round($price['unitPrice'] / $counted, 4), CourseUnits::countLabel($entry['compareLabel'])), null];
        }

        return [null, sprintf('Prix %s inconnu : %s', $entry['unitChosen'] ? '/ ' . $entry['unitLabel'] : 'au kilo, au litre ou à l\'unité', $size !== '' ? 'le contenu connu est « ' . $size . ' »' : 'contenu de l\'article à compléter')];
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
            return CourseUnits::cents($price['unitPrice'] * $direct);
        }
        // Quantite en poids ou en volume, article vendu en paquets: seuls des paquets entiers s'achetent. Meme calcul
        // sans reseau dans assets/alpine/shop/pricing.js (packs).
        if ($unit !== CourseProduct::UNIT_PIECE && $price['unit'] === CourseProduct::UNIT_PIECE && $price['content'] !== null && $price['content']['quantity'] > 0) {
            $wanted = CourseUnits::convert($quantity, $unit, $price['content']['unit']);

            // L'arrondi a six decimales efface les restes de calcul: 0,3 kg en paquets de 100 g font 3 paquets, pas 4.
            return $wanted !== null ? CourseUnits::cents($price['unitPrice'] * max(1.0, ceil(round($wanted / $price['content']['quantity'], 6)))) : null;
        }

        return null;
    }
}
