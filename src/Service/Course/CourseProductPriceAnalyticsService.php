<?php

namespace App\Service\Course;

use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Repository\CoursePriceObservationRepository;
use App\Repository\CourseReceiptLineRepository;
use App\Repository\CourseSettingsRepository;
use App\Repository\CourseStoreRepository;
use App\Service\BankEncryptionService;

/**
 * Prix d'un produit d'apres les tickets confirmes: evolution dans le temps, dernier prix par magasin.
 * Agregation en PHP sur les lignes de ticket, sans table de resume.
 *
 * Regles de prix:
 *  - le prix suivi est le prix NORMAL (avant remise); une remise lue sur le ticket est gardee a part et
 *    montree comme une promotion datee;
 *  - quand la contenance est connue (lue dans le libelle du ticket, sinon celle du produit), le prix est
 *    aussi ramene au kilo ou au litre: deux paquets de tailles differentes se comparent alors justement;
 *  - une offre saisie, valable aujourd'hui, remplace le prix du magasin le temps de sa validite;
 *  - un prix plus vieux que le reglage "prix ancien" reste utilise, mais il est signale.
 */
final class CourseProductPriceAnalyticsService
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
    ) {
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
     * Dernier prix connu par magasin pour un produit, le moins cher d'abord: celui du releve des prix
     * (App\Service\Course\CoursePriceBook::latest()), toutes sources confondues. Une offre valable
     * aujourd'hui passe devant le prix du ticket.
     *
     * @param bool $usualOnly ne garder que les magasins d'habitude
     *
     * @return array<string, array{store:CourseStore, storeName:string, unitPrice:float, unit:string, date:\DateTimeInterface, old:bool, source:string, offerUntil:?\DateTimeInterface, promoUnitPrice:?float, referencePrice:?float, referenceUnit:?string, content:?array{quantity:float, unit:string}, url:?string}>
     */
    public function latestPricesByStore(User $user, CourseProduct $product, bool $usualOnly = false): array
    {
        $oldBefore = (new \DateTimeImmutable('today'))->modify('-' . $this->settingsRepository->forUser($user)->getPriceMaxAgeDays() . ' days');

        // Le dernier prix de chaque magasin est celui du releve des prix: le meme que dans le catalogue et la liste.
        $latest = [];
        foreach ($this->book->latest($user, [$product])['products'][(int) $product->getId()] ?? [] as $price) {
            $store = $price['store'];
            if (($usualOnly && !$store->isUsual()) || $store->getArchivedAt() !== null) {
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
                'url' => $price['url'],
            ];
        }

        // Au kilo ou au litre quand tous les magasins le permettent (tailles de paquet differentes), sinon a l'unite.
        $byReference = $latest !== [] && count(array_filter($latest, static fn (array $entry): bool => $entry['referencePrice'] !== null)) === count($latest);
        // Un prix ancien ne passe pas devant un prix recent, meme plus bas: il n'est peut-etre plus vrai.
        uasort($latest, static fn (array $a, array $b): int => [$a['old'], $byReference ? $a['referencePrice'] : $a['unitPrice']] <=> [$b['old'], $byReference ? $b['referencePrice'] : $b['unitPrice']]);

        return $latest;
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
     * Vue d'ensemble: pour chaque produit achete au moins deux fois, son premier et son dernier prix
     * normal, et l'ecart. Les plus fortes hausses d'abord.
     *
     * Deux achats ne se comparent que s'ils portent sur la meme chose, sinon l'ecart mesure un changement
     * de paquet et non de prix (des bonbons de 100 g puis de 1 kg ranges sous le meme produit: + 240 %):
     *  - meme enseigne et meme libelle de ticket (donc meme article, meme contenance): prix tel que vendu;
     *  - a defaut, prix au kilo ou au litre, quand il se lit sur chacun des deux tickets (article vendu au
     *    poids, ou contenance ecrite dans le libelle).
     * Un produit qui n'entre dans aucun des deux cas n'a pas d'ecart: il n'est pas rendu.
     *
     * @return list<array{product:CourseProduct, name:string, first:float, last:float, unit:string, basis:string, firstStore:?string, lastStore:?string, firstDate:\DateTimeInterface, lastDate:\DateTimeInterface, change:float, percent:float, purchases:int}>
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
            if ($change !== null) {
                $changes[] = $change;
            }
        }
        usort($changes, static fn (array $a, array $b): int => $b['percent'] <=> $a['percent']);

        return $changes;
    }

    /**
     * Ecart entre le premier et le dernier prix normal d'un produit, sur les achats donnes (regles de
     * priceChanges: meme enseigne et meme libelle, a defaut prix au kilo ou au litre lu sur les tickets).
     *
     * @param list<array<string, mixed>> $points achats d'un meme produit, du plus ancien au plus recent
     * @return array{product:CourseProduct, name:string, first:float, last:float, unit:string, basis:string, firstStore:?string, lastStore:?string, firstDate:\DateTimeInterface, lastDate:\DateTimeInterface, change:float, percent:float, purchases:int}|null
     */
    public function changeOf(array $points): ?array
    {
        if (count($points) < 2) {
            return null;
        }
        $article = static fn (array $point): ?string => $point['store'] !== null
            ? CourseChains::fold(self::chainOf($point['store'], (string) $point['storeName'])) . '|' . $point['unit'] . '|' . mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($point['label'])))
            : null;
        $measured = static fn (array $point): bool => $point['referencePrice'] !== null && ($point['unit'] !== CourseProduct::UNIT_PIECE || $point['contentFromLabel']);
        $last = end($points);
        // 1. Meme enseigne, meme libelle de ticket, meme unite de vente: le meme article.
        $key = $article($last);
        $same = $key !== null ? array_values(array_filter($points, static fn (array $point): bool => $article($point) === $key)) : [];
        $basis = 'article';
        $price = 'unitPrice';
        $unit = $last['unit'];
        if (count($same) < 2 && $measured($last)) {
            // 2. Au kilo ou au litre, lu sur chacun des tickets.
            $same = array_values(array_filter($points, static fn (array $point): bool => $measured($point) && $point['referenceUnit'] === $last['referenceUnit']));
            $basis = 'reference';
            $price = 'referencePrice';
            $unit = (string) $last['referenceUnit'];
        }
        // Deux lignes du meme jour (deux articles au meme libelle sur un ticket) ne font pas une evolution.
        if (count($same) < 2 || $same[0][$price] <= 0 || $same[0]['date']->format('Y-m-d') === $last['date']->format('Y-m-d')) {
            return null;
        }
        $first = $same[0];
        $change = round($last[$price] - $first[$price], 4);

        return [
            'product' => $last['product'],
            'name' => $this->encryption->decrypt($last['product']->getEncryptedName()),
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
        ];
    }

    /**
     * Panier type: les produits achetes dans au moins deux magasins, chiffres dans chaque magasin au
     * dernier prix normal connu. Seuls les produits presents dans TOUS les magasins compares entrent
     * dans le total, pour que les totaux se comparent.
     *
     * @return array{stores: list<array{store:CourseStore, storeName:string, total:float}>, products: list<array{name:string, prices:array<string, float>}>}
     */
    public function basketByStore(User $user): array
    {
        $prices = [];
        $names = [];
        $stores = [];
        foreach ($this->book->points($user) as $point) {
            $product = $point['product'];
            if ($product->getArchivedAt() !== null || $point['store'] === null || $point['store']->getArchivedAt() !== null || $point['unit'] !== CourseProduct::UNIT_PIECE) {
                continue;
            }
            $storeKey = $point['store']->getPublicId();
            $stores[$storeKey] = ['store' => $point['store'], 'storeName' => (string) $point['storeName']];
            // Les achats arrivent par date croissante: le dernier ecrase les precedents.
            $prices[$product->getId()][$storeKey] = $point['unitPrice'];
            $names[$product->getId()] = $this->encryption->decrypt($product->getEncryptedName());
        }

        // Les deux magasins qui partagent le plus de produits, puis les autres qui les ont tous.
        $common = array_filter($prices, static fn (array $byStore): bool => count($byStore) >= 2);
        if ($common === []) {
            return ['stores' => [], 'products' => []];
        }
        $counts = [];
        foreach ($common as $byStore) {
            foreach (array_keys($byStore) as $storeKey) {
                $counts[$storeKey] = ($counts[$storeKey] ?? 0) + 1;
            }
        }
        arsort($counts);
        $compared = array_slice(array_keys($counts), 0, 2);
        $basket = array_filter($common, static fn (array $byStore): bool => count(array_intersect_key($byStore, array_flip($compared))) === count($compared));
        foreach (array_keys($counts) as $storeKey) {
            if (!in_array($storeKey, $compared, true) && $basket !== [] && count(array_filter($basket, static fn (array $byStore): bool => isset($byStore[$storeKey]))) === count($basket)) {
                $compared[] = $storeKey;
            }
        }

        $rows = [];
        $totals = array_fill_keys($compared, 0.0);
        foreach ($basket as $productId => $byStore) {
            $row = ['name' => $names[$productId], 'prices' => []];
            foreach ($compared as $storeKey) {
                $row['prices'][$storeKey] = $byStore[$storeKey];
                $totals[$storeKey] += $byStore[$storeKey];
            }
            $rows[] = $row;
        }
        usort($rows, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));
        asort($totals);

        return [
            'stores' => array_map(static fn (string $storeKey): array => $stores[$storeKey] + ['total' => round($totals[$storeKey], 2), 'key' => $storeKey], array_keys($totals)),
            'products' => $rows,
        ];
    }

    /**
     * Produits le plus souvent achetes sur les six derniers mois, pour remplir vite une liste de courses.
     *
     * @param int[] $excludeIds identifiants des produits a laisser de cote (deja dans la liste)
     * @return list<array{product: CourseProduct, name: string, purchases: int}>
     */
    public function frequentProducts(User $user, int $limit, array $excludeIds = []): array
    {
        $since = new \DateTimeImmutable('-6 months');
        $counts = [];
        $products = [];
        foreach ($this->lineRepository->findConfirmedForUser($user) as $line) {
            $product = $line->getProduct();
            $date = $line->getReceipt()?->getPurchaseDate();
            if ($product === null || !$line->isProduct() || $product->getArchivedAt() !== null || $date === null || $date < $since || in_array($product->getId(), $excludeIds, true)) {
                continue;
            }
            $counts[$product->getId()] = ($counts[$product->getId()] ?? 0) + 1;
            $products[$product->getId()] = $product;
        }
        arsort($counts);

        $frequent = [];
        foreach (array_slice($counts, 0, $limit, true) as $id => $purchases) {
            if ($purchases >= 2) {
                $frequent[] = ['product' => $products[$id], 'name' => $this->encryption->decrypt($products[$id]->getEncryptedName()), 'purchases' => $purchases];
            }
        }

        return $frequent;
    }

    /**
     * Le catalogue range par nom usuel: pour chaque nom, ses articles (marque, contenance, libelles par
     * enseigne, dernier prix) et les enseignes ou il a ete achete. Les produits sans nom usuel (jamais
     * recherches, ou recherche peu assuree) sont rendus a part.
     *
     * @param CourseProduct[] $products produits actifs de l'utilisateur
     * @return array{groups: list<array<string, mixed>>, ungrouped: list<array<string, mixed>>}
     */
    public function catalogue(User $user, array $products): array
    {
        $oldBefore = (new \DateTimeImmutable('today'))->modify('-' . $this->settingsRepository->forUser($user)->getPriceMaxAgeDays() . ' days');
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
            if (!isset($byProduct[$id]['chains'][$chain]['last']) || $point['date'] >= $byProduct[$id]['chains'][$chain]['last']['date']) {
                $byProduct[$id]['chains'][$chain]['last'] = $point;
            }
            if ($byProduct[$id]['last'] === null || $point['date'] >= $byProduct[$id]['last']['date']) {
                $byProduct[$id]['last'] = $point;
            }
        }

        $article = function (CourseProduct $product) use ($byProduct): array {
            $data = $byProduct[(int) $product->getId()] ?? ['purchases' => 0, 'chains' => [], 'last' => null];
            $chains = [];
            foreach ($data['chains'] as $chain => $entry) {
                $chains[] = ['chain' => $chain, 'labels' => array_keys($entry['labels']), 'unitPrice' => $entry['last']['unitPrice'], 'unit' => $entry['last']['unit'], 'referencePrice' => $entry['last']['referencePrice'], 'referenceUnit' => $entry['last']['referenceUnit'], 'date' => $entry['last']['date']];
            }
            usort($chains, static fn (array $a, array $b): int => strcasecmp($a['chain'], $b['chain']));

            return [
                'product' => $product,
                'name' => $this->encryption->decrypt($product->getEncryptedName()),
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
            $groups[$key] ??= ['group' => $group, 'name' => $this->encryption->decrypt($group->getEncryptedName()), 'articles' => [], 'categories' => [], 'image' => null, 'picture' => $group->getPictureRef(), 'purchases' => 0, 'chains' => [], 'lastDate' => null];
            $groups[$key]['articles'][] = $entry;
            $groups[$key]['purchases'] += $entry['purchases'];
            // La photo envoyee a la main (du nom usuel, sinon d'un article) passe devant l'image d'Open Food Facts.
            $groups[$key]['picture'] ??= $product->getPictureRef();
            $groups[$key]['image'] ??= $product->getImageUrl();
            $category = $product->getCategory()?->getName() ?? 'Sans catégorie';
            $groups[$key]['categories'][$category] = ($groups[$key]['categories'][$category] ?? 0) + 1;
            foreach ($entry['chains'] as $chain) {
                // Par enseigne: le prix le plus bas parmi les articles du groupe, au kilo ou au litre quand il est connu.
                $price = $chain['referencePrice'] ?? $chain['unitPrice'];
                $unit = $chain['referencePrice'] !== null ? $chain['referenceUnit'] : $chain['unit'];
                // Un prix ancien ne l'emporte pas sur un prix recent, meme plus bas.
                $old = $chain['date'] < $oldBefore;
                $kept = $groups[$key]['chains'][$chain['chain']] ?? null;
                if ($kept === null || ($kept['unit'] === $unit && [$old, $price] < [$kept['old'], $kept['price']])) {
                    $groups[$key]['chains'][$chain['chain']] = ['chain' => $chain['chain'], 'price' => $price, 'unit' => $unit, 'date' => $chain['date'], 'old' => $old];
                }
            }
            if ($entry['lastDate'] !== null && ($groups[$key]['lastDate'] === null || $entry['lastDate'] > $groups[$key]['lastDate'])) {
                $groups[$key]['lastDate'] = $entry['lastDate'];
            }
        }
        foreach ($groups as &$group) {
            arsort($group['categories']);
            $group['category'] = (string) array_key_first($group['categories']);
            $chains = array_values($group['chains']);
            // Les prix ne se comparent que dans la meme unite: celle de la majorite des enseignes.
            $units = array_count_values(array_column($chains, 'unit'));
            arsort($units);
            $unit = (string) array_key_first($units);
            usort($chains, static fn (array $a, array $b): int => [$a['unit'] !== $unit, $a['old'], $a['price']] <=> [$b['unit'] !== $unit, $b['old'], $b['price']]);
            $group['chains'] = $chains;
            usort($group['articles'], static fn (array $a, array $b): int => $b['purchases'] <=> $a['purchases']);
        }
        unset($group);
        $groups = array_values($groups);
        usort($groups, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));
        usort($ungrouped, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return ['groups' => $groups, 'ungrouped' => $ungrouped];
    }

    /**
     * Evolution du prix normal de plusieurs produits (un nom usuel, ou un seul article), une courbe par
     * enseigne. Le prix est ramene au kilo ou au litre quand tous les achats le permettent; sinon il est a
     * l'unite, et seuls les achats dans l'unite la plus frequente entrent dans les courbes.
     *
     * @param CourseProduct[] $products
     * @return array{hasData: bool, unitLabel: string, byReference: bool, series: list<array{chain: string, slot: int, points: list<array{t: int, y: float, date: string, label: string}>}>, rows: list<array<string, mixed>>}
     */
    public function evolutionByChain(User $user, array $products): array
    {
        $points = [];
        $names = [];
        foreach ($this->book->points($user, $products) as $point) {
            if ($point['store'] !== null) {
                $points[] = $point + ['productName' => $names[(int) $point['product']->getId()] ??= $this->encryption->decrypt($point['product']->getEncryptedName())];
            }
        }
        if ($points === []) {
            return ['hasData' => false, 'unitLabel' => '', 'byReference' => false, 'series' => [], 'rows' => []];
        }
        $referenceUnits = array_unique(array_map(static fn (array $point): string => (string) $point['referenceUnit'], $points));
        $allReference = count(array_filter($points, static fn (array $point): bool => $point['referencePrice'] !== null)) === count($points) && count($referenceUnits) === 1;
        // L'unite retenue quand tout ne se ramene pas au kilo ou au litre: celle que le plus d'enseignes
        // utilisent (c'est elles qu'on compare), puis celle du plus grand nombre d'achats.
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

        $slots = $this->chainSlots($user);
        $series = [];
        $rows = [];
        foreach ($points as $point) {
            $chain = self::chainOf($point['store'], (string) $point['storeName']);
            $plotted = $byReference || $point['unit'] === $unit;
            if ($plotted) {
                $series[$chain] ??= ['chain' => $chain, 'slot' => $slots[mb_strtolower($chain)] ?? -1, 'points' => []];
                $series[$chain]['points'][] = [
                    't' => (int) $point['date']->format('U') * 1000,
                    'y' => round($byReference ? (float) $point['referencePrice'] : $point['unitPrice'], 4),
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
                'paid' => $point['paid'],
                'plotted' => $plotted,
            ];
        }
        $series = array_values($series);
        usort($series, static fn (array $a, array $b): int => [$a['slot'] < 0, $a['slot'], $a['chain']] <=> [$b['slot'] < 0, $b['slot'], $b['chain']]);

        return [
            'hasData' => true,
            'unitLabel' => CourseUnits::label($byReference ? (string) $referenceUnits[array_key_first($referenceUnits)] : $unit),
            'byReference' => $byReference,
            'series' => $series,
            'rows' => array_reverse($rows),
        ];
    }

    /**
     * Rang de couleur de chaque enseigne dans les graphiques, pour qu'une enseigne garde sa couleur d'un
     * graphique a l'autre. Huit couleurs au plus, donnees aux enseignes les plus frequentees: au-dela,
     * une enseigne est tracee en gris.
     *
     * @return array<string, int> rang (0 a 7) par nom d'enseigne en minuscules
     */
    public function chainSlots(User $user): array
    {
        if ($this->slots !== null) {
            return $this->slots;
        }
        // Les huit enseignes ou l'on achete le plus recoivent une couleur...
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
        // ...dans l'ordre ou elles sont entrees dans le catalogue, qui ne change pas avec le temps.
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
     * Tout ce qui a ete achete dans un magasin, d'apres les tickets confirmes: pour chaque produit, son
     * dernier prix normal dans ce magasin, et le dernier prix le plus bas releve dans un autre magasin
     * pour la comparaison (au kilo ou au litre quand les deux le permettent, sinon dans la meme unite).
     *
     * @return list<array{product:CourseProduct, name:string, category:?string, label:string, unitPrice:float, unit:string, promoUnitPrice:?float, date:\DateTimeInterface, old:bool, purchases:int, referencePrice:?float, referenceUnit:?string, elsewhere:?array{storeName:string, price:float, unit:string, date:\DateTimeInterface, difference:float, percent:float, byReference:bool}}>
     */
    public function storeCatalog(User $user, CourseStore $store): array
    {
        $oldBefore = (new \DateTimeImmutable('today'))->modify('-' . $this->settingsRepository->forUser($user)->getPriceMaxAgeDays() . ' days');

        // Dernier achat de chaque produit dans chaque magasin.
        $latest = [];
        $purchases = [];
        foreach ($this->book->points($user) as $point) {
            $product = $point['product'];
            if ($product->getArchivedAt() !== null || $point['store'] === null) {
                continue;
            }
            $productId = (int) $product->getId();
            $storeId = (int) $point['store']->getId();
            if ($point['store'] === $store) {
                $purchases[$productId] = ($purchases[$productId] ?? 0) + 1;
            }
            // Les achats arrivent par date croissante: le dernier de chaque magasin reste.
            $latest[$productId][$storeId] = $point;
        }

        $rows = [];
        foreach ($latest as $productId => $byStore) {
            $here = $byStore[(int) $store->getId()] ?? null;
            if ($here === null) {
                continue;
            }
            $elsewhere = null;
            foreach ($byStore as $storeId => $other) {
                if ($storeId === (int) $store->getId() || $other['store']->getArchivedAt() !== null) {
                    continue;
                }
                $byReference = $here['referencePrice'] !== null && $other['referencePrice'] !== null && $here['referenceUnit'] === $other['referenceUnit'];
                if (!$byReference && $here['unit'] !== $other['unit']) {
                    continue;
                }
                $mine = $byReference ? $here['referencePrice'] : $here['unitPrice'];
                $theirs = $byReference ? $other['referencePrice'] : $other['unitPrice'];
                if ($theirs <= 0 || ($elsewhere !== null && $theirs >= $elsewhere['price'])) {
                    continue;
                }
                $elsewhere = [
                    'storeName' => (string) $other['storeName'],
                    'price' => $theirs,
                    'unit' => $byReference ? (string) $here['referenceUnit'] : $here['unit'],
                    'date' => $other['date'],
                    'difference' => round($mine - $theirs, 4),
                    'percent' => round(($mine - $theirs) / $theirs * 100, 1),
                    'byReference' => $byReference,
                ];
            }
            $rows[] = [
                'product' => $here['product'],
                'name' => $this->encryption->decrypt($here['product']->getEncryptedName()),
                'category' => $here['product']->getCategory()?->getName(),
                'label' => $here['label'],
                'unitPrice' => $here['unitPrice'],
                'unit' => $here['unit'],
                'promoUnitPrice' => $here['discounted'] ? $here['paidUnitPrice'] : null,
                'date' => $here['date'],
                'old' => $here['date'] < $oldBefore,
                'purchases' => $purchases[$productId] ?? 1,
                'referencePrice' => $here['referencePrice'],
                'referenceUnit' => $here['referenceUnit'],
                'elsewhere' => $elsewhere,
            ];
        }
        usort($rows, static fn (array $a, array $b): int => [$a['category'] ?? 'zzz', mb_strtolower($a['name'])] <=> [$b['category'] ?? 'zzz', mb_strtolower($b['name'])]);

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
        ksort($chains);

        return array_values($chains);
    }

    /**
     * @return array{quantity: float, unit: string}|null
     */
    public function productContent(CourseProduct $product): ?array
    {
        return CoursePriceBook::productContent($product);
    }

    /**
     * Prix lu sur une ligne de ticket.
     *
     * @return array{date:\DateTimeInterface, store:?CourseStore, storeName:?string, label:string, unit:string, unitPrice:float, paidUnitPrice:float, discounted:bool, referencePrice:?float, referenceUnit:?string, content:?array{quantity:float, unit:string}, contentFromLabel:bool}|null
     */
    public function point(CourseReceiptLine $line, CourseProduct $product): ?array
    {
        $receipt = $line->getReceipt();
        $date = $receipt?->getPurchaseDate();
        // Meme calcul que pour le releve des prix: une ligne et le prix qu'on en garde ne peuvent pas diverger.
        $price = $receipt === null || $date === null || !$line->isProduct() ? null : CoursePriceObservationWriter::ticketPrice($line->getQuantity(), $line->getUnitPrice(), $line->getLineTotal(), $line->getDiscountAmount());
        if ($receipt === null || $date === null || $price === null) {
            return null;
        }
        $label = $this->encryption->decrypt($line->getEncryptedRawLabel());
        $store = $receipt->getStore();

        return [
            'date' => $date,
            'store' => $store,
            'storeName' => $store !== null ? $this->encryption->decrypt($store->getEncryptedName()) : null,
            'label' => $label,
            'unit' => $line->getUnit(),
            'unitPrice' => $price['unitPrice'],
            'paidUnitPrice' => $price['paidUnitPrice'],
            'discounted' => $price['discounted'],
        ] + CoursePriceBook::measure($label, $line->getUnit(), $price['unitPrice'], CoursePriceBook::productContent($product));
    }
}
