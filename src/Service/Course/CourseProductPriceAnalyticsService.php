<?php

namespace App\Service\Course;

use App\Entity\CourseProduct;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Repository\CourseExternalPriceRepository;
use App\Repository\CourseOfferRepository;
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
        private readonly CourseOfferRepository $offerRepository,
        private readonly CourseSettingsRepository $settingsRepository,
        private readonly CourseExternalPriceRepository $externalPriceRepository,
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
        $lines = $this->lineRepository->findConfirmedForProduct($user, $product);

        $labels = [];
        $prices = [];
        $rows = [];
        $referenceUnit = null;
        foreach ($lines as $line) {
            $point = $this->point($line, $product);
            if ($point === null) {
                continue;
            }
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
                'quantity' => $line->getQuantity(),
                'lineTotal' => $line->getLineTotal(),
                'paid' => $line->getPaidAmount(),
            ];
        }

        return ['labels' => $labels, 'prices' => $prices, 'rows' => $rows, 'hasData' => $rows !== [], 'referenceUnit' => $referenceUnit];
    }

    /**
     * Dernier prix connu par magasin pour un produit, le moins cher d'abord. Une offre valable
     * aujourd'hui passe devant le prix du ticket.
     *
     * @param bool $usualOnly ne garder que les magasins d'habitude
     *
     * @return array<string, array{store:CourseStore, storeName:string, unitPrice:float, unit:string, date:\DateTimeInterface, old:bool, source:string, offerUntil:?\DateTimeInterface, promoUnitPrice:?float, referencePrice:?float, referenceUnit:?string, content:?array{quantity:float, unit:string}}>
     */
    public function latestPricesByStore(User $user, CourseProduct $product, bool $usualOnly = false): array
    {
        $today = new \DateTimeImmutable('today');
        $oldBefore = $today->modify('-' . $this->settingsRepository->forUser($user)->getPriceMaxAgeDays() . ' days');

        $latest = [];
        foreach ($this->lineRepository->findConfirmedForProduct($user, $product) as $line) {
            $point = $this->point($line, $product);
            if ($point === null || $point['store'] === null || ($usualOnly && !$point['store']->isUsual()) || $point['store']->getArchivedAt() !== null) {
                continue;
            }
            $key = $point['store']->getPublicId();
            if (!isset($latest[$key]) || $point['date'] >= $latest[$key]['date']) {
                $latest[$key] = [
                    'store' => $point['store'],
                    'storeName' => (string) $point['storeName'],
                    'unitPrice' => $point['unitPrice'],
                    'unit' => $point['unit'],
                    'date' => $point['date'],
                    'old' => $point['date'] < $oldBefore,
                    'source' => 'ticket',
                    'offerUntil' => null,
                    'promoUnitPrice' => $point['discounted'] ? $point['paidUnitPrice'] : null,
                    'referencePrice' => $point['referencePrice'],
                    'referenceUnit' => $point['referenceUnit'],
                    'content' => $point['content'],
                ];
            }
        }

        foreach ($this->offerRepository->findActiveOn($user, $today) as $offer) {
            $store = $offer->getStore();
            if ($offer->getProduct() !== $product || $store === null || ($usualOnly && !$store->isUsual()) || $store->getArchivedAt() !== null) {
                continue;
            }
            $content = $this->productContent($product);
            $reference = CourseUnits::reference($offer->getUnitPrice(), $offer->getUnit(), $content);
            $latest[$store->getPublicId()] = [
                'store' => $store,
                'storeName' => $this->encryption->decrypt($store->getEncryptedName()),
                'unitPrice' => $offer->getUnitPrice(),
                'unit' => $offer->getUnit(),
                'date' => $offer->getStartsOn(),
                'old' => false,
                'source' => 'offer',
                'offerUntil' => $offer->getEndsOn(),
                'promoUnitPrice' => null,
                'referencePrice' => $reference['price'] ?? null,
                'referenceUnit' => $reference['unit'] ?? null,
                'content' => $content,
            ];
        }

        // Prix public (Open Prices) pour un magasin d'habitude ou l'on n'a ni ticket ni offre: mieux
        // qu'aucun prix, mais releve par d'autres, donc signale comme tel.
        foreach ($this->externalPriceRepository->findForProduct($user, $product) as $public) {
            $store = $public->getStore();
            if ($store === null || $public->isDiscounted() || isset($latest[$store->getPublicId()]) || ($usualOnly && !$store->isUsual()) || $store->getArchivedAt() !== null) {
                continue;
            }
            $content = $this->productContent($product);
            $reference = CourseUnits::reference($public->getPrice(), CourseProduct::UNIT_PIECE, $content);
            $latest[$store->getPublicId()] = [
                'store' => $store,
                'storeName' => $this->encryption->decrypt($store->getEncryptedName()),
                'unitPrice' => $public->getPrice(),
                'unit' => CourseProduct::UNIT_PIECE,
                'date' => $public->getObservedOn(),
                'old' => $public->getObservedOn() < $oldBefore,
                'source' => 'public',
                'offerUntil' => null,
                'promoUnitPrice' => null,
                'referencePrice' => $reference['price'] ?? null,
                'referenceUnit' => $reference['unit'] ?? null,
                'content' => $content,
            ];
        }

        // Au kilo ou au litre quand tous les magasins le permettent (tailles de paquet differentes), sinon a l'unite.
        $byReference = $latest !== [] && count(array_filter($latest, static fn (array $entry): bool => $entry['referencePrice'] !== null)) === count($latest);
        uasort($latest, static fn (array $a, array $b): int => $byReference ? $a['referencePrice'] <=> $b['referencePrice'] : $a['unitPrice'] <=> $b['unitPrice']);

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
        foreach ($this->externalPriceRepository->findForProduct($user, $product) as $public) {
            $store = $public->getStore();
            $rows[] = [
                'price' => $public->getPrice(),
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
     * @return list<array{product:CourseProduct, name:string, first:float, last:float, unit:string, firstDate:\DateTimeInterface, lastDate:\DateTimeInterface, change:float, percent:float, purchases:int}>
     */
    public function priceChanges(User $user): array
    {
        $byProduct = [];
        foreach ($this->lineRepository->findConfirmedForUser($user) as $line) {
            $product = $line->getProduct();
            if ($product === null || !$line->isProduct() || $product->getArchivedAt() !== null) {
                continue;
            }
            $point = $this->point($line, $product);
            if ($point !== null) {
                $byProduct[$product->getId()][] = $point + ['product' => $product];
            }
        }

        $changes = [];
        foreach ($byProduct as $points) {
            // Seuls les achats dans la meme unite se comparent (piece avec piece, kilo avec kilo).
            $last = end($points);
            $same = array_values(array_filter($points, static fn (array $point): bool => $point['unit'] === $last['unit']));
            if (count($same) < 2 || $same[0]['unitPrice'] <= 0) {
                continue;
            }
            $first = $same[0];
            $change = round($last['unitPrice'] - $first['unitPrice'], 4);
            $changes[] = [
                'product' => $last['product'],
                'name' => $this->encryption->decrypt($last['product']->getEncryptedName()),
                'first' => $first['unitPrice'],
                'last' => $last['unitPrice'],
                'unit' => $last['unit'],
                'firstDate' => $first['date'],
                'lastDate' => $last['date'],
                'change' => $change,
                'percent' => round($change / $first['unitPrice'] * 100, 1),
                'purchases' => count($same),
            ];
        }
        usort($changes, static fn (array $a, array $b): int => $b['percent'] <=> $a['percent']);

        return $changes;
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
        foreach ($this->lineRepository->findConfirmedForUser($user) as $line) {
            $product = $line->getProduct();
            if ($product === null || !$line->isProduct() || $product->getArchivedAt() !== null) {
                continue;
            }
            $point = $this->point($line, $product);
            if ($point === null || $point['store'] === null || $point['store']->getArchivedAt() !== null || $point['unit'] !== CourseProduct::UNIT_PIECE) {
                continue;
            }
            $storeKey = $point['store']->getPublicId();
            $stores[$storeKey] = ['store' => $point['store'], 'storeName' => (string) $point['storeName']];
            // Les lignes arrivent par date croissante: la derniere ecrase les precedentes.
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
        $byProduct = [];
        foreach ($this->lineRepository->findConfirmedForUser($user) as $line) {
            $product = $line->getProduct();
            if ($product === null || $product->getArchivedAt() !== null) {
                continue;
            }
            $point = $this->point($line, $product);
            if ($point === null || $point['store'] === null) {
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
            $groups[$key] ??= ['group' => $group, 'name' => $this->encryption->decrypt($group->getEncryptedName()), 'articles' => [], 'categories' => [], 'image' => null, 'purchases' => 0, 'chains' => [], 'lastDate' => null];
            $groups[$key]['articles'][] = $entry;
            $groups[$key]['purchases'] += $entry['purchases'];
            $groups[$key]['image'] ??= $product->getImageUrl();
            $category = $product->getCategory()?->getName() ?? 'Sans catégorie';
            $groups[$key]['categories'][$category] = ($groups[$key]['categories'][$category] ?? 0) + 1;
            foreach ($entry['chains'] as $chain) {
                // Par enseigne: le prix le plus bas parmi les articles du groupe, au kilo ou au litre quand il est connu.
                $price = $chain['referencePrice'] ?? $chain['unitPrice'];
                $unit = $chain['referencePrice'] !== null ? $chain['referenceUnit'] : $chain['unit'];
                if (!isset($groups[$key]['chains'][$chain['chain']]) || ($groups[$key]['chains'][$chain['chain']]['unit'] === $unit && $price < $groups[$key]['chains'][$chain['chain']]['price'])) {
                    $groups[$key]['chains'][$chain['chain']] = ['chain' => $chain['chain'], 'price' => $price, 'unit' => $unit, 'date' => $chain['date']];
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
            usort($chains, static fn (array $a, array $b): int => [$a['unit'] !== $unit, $a['price']] <=> [$b['unit'] !== $unit, $b['price']]);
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
        foreach ($products as $product) {
            foreach ($this->lineRepository->findConfirmedForProduct($user, $product) as $line) {
                $point = $this->point($line, $product);
                if ($point !== null && $point['store'] !== null) {
                    $points[] = $point + ['productName' => $this->encryption->decrypt($product->getEncryptedName()), 'quantity' => $line->getQuantity(), 'paid' => $line->getPaidAmount()];
                }
            }
        }
        if ($points === []) {
            return ['hasData' => false, 'unitLabel' => '', 'byReference' => false, 'series' => [], 'rows' => []];
        }
        usort($points, static fn (array $a, array $b): int => $a['date'] <=> $b['date']);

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
        foreach ($this->lineRepository->findConfirmedForUser($user) as $line) {
            $product = $line->getProduct();
            if ($product === null || $product->getArchivedAt() !== null) {
                continue;
            }
            $point = $this->point($line, $product);
            if ($point === null || $point['store'] === null) {
                continue;
            }
            $productId = (int) $product->getId();
            $storeId = (int) $point['store']->getId();
            if ($point['store'] === $store) {
                $purchases[$productId] = ($purchases[$productId] ?? 0) + 1;
            }
            if (!isset($latest[$productId][$storeId]) || $point['date'] >= $latest[$productId][$storeId]['date']) {
                $latest[$productId][$storeId] = $point + ['product' => $product];
            }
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
        return $product->getPackageQuantity() !== null && $product->getContentUnit() !== null && $product->getPackageQuantity() > 0
            ? ['quantity' => (float) $product->getPackageQuantity(), 'unit' => $product->getContentUnit()]
            : null;
    }

    /**
     * Prix lu sur une ligne de ticket.
     *
     * @return array{date:\DateTimeInterface, store:?CourseStore, storeName:?string, label:string, unit:string, unitPrice:float, paidUnitPrice:float, discounted:bool, referencePrice:?float, referenceUnit:?string, content:?array{quantity:float, unit:string}}|null
     */
    public function point(CourseReceiptLine $line, CourseProduct $product): ?array
    {
        $receipt = $line->getReceipt();
        $date = $receipt?->getPurchaseDate();
        $quantity = $line->getQuantity();
        if ($receipt === null || $date === null || !$line->isProduct() || $quantity <= 0) {
            return null;
        }
        $unitPrice = $line->getUnitPrice() ?? round($line->getLineTotal() / $quantity, 4);
        if ($unitPrice <= 0) {
            return null;
        }
        $label = $this->encryption->decrypt($line->getEncryptedRawLabel());
        // La contenance ecrite sur le ticket de ce magasin passe devant celle du produit: le meme
        // produit peut etre vendu en paquets de tailles differentes d'un magasin a l'autre.
        $content = CourseContentParser::parse($label) ?? $this->productContent($product);
        $reference = CourseUnits::reference($unitPrice, $line->getUnit(), $content);
        $store = $receipt->getStore();

        return [
            'date' => $date,
            'store' => $store,
            'storeName' => $store !== null ? $this->encryption->decrypt($store->getEncryptedName()) : null,
            'label' => $label,
            'unit' => $line->getUnit(),
            'unitPrice' => $unitPrice,
            'paidUnitPrice' => round($line->getPaidAmount() / $quantity, 4),
            'discounted' => $line->getDiscountAmount() > 0,
            'referencePrice' => $reference['price'] ?? null,
            'referenceUnit' => $reference['unit'] ?? null,
            'content' => $content,
        ];
    }
}
