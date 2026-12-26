<?php

namespace App\Service\Course;

use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Repository\CoursePriceObservationRepository;
use App\Repository\CourseReceiptLineRepository;
use App\Repository\CourseSettingsRepository;
use App\Repository\CourseStoreRepository;
use App\Service\BankEncryptionService;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Prix d'un produit d'apres les tickets confirmes: evolution dans le temps, dernier prix par magasin.
 *
 * Agregation en PHP sur les lignes de ticket, sans table de resume.
 *
 * Regles de prix:
 *  - le prix suivi est le prix normal (avant remise); une remise lue sur le ticket est gardee a part et montree comme
 *    une promotion datee;
 *  - quand la contenance est connue (lue dans le libelle du ticket, sinon celle du produit), le prix est
 *    aussi ramene au kilo ou au litre: deux paquets de tailles differentes se comparent alors justement;
 *  - une offre saisie, valable aujourd'hui, remplace le prix du magasin le temps de sa validite;
 *  - un prix plus vieux que le reglage "prix ancien" reste utilise, mais il est signale.
 */
final class CourseProductPriceAnalyticsService implements ResetInterface
{
    /** @var array<string, int>|null rangs de couleur des enseignes, calcules une fois par requete */
    private ?array $slots = null;

    public function __construct(
        private readonly CourseReceiptLineRepository $lineRepository,
        private readonly CoursePriceBook $book,
        private readonly CoursePriceObservationRepository $observations,
        private readonly CourseSettingsRepository $settingsRepository,
        private readonly CourseStoreRepository $storeRepository,
        private readonly BankEncryptionService $encryption,
        private readonly CourseArticles $articles,
    ) {
    }

    /**
     * L'ouvrier de la file garde les services d'un travail a l'autre, mais pas les entites: rien de lu pendant un
     * travail ne sert au suivant.
     */
    public function reset(): void
    {
        $this->slots = null;
    }

    /**
     * Serie du prix normal a l'unite dans le temps, tous magasins confondus, et detail par achat.
     *
     * @return array{labels:string[], prices:array<int,?float>, rows:array<int,array<string,mixed>>, hasData:bool, referenceUnit:?string}
     */
    public function evolution(User $user, CourseProduct $product): array
    {
        $labels = [];
        $prices = [];
        $rows = [];
        $referenceUnit = null;
        foreach ($this->book->points($user, [$product]) as $point) {
            $labels[] = $point['date']->format('d/m/Y');
            $prices[] = $point['unitPrice'];
            $referenceUnit ??= $point['referenceUnit'];
            $rows[] = [
                'date' => $point['date']->format('d/m/Y'),
                'store' => $point['storeName'],
                'country' => $point['store']?->getCountry(),
                'label' => $point['label'],
                'unit' => $point['unit'],
                'unitPrice' => $point['unitPrice'],
                'paidUnitPrice' => $point['paidUnitPrice'],
                'discounted' => $point['discounted'],
                'referencePrice' => $point['referencePrice'],
                'referenceUnit' => $point['referenceUnit'],
                'quantity' => $point['quantity'],
                'lineTotal' => $point['lineTotal'],
                'paid' => $point['paid'],
            ];
        }

        return ['labels' => $labels, 'prices' => $prices, 'rows' => $rows, 'hasData' => $rows !== [], 'referenceUnit' => $referenceUnit];
    }

    /**
     * Dernier prix connu par magasin pour un produit, le moins cher d'abord, les prix anciens apres les recents: celui du releve des prix
     * (App\Service\Course\CoursePriceBook::latest()), toutes sources confondues.
     *
     * Une offre valable aujourd'hui passe devant le prix du ticket.
     *
     * @return array<string, array{store:CourseStore, storeName:string, unitPrice:float, unit:string, date:\DateTimeInterface, old:bool, source:string, offerUntil:?\DateTimeInterface, promoUnitPrice:?float, referencePrice:?float, referenceUnit:?string, content:?array{quantity:float, unit:string}, count:?float, url:?string, size:string, compared:?string, apart:bool, apartWhy:string}>
     */
    public function latestPricesByStore(User $user, CourseProduct $product): array
    {
        $oldBefore = (new \DateTimeImmutable('today'))->modify('-' . $this->settingsRepository->forUser($user)->getPriceMaxAgeDays() . ' days');

        // Le dernier prix de chaque magasin est celui du releve des prix: le meme que dans le catalogue et la liste.
        $latest = [];
        foreach ($this->book->latest($user, [$product])['products'][(int) $product->getId()] ?? [] as $price) {
            $store = $price['store'];
            if ($store->getArchivedAt() !== null) {
                continue;
            }
            $offer = $price['source'] === CoursePriceObservation::SOURCE_OFFER;
            $latest[$store->getPublicId()] = [
                'store' => $store,
                'storeName' => $price['storeName'],
                'unitPrice' => $price['unitPrice'],
                'unit' => $price['unit'],
                'date' => $price['date'],
                'old' => !$offer && $price['date'] < $oldBefore,
                'source' => $price['source'],
                'offerUntil' => $offer ? $price['until'] : null,
                'promoUnitPrice' => $price['promo'],
                'referencePrice' => $price['referencePrice'],
                'referenceUnit' => $price['referenceUnit'],
                'content' => $price['content'],
                'count' => $price['count'],
                'url' => $price['url'],
            ];
        }

        // Au kilo ou au litre quand tous les magasins le permettent (tailles de paquet differentes), sinon a l'unite.
        $byReference = $latest !== [] && count(array_unique(array_column($latest, 'referenceUnit'))) === 1 && count(array_filter($latest, static fn (array $entry): bool => $entry['referencePrice'] !== null)) === count($latest);
        $values = array_map(static fn (array $entry): ?float => $byReference ? $entry['referencePrice'] : $entry['unitPrice'], $latest);
        $brought = null;
        $latest = array_map(static fn (array $entry): array => CoursePackPrices::known($entry, $product), $latest);
        // Des paquets differents, dont un sans poids ni volume, ou compares a l'unite: la mesure qui en compare le plus.
        $byUnit = CoursePackPrices::byUnit($product);
        // Un prix au poids ou au volume et un prix a la piece ne se comparent pas non plus tels quels.
        $mixed = CoursePackPrices::mixed($latest) || (!$byReference && count(array_unique(array_column($latest, 'unit'))) > 1);
        if ($byUnit || $mixed) {
            // Au kilo ou au litre choisi pour le type: cette mesure d'abord, comme sur la fiche. A nombre de prix compares
            // egal, l'unite choisie passe devant.
            $wanted = ($product->getGroup() ?? $product)->getCompareUnit();
            $rank = static fn (?array $found): array => [$found !== null && $found['unit'] === $wanted && CourseUnits::family($found['unit']) !== null, count($found['values'] ?? []), $found !== null && $found['unit'] === $wanted];
            foreach ($latest as $anchor) {
                $found = CoursePackPrices::bring($latest, $anchor, $product);
                $brought = $found !== null && $rank($found) > $rank($brought) ? $found : $brought;
            }
            // Tous dans le meme paquet: une mesure qui en laisse de cote ne remplace pas la leur.
            if (!$mixed && count($brought['values'] ?? []) < count($latest)) {
                $brought = null;
            }
            if ($brought !== null || $mixed) {
                $values = array_map(static fn (string $key): ?float => $brought['values'][$key] ?? null, array_combine(array_keys($latest), array_keys($latest)));
            }
        }
        foreach ($latest as $key => $entry) {
            // « apart »: ce prix ne se ramene pas a la mesure des autres, il est montre apres eux sans etre compare.
            $latest[$key] += [
                'size' => $brought !== null ? CoursePackPrices::size($entry, CoursePackPrices::sizeLabel($brought)) : '',
                'compared' => $brought !== null && $values[$key] !== null && $entry['unit'] !== $brought['unit'] ? CourseUnits::price($values[$key], $brought['label']) : null,
                'apart' => $brought !== null && $values[$key] === null,
                'apartWhy' => $brought !== null && $values[$key] === null ? self::apartWhy($entry, $brought['unit']) : '',
            ];
        }
        // Un prix ancien ne passe pas devant un prix recent, meme plus bas: il peut etre perime.
        uksort($latest, static fn (string $a, string $b): int => [$values[$a] === null, $latest[$a]['old'], $values[$a]] <=> [$values[$b] === null, $latest[$b]['old'], $values[$b]]);

        return $latest;
    }

    /**
     * Pourquoi un prix ne se ramene pas a la mesure des autres (« kg », « l » ou COMPARE_UNIT).
     *
     * @param array<string, mixed> $price
     */
    private static function apartWhy(array $price, string $measure): string
    {
        return match (true) {
            CourseUnits::family($price['unit']) !== null => CourseUnits::family($price['unit']) === 'mass' ? 'vendu au poids' : 'vendu au volume',
            $measure === CourseProductGroup::COMPARE_UNIT => 'nombre d\'unités du paquet à compléter',
            default => CourseUnits::mismatch($price['content'], $price['unit'], $measure) ?? 'contenu du paquet à compléter',
        };
    }

    /**
     * Prix publics connus pour ce produit (copie locale d'Open Prices), les plus recents d'abord.
     *
     * @return list<array{price:float, date:\DateTimeInterface, discounted:bool, place:string, mine:bool}>
     */
    public function publicPrices(User $user, CourseProduct $product): array
    {
        $rows = [];
        foreach ($this->observations->findPublicForProduct($user, $product) as $public) {
            $store = $public->getStore();
            $rows[] = [
                'price' => $public->getUnitPrice(),
                'date' => $public->getObservedOn(),
                'discounted' => $public->isDiscounted(),
                'place' => $store !== null ? $this->encryption->decrypt($store->getEncryptedName()) : (string) $public->getPlaceName(),
                'mine' => $store !== null,
            ];
        }

        return $rows;
    }

    /**
     * Vue d'ensemble: pour chaque produit achete au moins deux fois, son premier et son dernier prix normal, et
     * l'ecart.
     *
     * Hausses et baisses melees, les plus grands ecarts d'abord; un prix inchange n'y est pas.
     *
     * Deux achats ne se comparent que s'ils portent sur la meme chose, sinon l'ecart mesure un changement de paquet et
     * non de prix (un paquet de 100 g puis un paquet de 1 kg ranges sous le meme produit):
     *  - meme enseigne et meme libelle de ticket (donc meme article, meme contenance): prix tel que vendu;
     *  - a defaut, prix au kilo ou au litre, quand chacun des deux achats a le sien (article vendu au poids,
     *    contenance ecrite dans le libelle, ou contenu propre a l'achat);
     *  - deux paquets de contenus differents: au kilo, au litre ou a l'unite, avec les deux contenus.
     * Un produit qui n'entre dans aucun de ces cas n'a pas d'ecart: il n'est pas rendu.
     *
     * @return list<array{product:CourseProduct, name:string, first:float, last:float, unit:string, basis:string, firstStore:?string, lastStore:?string, firstDate:\DateTimeInterface, lastDate:\DateTimeInterface, change:float, percent:float, purchases:int, firstText:string, lastText:string, label:string, firstSize:?string, lastSize:?string}>
     */
    public function priceChanges(User $user): array
    {
        $byProduct = [];
        foreach ($this->book->points($user) as $point) {
            if ($point['product']->getArchivedAt() === null) {
                $byProduct[$point['product']->getId()][] = $point;
            }
        }

        $changes = [];
        foreach ($byProduct as $points) {
            $change = $this->changeOf($points);
            // Un prix qui n'a pas bouge (0,0 % a l'affichage) n'a pas change.
            if ($change !== null && $change['percent'] != 0.0) {
                $changes[] = $change;
            }
        }
        usort($changes, static fn (array $a, array $b): int => abs($b['percent']) <=> abs($a['percent']) ?: CourseOrder::compare($a['name'], $b['name']));

        return $changes;
    }

    /**
     * Ecart entre le premier et le dernier prix normal d'un produit, sur les achats donnes (regles de
     * priceChanges: meme enseigne et meme libelle, a defaut prix au kilo ou au litre; paquets differents: CoursePackPrices).
     *
     * @param list<array<string, mixed>> $points achats d'un meme produit, du plus ancien au plus recent
     * @return array{product:CourseProduct, name:string, first:float, last:float, unit:string, basis:string, firstStore:?string, lastStore:?string, firstDate:\DateTimeInterface, lastDate:\DateTimeInterface, change:float, percent:float, purchases:int, firstText:string, lastText:string, label:string, firstSize:?string, lastSize:?string}|null
     */
    public function changeOf(array $points): ?array
    {
        if (count($points) < 2) {
            return null;
        }
        $points = array_map(static fn (array $point): array => CoursePackPrices::known($point, $point['product']), $points);
        $article = static fn (array $point): ?string => $point['store'] !== null
            ? CourseChains::fold(self::chainOf($point['store'], (string) $point['storeName'])) . '|' . $point['unit'] . '|' . mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($point['label'])))
            : null;
        // Un prix au kilo ou au litre propre a l'achat: vendu ainsi, contenu ecrit dans le libelle, ou porte par la ligne.
        $measured = static fn (array $point): bool => $point['referencePrice'] !== null && ($point['unit'] !== CourseProduct::UNIT_PIECE || in_array($point['contentSource'] ?? null, ['line', 'label'], true));
        $typed = static fn (array $point): bool => ($point['contentSource'] ?? null) === 'line';
        $last = end($points);
        // 1. Meme enseigne, meme libelle de ticket, meme unite de vente: le meme article.
        $key = $article($last);
        $same = $key !== null ? array_values(array_filter($points, static fn (array $point): bool => $article($point) === $key)) : [];
        $basis = 'article';
        $price = 'unitPrice';
        $unit = $last['unit'];
        $differ = count($same) >= 2 && CoursePackPrices::differ($same[0], $last);
        // Un contenu saisi sur une ligne dit que le poids varie d'un achat a l'autre: le prix du paquet ne se
        // compare plus, seul le prix au kilo ou au litre le fait.
        if (!$differ && (count($same) < 2 || array_filter($same, $typed) !== []) && $measured($last)) {
            // 2. Au kilo ou au litre, lu sur chacun des tickets.
            $same = array_values(array_filter($points, static fn (array $point): bool => $measured($point) && $point['referenceUnit'] === $last['referenceUnit']));
            $basis = 'reference';
            $price = 'referencePrice';
            $unit = (string) $last['referenceUnit'];
        }
        $label = CourseUnits::label($unit);
        // Un type compare a l'unite: d'abord a l'unite, quand le nombre d'unites est propre a chacun des achats, ou
        // vaut 1 piece faute d'etre connu.
        $counted = static fn (array $point): bool => in_array($point['countSource'] ?? null, ['line', 'label', 'assumed'], true) && (CoursePackPrices::common($point, $last, $last['product'])['unit'] ?? null) === CourseProductGroup::COMPARE_UNIT;
        if (!$differ && $basis === 'reference' && CoursePackPrices::byUnit($last['product']) && $counted($last)) {
            $kept = array_values(array_filter($points, $counted));
            $brought = CoursePackPrices::bring($kept, $last, $last['product']);
            if (count($kept) >= 2 && $brought !== null) {
                $same = array_map(static fn (array $point, float $value): array => ['brought' => $value] + $point, $kept, $brought['values']);
                [$price, $unit, $label] = ['brought', $brought['unit'], $brought['label']];
                $last = end($same);
            }
        }
        // Meme libelle, mais deux paquets differents: seuls les prix ramenes a une meme mesure se comparent.
        if ($differ) {
            $brought = CoursePackPrices::bring($same, $last, $last['product']);
            if ($brought === null) {
                return null;
            }
            $kept = [];
            foreach ($brought['values'] as $index => $value) {
                $kept[] = ['brought' => $value] + $same[$index];
            }
            [$same, $basis, $price, $unit, $label] = [$kept, 'reference', 'brought', $brought['unit'], $brought['label']];
            $last = end($same);
        }
        // Deux lignes du meme jour (deux articles au meme libelle sur un ticket) ne font pas une evolution.
        if (count($same) < 2 || $same[0][$price] <= 0 || $same[0]['date']->format('Y-m-d') === $last['date']->format('Y-m-d')) {
            return null;
        }
        $first = $same[0];
        $change = round($last[$price] - $first[$price], 4);
        $counted = $unit === CourseProductGroup::COMPARE_UNIT;
        $sizes = $basis === 'reference' && CoursePackPrices::differ($first, $last) ? CoursePackPrices::sizes($first, $last, $counted ? $label : null) : [null, null];
        $text = static fn (float $value): string => $counted ? CourseUnits::price($value, $label) : CourseUnits::unitPrice($value, $unit);

        return [
            'product' => $last['product'],
            'name' => $this->articles->label($last['product']),
            'first' => (float) $first[$price],
            'last' => (float) $last[$price],
            'unit' => $unit,
            'basis' => $basis,
            'firstStore' => $first['storeName'],
            'lastStore' => $last['storeName'],
            'firstDate' => $first['date'],
            'lastDate' => $last['date'],
            'change' => $change,
            'percent' => round($change / $first[$price] * 100, 1),
            'purchases' => count($same),
            'firstText' => $text((float) $first[$price]),
            'lastText' => $text((float) $last[$price]),
            'label' => $label,
            // Ce que contenait chaque paquet, quand les deux different.
            'firstSize' => $sizes[0],
            'lastSize' => $sizes[1],
        ];
    }

    /**
     * Panier type: les produits vendus a la piece dont le prix est connu dans au moins deux magasins, chiffres dans
     * chaque magasin a leur dernier prix connu, celui du releve des prix (App\Service\Course\CoursePriceBook::latest():
     * ticket, prix vu en rayon, web, offre en cours), le meme que dans le catalogue et la liste.
     *
     * Seuls les produits presents dans tous les magasins compares entrent dans le total, pour que les totaux se
     * comparent. Un article vendu en paquets differents compte partout pour la meme quantite, celle du plus petit
     * paquet, a son prix au kilo, au litre ou a l'unite; s'il ne s'y ramene pas, il n'entre pas dans le panier.
     *
     * @return array{stores: list<array{store:CourseStore, storeName:string, total:float, key:string}>, products: list<array{name:string, cardName:?string, prices:array<string, float>, packs:array<string, string>, size:string}>}
     *                                                                                                                                       size: quantite comptee partout quand les paquets different; packs: le paquet de chaque magasin et son prix ramene
     */
    public function basketByStore(User $user): array
    {
        $prices = [];
        $names = [];
        $stores = [];
        $products = $this->book->products($user);
        foreach ($this->book->latest($user)['products'] as $productId => $byStore) {
            $product = $products[$productId] ?? null;
            if ($product === null || $product->getArchivedAt() !== null) {
                continue;
            }
            foreach ($byStore as $price) {
                if ($price['store']->getArchivedAt() !== null || $price['unit'] !== CourseProduct::UNIT_PIECE) {
                    continue;
                }
                $storeKey = $price['store']->getPublicId();
                $stores[$storeKey] = ['store' => $price['store'], 'storeName' => (string) $price['storeName']];
                $prices[$productId][$storeKey] = $price;
                $names[$productId] = [$this->articles->label($product), $this->articles->cardName($product)];
            }
        }

        // Les deux magasins qui partagent le plus de produits comparables (a egalite: le plus de contenus connus des deux
        // cotes), puis les autres qui les ont tous.
        $common = array_filter($prices, static fn (array $byStore): bool => count($byStore) >= 2);
        if ($common === []) {
            return ['stores' => [], 'products' => []];
        }
        $counts = [];
        $shared = [];
        foreach ($common as $productId => $byStore) {
            $keys = array_keys($byStore);
            foreach ($keys as $index => $one) {
                $counts[$one] = ($counts[$one] ?? 0) + 1;
                foreach (array_slice($keys, $index + 1) as $two) {
                    if (self::basketRow($products[$productId], [$one => $byStore[$one], $two => $byStore[$two]]) === null) {
                        continue;
                    }
                    $pair = $one < $two ? $one . '|' . $two : $two . '|' . $one;
                    $shared[$pair] ??= ['stores' => [$one, $two], 'articles' => 0, 'known' => 0];
                    ++$shared[$pair]['articles'];
                    $shared[$pair]['known'] += $byStore[$one]['content'] !== null && $byStore[$two]['content'] !== null ? 1 : 0;
                }
            }
        }
        if ($shared === []) {
            return ['stores' => [], 'products' => []];
        }
        uasort($shared, static fn (array $a, array $b): int => [$b['articles'], $b['known']] <=> [$a['articles'], $a['known']]);
        $compared = reset($shared)['stores'];
        arsort($counts);
        $of = static function (array $wanted) use ($common, $products): array {
            $rows = [];
            foreach ($common as $productId => $byStore) {
                $asked = array_intersect_key($byStore, array_flip($wanted));
                $row = count($asked) === count($wanted) ? self::basketRow($products[$productId], $asked) : null;
                if ($row !== null) {
                    $rows[$productId] = $row;
                }
            }

            return $rows;
        };
        $basket = $of($compared);
        foreach (array_keys($counts) as $storeKey) {
            if (!in_array($storeKey, $compared, true)) {
                $wider = $of([...$compared, $storeKey]);
                if (count($wider) === count($basket)) {
                    [$compared, $basket] = [[...$compared, $storeKey], $wider];
                }
            }
        }

        $rows = [];
        $totals = array_fill_keys($compared, 0.0);
        foreach ($basket as $productId => $row) {
            $rows[] = ['name' => $names[$productId][0], 'cardName' => $names[$productId][1]] + $row;
            foreach ($compared as $storeKey) {
                $totals[$storeKey] += $row['prices'][$storeKey];
            }
        }
        usort($rows, static fn (array $a, array $b): int => CourseOrder::compare($a['name'], $b['name']));
        asort($totals);

        return [
            'stores' => array_map(static fn (string $storeKey): array => $stores[$storeKey] + ['total' => round($totals[$storeKey], 2), 'key' => $storeKey], array_keys($totals)),
            'products' => $rows,
        ];
    }

    /**
     * Un article du panier: ce qu'il coute dans chacun de ces magasins, pour la meme quantite.
     *
     * Null quand ses paquets different sans pouvoir se ramener a une meme mesure.
     *
     * @param array<string, array<string, mixed>> $byStore
     *
     * @return array{prices: array<string, float>, packs: array<string, string>, size: string}|null
     */
    private static function basketRow(CourseProduct $product, array $byStore): ?array
    {
        $byStore = array_map(static fn (array $price): array => CoursePackPrices::known($price, $product), $byStore);
        if (!CoursePackPrices::mixed($byStore)) {
            return ['prices' => array_map(static fn (array $price): float => (float) $price['unitPrice'], $byStore), 'packs' => [], 'size' => ''];
        }
        $brought = CoursePackPrices::bring($byStore, reset($byStore), $product);
        if ($brought === null || count($brought['values']) !== count($byStore)) {
            return null;
        }
        $label = $brought['unit'] === CourseProductGroup::COMPARE_UNIT ? $brought['label'] : null;
        $smallest = (string) array_keys($brought['sizes'], min($brought['sizes']), true)[0];
        $prices = $packs = [];
        foreach ($brought['values'] as $storeKey => $value) {
            $prices[$storeKey] = (string) $storeKey === $smallest ? (float) $byStore[$storeKey]['unitPrice'] : round($value * $brought['sizes'][$smallest], 2);
            $packs[$storeKey] = sprintf('paquet de %s : %s, soit %s', CoursePackPrices::size($byStore[$storeKey], CoursePackPrices::sizeLabel($brought)), CourseUnits::amount($byStore[$storeKey]['unitPrice'], $byStore[$storeKey]['unit']), CourseUnits::price($value, $brought['label']));
        }

        return ['prices' => $prices, 'packs' => $packs, 'size' => CoursePackPrices::size($byStore[$smallest], $label)];
    }

    /**
     * Le catalogue range par type de produit: pour chaque type, ses articles (marque, contenance, libelles par
     * enseigne, dernier prix). Le prix du type dans chaque enseigne est celui de sa fiche (CourseCatalog::chainPrices()).
     *
     * Les produits sans type sont rendus a part.
     *
     * Les achats et les libelles viennent des tickets; le dernier prix de chaque enseigne est celui du
     * releve des prix (CoursePriceBook::latest(), toutes sources), le meme que dans le catalogue et la
     * liste.
     *
     * @param CourseProduct[] $products produits actifs de l'utilisateur
     * @return array{groups: list<array<string, mixed>>, ungrouped: list<array<string, mixed>>}
     */
    public function catalogue(User $user, array $products): array
    {
        $byProduct = [];
        foreach ($this->book->points($user) as $point) {
            $product = $point['product'];
            if ($product->getArchivedAt() !== null || $point['store'] === null) {
                continue;
            }
            $id = (int) $product->getId();
            $chain = self::chainOf($point['store'], (string) $point['storeName']);
            $byProduct[$id] ??= ['purchases' => 0, 'chains' => [], 'last' => null];
            ++$byProduct[$id]['purchases'];
            $byProduct[$id]['chains'][$chain]['labels'][$point['label']] = true;
            if ($byProduct[$id]['last'] === null || $point['date'] >= $byProduct[$id]['last']['date']) {
                $byProduct[$id]['last'] = $point;
            }
        }

        $latest = $this->book->latest($user)['products'];
        $article = function (CourseProduct $product) use ($byProduct, $latest): array {
            $data = $byProduct[(int) $product->getId()] ?? ['purchases' => 0, 'chains' => [], 'last' => null];
            // Le prix de chaque enseigne: une offre valable, sinon le prix le plus recent de ses magasins.
            $last = [];
            foreach ($latest[(int) $product->getId()] ?? [] as $price) {
                $chain = self::chainOf($price['store'], (string) $price['storeName']);
                if (!isset($last[$chain]) || (CoursePriceBook::offerFirst($last[$chain], $price, $product) ?? $price['date'] >= $last[$chain]['date'])) {
                    $last[$chain] = $price;
                }
            }
            $chains = [];
            foreach ($last as $chain => $price) {
                $chains[] = ['chain' => $chain, 'labels' => array_keys($data['chains'][$chain]['labels'] ?? []), 'unitPrice' => $price['unitPrice'], 'unit' => $price['unit'], 'count' => $price['count'], 'referencePrice' => $price['referencePrice'], 'referenceUnit' => $price['referenceUnit'], 'date' => $price['date'], 'promo' => $price['promo'], 'source' => $price['source'], 'until' => $price['until']];
            }
            usort($chains, static fn (array $a, array $b): int => CourseOrder::compare($a['chain'], $b['chain']));

            return [
                'product' => $product,
                'name' => $this->articles->label($product),
                'brand' => $product->getEncryptedBrand() !== null ? $this->encryption->decrypt($product->getEncryptedBrand()) : null,
                'purchases' => $data['purchases'],
                'chains' => $chains,
                'lastDate' => $data['last']['date'] ?? null,
            ];
        };

        $groups = [];
        $ungrouped = [];
        foreach ($products as $product) {
            $entry = $article($product);
            $group = $product->getGroup();
            if ($group === null || $group->isArchived()) {
                $ungrouped[] = $entry;
                continue;
            }
            $key = (int) $group->getId();
            $groups[$key] ??= ['group' => $group, 'name' => $this->encryption->decrypt($group->getEncryptedName()), 'articles' => [], 'categories' => [], 'image' => null, 'picture' => $group->getPictureRef(), 'purchases' => 0, 'lastDate' => null];
            $groups[$key]['articles'][] = $entry;
            $groups[$key]['purchases'] += $entry['purchases'];
            // La photo envoyee a la main (du type de produit, sinon d'un article) passe devant l'image d'Open Food
            // Facts.
            $groups[$key]['picture'] ??= $product->getPictureRef();
            $groups[$key]['image'] ??= $product->getImageUrl();
            $category = $product->getCategory()?->getName() ?? 'Sans famille';
            $groups[$key]['categories'][$category] = ($groups[$key]['categories'][$category] ?? 0) + 1;
            if ($entry['lastDate'] !== null && ($groups[$key]['lastDate'] === null || $entry['lastDate'] > $groups[$key]['lastDate'])) {
                $groups[$key]['lastDate'] = $entry['lastDate'];
            }
        }
        foreach ($groups as &$group) {
            arsort($group['categories']);
            $group['category'] = (string) array_key_first($group['categories']);
            usort($group['articles'], static fn (array $a, array $b): int => $b['purchases'] <=> $a['purchases']);
        }
        unset($group);
        $groups = array_values($groups);
        usort($groups, static fn (array $a, array $b): int => CourseOrder::compare($a['name'], $b['name']));
        usort($ungrouped, static fn (array $a, array $b): int => CourseOrder::compare($a['name'], $b['name']));

        return ['groups' => $groups, 'ungrouped' => $ungrouped];
    }

    /**
     * Evolution du prix normal de plusieurs produits (un type de produit, ou un seul article), une courbe par enseigne.
     *
     * Le prix est ramene au kilo ou au litre quand tous les achats le permettent; sinon il est a l'unite, et seuls les
     * achats dans l'unite la plus frequente entrent dans les courbes.
     *
     * Pour un type de produit ($entry), c'est l'unite de comparaison du type, comme sur sa fiche
     * (CourseCatalog::history()): un achat qui ne s'y ramene pas (contenu inconnu) reste dans le tableau, hors de la
     * courbe, et « skipped » les compte.
     *
     * @param CourseProduct[] $products
     * @param array<string, mixed>|null $entry fiche du type (CourseCatalog::entry())
     * @return array{hasData: bool, unitLabel: string, byReference: bool, series: list<array{chain: string, slot: int, points: list<array{t: int, y: float, date: string, label: string}>}>, rows: list<array<string, mixed>>, skipped: int}
     */
    public function evolutionByChain(User $user, array $products, ?array $entry = null): array
    {
        $points = [];
        $names = [];
        foreach ($this->book->points($user, $products) as $point) {
            if ($point['store'] !== null) {
                $points[] = $point + ['productName' => $names[(int) $point['product']->getId()] ??= $this->articles->label($point['product'])];
            }
        }
        if ($points === []) {
            return ['hasData' => false, 'unitLabel' => '', 'byReference' => false, 'series' => [], 'rows' => [], 'skipped' => 0];
        }
        $points = array_map(static fn (array $point): array => CoursePackPrices::known($point, $point['product']), $points);
        $referenceUnits = array_unique(array_map(static fn (array $point): string => (string) $point['referenceUnit'], $points));
        $allReference = count(array_filter($points, static fn (array $point): bool => $point['referencePrice'] !== null)) === count($points) && count($referenceUnits) === 1;
        // L'unite retenue quand tout ne se ramene pas au kilo ou au litre: celle que le plus d'enseignes utilisent (la
        // comparaison porte sur elles), puis celle du plus grand nombre d'achats.
        $units = [];
        foreach ($points as $point) {
            $units[$point['unit']] ??= ['chains' => [], 'points' => 0];
            $units[$point['unit']]['chains'][self::chainOf($point['store'], (string) $point['storeName'])] = true;
            ++$units[$point['unit']]['points'];
        }
        uasort($units, static fn (array $a, array $b): int => [count($b['chains']), $b['points']] <=> [count($a['chains']), $a['points']]);
        $unit = (string) array_key_first($units);
        // Au kilo ou au litre des que tous les achats le permettent: c'est la seule mesure qui compare deux
        // marques ou deux tailles, et c'est celle des listes du catalogue.
        $byReference = $allReference;
        // Un seul article compare a l'unite, ou vendu en paquets differents: a l'unite, au kilo ou au litre, pour les
        // achats qui s'y ramenent.
        $brought = null;
        $mixed = CoursePackPrices::mixed(array_filter($points, static fn (array $point): bool => $point['unit'] === $unit));
        if ($entry === null && (CoursePackPrices::byUnit($points[0]['product']) || (!$allReference && $mixed))) {
            foreach ($points as $anchor) {
                $found = CoursePackPrices::bring($points, $anchor, $anchor['product']);
                $brought = $found !== null && ($brought === null || count($found['values']) >= count($brought['values'])) ? $found : $brought;
            }
            // Quand tous les achats ont un prix au kilo ou au litre, ou portent sur le meme paquet, une mesure qui en laisse
            // de cote ne le remplace pas.
            if (($allReference || !$mixed) && count($brought['values'] ?? []) < count($points)) {
                $brought = null;
            }
        }

        $slots = $this->chainSlots($user);
        $series = [];
        $rows = [];
        $skipped = 0;
        foreach ($points as $index => $point) {
            $chain = self::chainOf($point['store'], (string) $point['storeName']);
            $compare = $entry !== null ? CourseUnits::compare($point['unitPrice'], $point['unit'], $point['content'], $point['count'], $entry['compareUnit'], $entry['group']?->getCompareLabel(), $entry['byCount']) : null;
            $plotted = $entry !== null ? $compare !== null && $compare['unit'] === $entry['unit'] : ($brought !== null ? isset($brought['values'][$index]) : $byReference || $point['unit'] === $unit);
            $skipped += $plotted ? 0 : 1;
            if ($plotted) {
                $series[$chain] ??= ['chain' => $chain, 'slot' => $slots[mb_strtolower($chain)] ?? -1, 'points' => []];
                $series[$chain]['points'][] = [
                    't' => (int) $point['date']->format('U') * 1000,
                    'y' => round($compare['price'] ?? $brought['values'][$index] ?? ($byReference ? (float) $point['referencePrice'] : $point['unitPrice']), 4),
                    'date' => $point['date']->format('d/m/Y'),
                    'label' => $point['productName'],
                ];
            }
            $rows[] = [
                'date' => $point['date']->format('d/m/Y'),
                'chain' => $chain,
                'store' => $point['storeName'],
                'country' => $point['store']->getCountry(),
                'product' => $point['productName'],
                'label' => $point['label'],
                'unit' => $point['unit'],
                'unitPrice' => $point['unitPrice'],
                'paidUnitPrice' => $point['paidUnitPrice'],
                'discounted' => $point['discounted'],
                'referencePrice' => $point['referencePrice'],
                'referenceUnit' => $point['referenceUnit'],
                // Dans l'unite du type de produit; null pour un article seul, ou quand cet achat ne s'y ramene pas.
                'compare' => $plotted && $compare !== null ? CourseUnits::price($compare['price'], $compare['label']) : null,
                'paid' => $point['paid'],
                'plotted' => $plotted,
                'gap' => $entry !== null ? CourseUnits::mismatch($point['content'], $point['unit'], $entry['unit']) : null,
            ];
        }
        $series = array_values($series);
        usort($series, static fn (array $a, array $b): int => [$a['slot'] < 0, $a['slot']] <=> [$b['slot'] < 0, $b['slot']] ?: CourseOrder::compare($a['chain'], $b['chain']));

        return [
            'hasData' => true,
            'unitLabel' => $entry !== null ? $entry['unitLabel'] : $brought['label'] ?? CourseUnits::label($byReference ? (string) $referenceUnits[array_key_first($referenceUnits)] : $unit),
            'byReference' => $byReference || $brought !== null,
            'series' => $series,
            'rows' => array_reverse($rows),
            'skipped' => $skipped,
        ];
    }

    /**
     * Rang de couleur de chaque enseigne dans les graphiques, pour qu'une enseigne garde sa couleur d'un graphique a
     * l'autre.
     *
     * Huit couleurs au plus, donnees aux enseignes les plus frequentees: au-dela, une enseigne est tracee en gris.
     *
     * @return array<string, int> rang (0 a 7) par nom d'enseigne en minuscules
     */
    public function chainSlots(User $user): array
    {
        if ($this->slots !== null) {
            return $this->slots;
        }
        // Les huit enseignes les plus frequentees recoivent une couleur.
        $volume = [];
        foreach ($this->lineRepository->findConfirmedForUser($user) as $line) {
            $store = $line->getReceipt()?->getStore();
            if ($store !== null && $line->isProduct()) {
                $chain = mb_strtolower(self::chainOf($store, $this->encryption->decrypt($store->getEncryptedName())));
                $volume[$chain] = ($volume[$chain] ?? 0) + 1;
            }
        }
        arsort($volume);
        $coloured = array_slice(array_keys($volume), 0, 8);
        // Les couleurs suivent l'ordre ou les enseignes sont entrees dans le catalogue, qui ne change pas avec le
        // temps.
        $slots = [];
        foreach ($this->storeRepository->findBy(['user' => $user], ['id' => 'ASC']) as $store) {
            $chain = mb_strtolower(self::chainOf($store, $this->encryption->decrypt($store->getEncryptedName())));
            if (!isset($slots[$chain]) && in_array($chain, $coloured, true)) {
                $slots[$chain] = count($slots);
            }
        }

        return $this->slots = $slots;
    }

    /** Enseigne d'un magasin, ou son nom quand l'enseigne n'est pas renseignee. */
    private static function chainOf(CourseStore $store, string $storeName): string
    {
        // L'enseigne, pas la chaine telle que saisie: "Auchan" et "Auchan Drive" se comparent ensemble.
        return CourseChains::of($store, $storeName);
    }

    /**
     * Tous les produits dont le prix est connu dans un magasin: pour chacun, son dernier prix ici, celui du
     * releve des prix (CoursePriceBook::latest(): ticket, prix vu en rayon, web, offre en cours), le meme
     * que dans le catalogue et la liste, et le
     * dernier prix le plus bas releve dans un autre magasin.
     *
     * « Ailleurs » ne compare que dans la meme unite: a l'unite pour un type compare ainsi dont les nombres d'unites
     * sont connus, sinon au kilo ou au litre quand
     * un autre magasin s'y prete, sinon a l'unite quand les paquets n'en comptent pas autant, sinon a unite de vente egale et
     * pour le meme paquet, sinon rien. Les bases ne sont jamais melees pour choisir le moins cher. Un prix ancien n'est
     * retenu qu'a defaut de tout prix recent comparable (« old »).
     *
     * @return list<array{product:CourseProduct, name:string, category:?string, label:string, unitPrice:float, unit:string, promoUnitPrice:?float, date:\DateTimeInterface, old:bool, purchases:int, referencePrice:?float, referenceUnit:?string, source:string, until:?\DateTimeInterface, elsewhere:?array{storeName:string, price:float, unit:string, date:\DateTimeInterface, old:bool, difference:float, percent:float, byReference:bool, text:string, sizes:list<string>}}>
     */
    public function storeCatalog(User $user, CourseStore $store): array
    {
        $oldBefore = (new \DateTimeImmutable('today'))->modify('-' . $this->settingsRepository->forUser($user)->getPriceMaxAgeDays() . ' days');
        $isOld = static fn (array $price): bool => $price['source'] !== CoursePriceObservation::SOURCE_OFFER && $price['date'] < $oldBefore;
        $storeId = (int) $store->getId();

        // Ce que les tickets disent de ce magasin: le nombre d'achats et le dernier libelle de chaque produit.
        $purchases = [];
        $labels = [];
        foreach ($this->book->points($user) as $point) {
            if ($point['store'] !== $store) {
                continue;
            }
            $productId = (int) $point['product']->getId();
            $purchases[$productId] = ($purchases[$productId] ?? 0) + 1;
            // Les achats arrivent par date croissante: le dernier libelle reste.
            $labels[$productId] = (string) $point['label'];
        }

        $products = $this->book->products($user);
        $rows = [];
        foreach ($this->book->latest($user)['products'] as $productId => $byStore) {
            $here = $byStore[$storeId] ?? null;
            $product = $products[$productId] ?? null;
            if ($here === null || $product === null || $product->getArchivedAt() !== null) {
                continue;
            }
            $here = CoursePackPrices::known($here, $product);
            $elsewhere = null;
            // Les prix recents, puis les anciens. Pour les uns comme pour les autres: d'abord dans l'unite de comparaison du
            // type (a l'unite), sinon au kilo ou au litre, puis a unite de vente egale.
            $byUnit = CoursePackPrices::byUnit($product);
            $bases = $byUnit ? ['count', 'reference', 'sold'] : ['reference', 'count', 'sold'];
            foreach ([...array_map(static fn (string $basis): array => [$basis, false], $bases), ...array_map(static fn (string $basis): array => [$basis, true], $bases)] as [$basis, $old]) {
                $byReference = $basis === 'reference';
                foreach ($byStore as $otherId => $other) {
                    if ($otherId === $storeId || $other['store']->getArchivedAt() !== null || $isOld($other) !== $old) {
                        continue;
                    }
                    $other = CoursePackPrices::known($other, $product);
                    $differ = CoursePackPrices::differ($here, $other);
                    $brought = $basis === 'count' && ($differ || $byUnit) ? CoursePackPrices::bring([$here, $other], $here, $product) : null;
                    $comparable = match ($basis) {
                        'reference' => $here['referencePrice'] !== null && $other['referencePrice'] !== null && $here['referenceUnit'] === $other['referenceUnit'],
                        'count' => count($brought['values'] ?? []) === 2 && $brought['unit'] === CourseProductGroup::COMPARE_UNIT,
                        default => $here['unit'] === $other['unit'] && !$differ,
                    };
                    if (!$comparable) {
                        continue;
                    }
                    [$mine, $theirs] = $brought['values'] ?? ($byReference ? [$here['referencePrice'], $other['referencePrice']] : [$here['unitPrice'], $other['unitPrice']]);
                    $label = $brought !== null ? $brought['label'] : null;
                    if ($theirs <= 0 || ($elsewhere !== null && $theirs >= $elsewhere['price'])) {
                        continue;
                    }
                    $elsewhere = [
                        'storeName' => (string) $other['storeName'],
                        'price' => $theirs,
                        'unit' => $brought['unit'] ?? ($byReference ? (string) $here['referenceUnit'] : $here['unit']),
                        'text' => $label !== null ? CourseUnits::price($theirs, $label) : CourseUnits::unitPrice($theirs, $byReference ? (string) $here['referenceUnit'] : $here['unit']),
                        // Le paquet d'ici puis celui d'ailleurs, quand ils different.
                        'sizes' => $differ ? CoursePackPrices::sizes($here, $other, $label) : [],
                        'date' => $other['date'],
                        'old' => $old,
                        'difference' => round($mine - $theirs, 4),
                        'percent' => round(($mine - $theirs) / $theirs * 100, 1),
                        'byReference' => $byReference,
                    ];
                }
                if ($elsewhere !== null) {
                    break;
                }
            }
            $rows[] = [
                'product' => $product,
                'name' => $this->articles->label($product),
                'category' => $product->getCategory()?->getName(),
                'label' => $labels[$productId] ?? '',
                'unitPrice' => $here['unitPrice'],
                'unit' => $here['unit'],
                'promoUnitPrice' => $here['promo'],
                'date' => $here['date'],
                'old' => $isOld($here),
                'purchases' => $purchases[$productId] ?? 0,
                'referencePrice' => $here['referencePrice'],
                'referenceUnit' => $here['referenceUnit'],
                'source' => $here['source'],
                'until' => $here['until'],
                'elsewhere' => $elsewhere,
            ];
        }
        usort($rows, static fn (array $a, array $b): int => ($a['category'] === null) <=> ($b['category'] === null) ?: CourseOrder::compare((string) $a['category'], (string) $b['category']) ?: CourseOrder::compare($a['name'], $b['name']));

        return $rows;
    }

    /**
     * Comment chaque enseigne appelle ce produit sur ses tickets (libelles lus, le plus recent d'abord).
     *
     * @return list<array{chain:string, country:?string, labels:list<array{label:string, date:\DateTimeInterface, storeName:string, count:int}>}>
     */
    public function labelsByChain(User $user, CourseProduct $product): array
    {
        $chains = [];
        foreach ($this->lineRepository->findConfirmedForProduct($user, $product) as $line) {
            $receipt = $line->getReceipt();
            $store = $receipt?->getStore();
            $date = $receipt?->getPurchaseDate();
            if ($store === null || $date === null || !$line->isProduct()) {
                continue;
            }
            $storeName = $this->encryption->decrypt($store->getEncryptedName());
            $chain = CourseChains::of($store, $storeName);
            $label = trim($this->encryption->decrypt($line->getEncryptedRawLabel()));
            $key = mb_strtolower($chain);
            $chains[$key] ??= ['chain' => $chain, 'country' => $store->getCountry(), 'labels' => []];
            $labelKey = mb_strtolower($label);
            if (!isset($chains[$key]['labels'][$labelKey])) {
                $chains[$key]['labels'][$labelKey] = ['label' => $label, 'date' => $date, 'storeName' => $storeName, 'count' => 0];
            }
            ++$chains[$key]['labels'][$labelKey]['count'];
            if ($date > $chains[$key]['labels'][$labelKey]['date']) {
                $chains[$key]['labels'][$labelKey]['date'] = $date;
                $chains[$key]['labels'][$labelKey]['storeName'] = $storeName;
            }
        }
        foreach ($chains as &$chain) {
            $labels = array_values($chain['labels']);
            usort($labels, static fn (array $a, array $b): int => $b['date'] <=> $a['date']);
            $chain['labels'] = $labels;
        }
        unset($chain);
        uksort($chains, static fn (string|int $a, string|int $b): int => CourseOrder::compare((string) $a, (string) $b));

        return array_values($chains);
    }
}
