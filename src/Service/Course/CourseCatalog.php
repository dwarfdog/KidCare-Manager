<?php

namespace App\Service\Course;

use App\Entity\CourseCategory;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseDayPriceRepository;
use App\Repository\CourseExternalPriceRepository;
use App\Repository\CourseOfferRepository;
use App\Repository\CourseProductRepository;
use App\Repository\CourseReceiptLineRepository;
use App\Repository\CourseSettingsRepository;
use App\Repository\CourseStoreRepository;
use App\Repository\CourseSubcategoryRepository;
use App\Service\BankEncryptionService;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Le catalogue tel qu'on le lit pour preparer ses courses: des familles, leurs sous-categories, et dans
 * chacune les noms usuels ("Lait demi-écrémé 1 L") avec, pour chaque enseigne, le dernier prix connu
 * ramene a UNE unite de comparaison (kilo, litre, unite comptee ou piece).
 *
 * Un prix vient, du plus recent au plus ancien: d'une offre saisie valable aujourd'hui, d'un prix du
 * jour trouve sur le web, d'un ticket confirme, ou d'un releve public (Open Prices). Sa source et sa date
 * le suivent partout.
 *
 * Tout est calcule en une passe sur les lignes de ticket, une fois par requete.
 */
final class CourseCatalog
{
    /** @var array<int, array<string, mixed>> */
    private array $built = [];

    public function __construct(
        private readonly CourseProductRepository $products,
        private readonly CourseReceiptLineRepository $lines,
        private readonly CourseCategoryRepository $categories,
        private readonly CourseSubcategoryRepository $subcategories,
        private readonly CourseOfferRepository $offers,
        private readonly CourseDayPriceRepository $dayPrices,
        private readonly CourseExternalPriceRepository $publicPrices,
        private readonly CourseStoreRepository $stores,
        private readonly CourseSettingsRepository $settings,
        private readonly CourseChainRegistry $chains,
        private readonly CourseProductPriceAnalyticsService $analytics,
        private readonly BankEncryptionService $encryption,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    /** Oublie le catalogue calcule (apres une modification dans la meme requete). */
    public function reset(): void
    {
        $this->built = [];
    }

    /**
     * @return array{families: array<string, array<string, mixed>>, entries: array<string, array<string, mixed>>, stores: array<int, array<string, mixed>>, chains: array<string, array<string, mixed>>}
     */
    public function build(User $user): array
    {
        $userId = (int) $user->getId();
        if (isset($this->built[$userId])) {
            return $this->built[$userId];
        }
        $today = new \DateTimeImmutable('today');
        $oldBefore = $today->modify('-' . $this->settings->forUser($user)->getPriceMaxAgeDays() . ' days');
        $recentSince = $today->modify('-6 months');

        // Magasins et enseignes.
        $logos = $this->chains->logos($user);
        $slots = $this->analytics->chainSlots($user);
        $stores = [];
        $chains = [];
        foreach ($this->stores->findActiveForUser($user) as $store) {
            $name = $this->encryption->decrypt($store->getEncryptedName());
            $chain = CourseChains::of($store, $name);
            $key = CourseChains::fold($chain);
            $stores[(int) $store->getId()] = ['store' => $store, 'id' => $store->getPublicId(), 'name' => $name, 'chain' => $chain, 'chainKey' => $key, 'usual' => $store->isUsual(), 'country' => $store->getCountry()];
            $chains[$key] ??= ['key' => $key, 'name' => $chain, 'logo' => isset($logos[$key]) ? $this->picture($logos[$key]) : null, 'slot' => $slots[mb_strtolower($chain)] ?? -1, 'country' => $store->getCountry(), 'usual' => false];
            $chains[$key]['usual'] = $chains[$key]['usual'] || $store->isUsual();
        }

        // Dernier prix de chaque article dans chaque magasin, et libelles de ticket par enseigne.
        $prices = [];
        $stats = [];
        foreach ($this->lines->findConfirmedForUser($user) as $line) {
            $product = $line->getProduct();
            if ($product === null || $product->getArchivedAt() !== null) {
                continue;
            }
            $point = $this->analytics->point($line, $product);
            $storeId = $point !== null && $point['store'] !== null ? (int) $point['store']->getId() : null;
            if ($point === null || $storeId === null || !isset($stores[$storeId])) {
                continue;
            }
            $productId = (int) $product->getId();
            $stats[$productId] ??= ['purchases' => 0, 'recent' => 0, 'lastDate' => null, 'labels' => []];
            ++$stats[$productId]['purchases'];
            if ($point['date'] >= $recentSince) {
                ++$stats[$productId]['recent'];
            }
            if ($stats[$productId]['lastDate'] === null || $point['date'] > $stats[$productId]['lastDate']) {
                $stats[$productId]['lastDate'] = $point['date'];
            }
            $stats[$productId]['labels'][$stores[$storeId]['chainKey']][trim($point['label'])] = true;
            if (!isset($prices[$productId][$storeId]) || $point['date'] >= $prices[$productId][$storeId]['date']) {
                $prices[$productId][$storeId] = [
                    'storeId' => $storeId,
                    'unitPrice' => $point['unitPrice'],
                    'unit' => $point['unit'],
                    'content' => $point['content'],
                    'count' => $product->getUnitCount(),
                    'date' => $point['date'],
                    'source' => 'ticket',
                    'promo' => $point['discounted'] ? $point['paidUnitPrice'] : null,
                    'until' => null,
                    'label' => trim($point['label']),
                    'url' => null,
                ];
            }
        }
        $content = fn (CourseProduct $product): ?array => $this->analytics->productContent($product);
        foreach ($this->publicPrices->findBy(['user' => $user], ['observedOn' => 'ASC']) as $public) {
            $product = $public->getProduct();
            $storeId = $public->getStore() !== null ? (int) $public->getStore()->getId() : null;
            if ($product === null || $storeId === null || !isset($stores[$storeId]) || $public->isDiscounted()) {
                continue;
            }
            $existing = $prices[(int) $product->getId()][$storeId] ?? null;
            if ($existing === null || $public->getObservedOn() > $existing['date']) {
                $prices[(int) $product->getId()][$storeId] = ['storeId' => $storeId, 'unitPrice' => $public->getPrice(), 'unit' => CourseProduct::UNIT_PIECE, 'content' => $content($product), 'count' => $product->getUnitCount(), 'date' => $public->getObservedOn(), 'source' => 'public', 'promo' => null, 'until' => null, 'label' => '', 'url' => null];
            }
        }
        $groupPrices = [];
        foreach (array_reverse($this->dayPrices->findForUser($user)) as $day) {
            $storeId = $day->getStore() !== null ? (int) $day->getStore()->getId() : null;
            if ($storeId === null || !isset($stores[$storeId])) {
                continue;
            }
            $entry = ['storeId' => $storeId, 'unitPrice' => $day->getPrice(), 'unit' => $day->getUnit(), 'content' => $day->getContent(), 'count' => $day->getUnitCount(), 'date' => $day->getObservedOn(), 'source' => 'web', 'promo' => null, 'until' => null, 'label' => $day->getLabel(), 'url' => $day->getSourceUrl(), 'discounted' => $day->isDiscounted()];
            $product = $day->getProduct();
            if ($product !== null) {
                $entry['content'] ??= $content($product);
                $entry['count'] ??= $product->getUnitCount();
                $existing = $prices[(int) $product->getId()][$storeId] ?? null;
                if ($existing === null || $day->getObservedOn() >= $existing['date']) {
                    $prices[(int) $product->getId()][$storeId] = $entry;
                }
            } elseif ($day->getGroup() !== null) {
                $groupPrices[(int) $day->getGroup()->getId()][$storeId] = $entry;
            }
        }
        foreach ($this->offers->findActiveOn($user, $today) as $offer) {
            $product = $offer->getProduct();
            $storeId = $offer->getStore() !== null ? (int) $offer->getStore()->getId() : null;
            if ($product === null || $storeId === null || !isset($stores[$storeId])) {
                continue;
            }
            $prices[(int) $product->getId()][$storeId] = ['storeId' => $storeId, 'unitPrice' => $offer->getUnitPrice(), 'unit' => $offer->getUnit(), 'content' => $content($product), 'count' => $product->getUnitCount(), 'date' => $offer->getStartsOn(), 'source' => 'offer', 'promo' => null, 'until' => $offer->getEndsOn(), 'label' => '', 'url' => null];
        }

        // Familles et sous-categories.
        $families = [];
        foreach ($this->categories->findActiveForUser($user) as $category) {
            $families[$category->getPublicId()] = ['category' => $category, 'id' => $category->getPublicId(), 'name' => $category->getName(), 'icon' => $category->getIcon(), 'color' => $category->getColor(), 'subs' => [], 'count' => 0];
        }
        foreach ($this->subcategories->findActiveForUser($user) as $sub) {
            $familyId = $sub->getCategory()?->getPublicId();
            if ($familyId !== null && isset($families[$familyId])) {
                $families[$familyId]['subs'][$sub->getPublicId()] = ['sub' => $sub, 'id' => $sub->getPublicId(), 'name' => $sub->getName(), 'count' => 0];
            }
        }

        // Articles, regroupes par nom usuel.
        $entries = [];
        foreach ($this->products->findActiveForUser($user) as $product) {
            $productId = (int) $product->getId();
            $group = $product->getGroup() !== null && !$product->getGroup()->isArchived() ? $product->getGroup() : null;
            $key = $group !== null ? 'g' . $group->getPublicId() : 'p' . $product->getPublicId();
            $name = $this->encryption->decrypt($product->getEncryptedName());
            $entries[$key] ??= [
                'key' => $key,
                'group' => $group,
                'product' => $group === null ? $product : null,
                'name' => $group !== null ? $this->encryption->decrypt($group->getEncryptedName()) : $name,
                'named' => $group !== null,
                'articles' => [],
                'extra' => $group !== null ? ($groupPrices[(int) $group->getId()] ?? []) : [],
            ];
            $stat = $stats[$productId] ?? ['purchases' => 0, 'recent' => 0, 'lastDate' => null, 'labels' => []];
            $productContent = $content($product);
            $entries[$key]['articles'][] = [
                'product' => $product,
                'id' => $product->getPublicId(),
                'name' => $name,
                'brand' => $product->getEncryptedBrand() !== null ? $this->encryption->decrypt($product->getEncryptedBrand()) : null,
                'content' => $productContent,
                'contentText' => $productContent !== null ? CourseUnits::content($productContent['quantity'], $productContent['unit']) : '',
                'count' => $product->getUnitCount(),
                'contentSource' => $product->getContentSource(),
                'proposedContent' => $product->getProposedContent(),
                'proposedCount' => $product->getProposedCount(),
                'image' => $product->getPictureRef() !== null ? $this->picture($product->getPictureRef()) : $product->getImageUrl(),
                'purchases' => $stat['purchases'],
                'recent' => $stat['recent'],
                'lastDate' => $stat['lastDate'],
                'labels' => array_map(static fn (array $labels): array => array_keys($labels), $stat['labels']),
                'prices' => $prices[$productId] ?? [],
            ];
        }

        foreach ($entries as $key => &$entry) {
            $group = $entry['group'];
            $compareUnit = $group?->getCompareUnit();
            $compareLabel = $group?->getCompareLabel();

            // Famille et sous-categorie: celles de la majorite des articles.
            $familyVotes = [];
            $subVotes = [];
            foreach ($entry['articles'] as $article) {
                $category = $article['product']->getCategory();
                if ($category !== null && isset($families[$category->getPublicId()])) {
                    $familyVotes[$category->getPublicId()] = ($familyVotes[$category->getPublicId()] ?? 0) + 1;
                }
            }
            arsort($familyVotes);
            $familyId = $familyVotes !== [] ? (string) array_key_first($familyVotes) : null;
            foreach ($entry['articles'] as $article) {
                $sub = $article['product']->getSubcategory();
                if ($sub !== null && $familyId !== null && isset($families[$familyId]['subs'][$sub->getPublicId()])) {
                    $subVotes[$sub->getPublicId()] = ($subVotes[$sub->getPublicId()] ?? 0) + 1;
                }
            }
            arsort($subVotes);
            $subId = $subVotes !== [] ? (string) array_key_first($subVotes) : null;

            // Chaque prix ramene a l'unite de comparaison.
            $offers = [];
            $missing = 0;
            foreach ($entry['articles'] as &$article) {
                $article['missing'] = false;
                foreach ($article['prices'] as $storeId => &$price) {
                    $price['compare'] = CourseUnits::compare($price['unitPrice'], $price['unit'], $price['content'], $price['count'], $compareUnit, $compareLabel);
                    $price['old'] = $price['source'] !== 'offer' && $price['date'] < $oldBefore;
                    $price['article'] = $article['id'];
                    if ($price['compare'] === null) {
                        $article['missing'] = true;
                    }
                    $offers[] = $price;
                }
                unset($price);
                // Sans achat, l'article manque d'information des qu'on ne saurait pas ramener son prix a l'unite voulue.
                if ($article['prices'] === [] && $compareUnit !== null && CourseUnits::compare(1.0, $article['product']->getDefaultUnit(), $article['content'], $article['count'], $compareUnit, $compareLabel) === null) {
                    $article['missing'] = true;
                }
                $missing += $article['missing'] ? 1 : 0;
            }
            unset($article);
            foreach ($entry['extra'] as $price) {
                $price['compare'] = CourseUnits::compare($price['unitPrice'], $price['unit'], $price['content'], $price['count'], $compareUnit, $compareLabel);
                $price['old'] = $price['date'] < $oldBefore;
                $price['article'] = null;
                $offers[] = $price;
            }

            // Unite lue sur la fiche: celle du nom usuel, sinon celle de la majorite des prix.
            $unitVotes = [];
            foreach ($offers as $offer) {
                if ($offer['compare'] !== null) {
                    $unitVotes[$offer['compare']['unit'] . '|' . $offer['compare']['label']] = ($unitVotes[$offer['compare']['unit'] . '|' . $offer['compare']['label']] ?? 0) + 1;
                }
            }
            arsort($unitVotes);
            [$unit, $label] = $unitVotes !== [] ? explode('|', (string) array_key_first($unitVotes), 2) : [$compareUnit ?? CourseProduct::UNIT_PIECE, CourseUnits::label($compareUnit ?? CourseProduct::UNIT_PIECE)];
            if ($compareUnit === CourseProductGroup::COMPARE_UNIT) {
                $label = $compareLabel ?? 'unité';
            }

            // Par magasin puis par enseigne: le prix le plus bas dans l'unite de comparaison.
            $better = static function (?array $current, array $candidate) use ($unit): bool {
                $comparable = $candidate['compare'] !== null && $candidate['compare']['unit'] === $unit;
                if ($current === null) {
                    return true;
                }
                $currentComparable = $current['compare'] !== null && $current['compare']['unit'] === $unit;
                if ($comparable !== $currentComparable) {
                    return $comparable;
                }

                return $comparable ? $candidate['compare']['price'] < $current['compare']['price'] : $candidate['date'] > $current['date'];
            };
            $byStore = [];
            $byChain = [];
            foreach ($offers as $offer) {
                $offer['comparable'] = $offer['compare'] !== null && $offer['compare']['unit'] === $unit;
                $storeId = $offer['storeId'];
                $chainKey = $stores[$storeId]['chainKey'];
                if ($better($byStore[$storeId] ?? null, $offer)) {
                    $byStore[$storeId] = $offer;
                }
                if ($better($byChain[$chainKey] ?? null, $offer)) {
                    $byChain[$chainKey] = $offer;
                }
            }
            uasort($byChain, static fn (array $a, array $b): int => [!$a['comparable'], $a['comparable'] ? $a['compare']['price'] : $a['unitPrice']] <=> [!$b['comparable'], $b['comparable'] ? $b['compare']['price'] : $b['unitPrice']]);

            $purchases = array_sum(array_column($entry['articles'], 'purchases'));
            $recent = array_sum(array_column($entry['articles'], 'recent'));
            $lastDate = null;
            $image = $group?->getPictureRef() !== null ? $this->picture((string) $group->getPictureRef()) : null;
            foreach ($entry['articles'] as $article) {
                $image ??= $article['image'];
                if ($article['lastDate'] !== null && ($lastDate === null || $article['lastDate'] > $lastDate)) {
                    $lastDate = $article['lastDate'];
                }
            }
            usort($entry['articles'], static fn (array $a, array $b): int => [$b['purchases'], $a['name']] <=> [$a['purchases'], $b['name']]);

            $entry += [
                'family' => $familyId,
                'familyName' => $familyId !== null ? $families[$familyId]['name'] : 'Sans famille',
                'sub' => $subId,
                'subName' => $subId !== null ? $families[$familyId]['subs'][$subId]['name'] : null,
                'unit' => $unit,
                'unitLabel' => $label,
                'unitChosen' => $compareUnit !== null,
                'byStore' => $byStore,
                'byChain' => $byChain,
                'best' => $byChain !== [] && reset($byChain)['comparable'] ? array_key_first($byChain) : null,
                'purchases' => $purchases,
                'recent' => $recent,
                'lastDate' => $lastDate,
                'image' => $image,
                'missing' => $missing,
            ];
            unset($entry['extra']);
            if ($familyId !== null) {
                ++$families[$familyId]['count'];
                if ($subId !== null) {
                    ++$families[$familyId]['subs'][$subId]['count'];
                }
            }
        }
        unset($entry);
        uasort($entries, static fn (array $a, array $b): int => strcasecmp(CourseChains::fold($a['name']), CourseChains::fold($b['name'])));
        uasort($chains, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return $this->built[$userId] = ['families' => $families, 'entries' => $entries, 'stores' => $stores, 'chains' => $chains];
    }

    /** @return array<string, mixed>|null fiche d'un nom usuel ("g" + identifiant) ou d'un article sans nom usuel ("p" + identifiant) */
    public function entry(User $user, string $key): ?array
    {
        return $this->build($user)['entries'][$key] ?? null;
    }

    /** Cle de la fiche a laquelle appartient un article. */
    public function keyOf(CourseProduct $product): string
    {
        $group = $product->getGroup();

        return $group !== null && !$group->isArchived() ? 'g' . $group->getPublicId() : 'p' . $product->getPublicId();
    }

    /**
     * Prix d'une fiche par enseigne, prets a afficher, le moins cher d'abord.
     *
     * @param array<string, mixed> $entry
     * @return list<array<string, mixed>>
     */
    public function chainPrices(User $user, array $entry): array
    {
        $catalog = $this->build($user);
        $rows = [];
        foreach ($entry['byChain'] as $chainKey => $price) {
            $rows[] = $this->priceRow($price, $entry, $catalog) + ['chain' => $catalog['chains'][$chainKey]];
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $price
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $catalog
     * @return array<string, mixed>
     */
    public function priceRow(array $price, array $entry, array $catalog): array
    {
        $article = null;
        foreach ($entry['articles'] as $candidate) {
            if ($candidate['id'] === $price['article']) {
                $article = $candidate;
            }
        }
        $sold = number_format($price['unitPrice'], 2, ',', ' ') . ' €' . ($price['unit'] !== CourseProduct::UNIT_PIECE ? ' / ' . CourseUnits::label($price['unit']) : '');
        $size = $price['unit'] === CourseProduct::UNIT_PIECE && $price['content'] !== null ? CourseUnits::content($price['content']['quantity'], $price['content']['unit']) : '';
        // "1,60 € les 300 g", "18,95 € le lot de 40".
        $sizePhrase = $size === '' ? '' : (str_starts_with($size, 'lot') ? 'le ' : 'les ') . $size;

        return [
            'store' => $catalog['stores'][$price['storeId']],
            'comparable' => $price['comparable'] ?? ($price['compare'] !== null && $price['compare']['unit'] === $entry['unit']),
            'value' => $price['compare']['price'] ?? null,
            // Un prix qu'on ne sait pas ramener a l'unite de comparaison garde son unite de vente, dite en toutes lettres.
            'text' => $price['compare'] !== null ? CourseUnits::price($price['compare']['price'], $price['compare']['label']) : $sold . ($price['unit'] === CourseProduct::UNIT_PIECE ? ' / pièce' : ''),
            'sold' => $sold,
            'size' => $size,
            'sizePhrase' => $sizePhrase,
            'date' => $price['date'],
            'old' => $price['old'],
            'source' => $price['source'],
            'until' => $price['until'],
            'promo' => $price['promo'],
            'url' => $price['url'],
            'label' => $price['label'],
            'article' => $article,
            'articleText' => $article !== null ? trim(($article['brand'] ?? '') . ' ' . $article['contentText']) : ($price['source'] === 'web' ? $price['label'] : ''),
        ];
    }

    /**
     * Evolution du prix d'une fiche, une courbe par enseigne, dans son unite de comparaison. Un achat
     * qui ne peut pas y etre ramene (contenance inconnue) reste dans le tableau, sans point sur la courbe.
     *
     * @param array<string, mixed> $entry
     * @return array{hasData: bool, unitLabel: string, series: list<array{chain: string, slot: int, points: list<array{t: int, y: float, date: string, label: string}>}>, rows: list<array<string, mixed>>, skipped: int, points: int}
     */
    public function history(User $user, array $entry): array
    {
        $catalog = $this->build($user);
        $group = $entry['group'];
        $products = array_map(static fn (array $article): CourseProduct => $article['product'], $entry['articles']);
        $series = [];
        $rows = [];
        $skipped = 0;
        foreach ($this->lines->findConfirmedForProducts($user, $products) as $line) {
            $product = $line->getProduct();
            $point = $product !== null ? $this->analytics->point($line, $product) : null;
            $storeId = $point !== null && $point['store'] !== null ? (int) $point['store']->getId() : null;
            if ($product === null || $point === null || $storeId === null) {
                continue;
            }
            $store = $catalog['stores'][$storeId] ?? ['name' => (string) $point['storeName'], 'chain' => CourseChains::of($point['store'], (string) $point['storeName']), 'chainKey' => '', 'country' => $point['store']->getCountry()];
            $compare = CourseUnits::compare($point['unitPrice'], $point['unit'], $point['content'], $product->getUnitCount(), $group?->getCompareUnit(), $group?->getCompareLabel());
            $plotted = $compare !== null && $compare['unit'] === $entry['unit'];
            $skipped += $plotted ? 0 : 1;
            $name = $this->encryption->decrypt($product->getEncryptedName());
            if ($plotted) {
                $series[$store['chain']] ??= ['chain' => $store['chain'], 'slot' => $catalog['chains'][$store['chainKey']]['slot'] ?? -1, 'points' => []];
                $series[$store['chain']]['points'][] = ['t' => (int) $point['date']->format('U') * 1000, 'y' => round($compare['price'], 4), 'date' => $point['date']->format('d/m/Y'), 'label' => $name];
            }
            $rows[] = [
                'date' => $point['date'],
                'chain' => $store['chain'],
                'store' => $store['name'],
                'country' => $store['country'],
                'product' => $name,
                'label' => $point['label'],
                'sold' => number_format($point['unitPrice'], 2, ',', ' ') . ' €' . ($point['unit'] !== CourseProduct::UNIT_PIECE ? ' / ' . CourseUnits::label($point['unit']) : ''),
                'compare' => $compare !== null ? CourseUnits::price($compare['price'], $compare['label']) : null,
                'plotted' => $plotted,
                'discounted' => $point['discounted'],
                'paid' => $line->getPaidAmount(),
                'quantity' => CourseUnits::quantity($line->getQuantity(), $line->getUnit()),
            ];
        }
        foreach ($series as &$one) {
            usort($one['points'], static fn (array $a, array $b): int => $a['t'] <=> $b['t']);
        }
        unset($one);
        $series = array_values($series);
        usort($series, static fn (array $a, array $b): int => [$a['slot'] < 0, $a['slot'], $a['chain']] <=> [$b['slot'] < 0, $b['slot'], $b['chain']]);
        usort($rows, static fn (array $a, array $b): int => $b['date'] <=> $a['date']);

        return ['hasData' => $series !== [], 'unitLabel' => $entry['unitLabel'], 'series' => $series, 'rows' => $rows, 'skipped' => $skipped, 'points' => array_sum(array_map(static fn (array $one): int => count($one['points']), $series))];
    }

    /**
     * Le catalogue pour l'ecran de preparation: familles, sous-categories et fiches, en donnees legeres
     * que la page filtre sans retour au serveur.
     *
     * @return array{families: list<array<string, mixed>>, items: list<array<string, mixed>>, chains: list<array<string, mixed>>}
     */
    public function clientData(User $user): array
    {
        $catalog = $this->build($user);
        $families = [];
        foreach ($catalog['families'] as $family) {
            if ($family['count'] === 0) {
                continue;
            }
            $subs = [];
            foreach ($family['subs'] as $sub) {
                if ($sub['count'] > 0) {
                    $subs[] = ['id' => $sub['id'], 'name' => $sub['name'], 'count' => $sub['count']];
                }
            }
            $families[] = ['id' => $family['id'], 'name' => $family['name'], 'icon' => $family['icon'], 'color' => $family['color'], 'count' => $family['count'], 'subs' => $subs];
        }
        usort($families, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        $items = [];
        foreach ($catalog['entries'] as $entry) {
            $chains = [];
            foreach ($entry['byChain'] as $chainKey => $price) {
                if (!$catalog['chains'][$chainKey]['usual']) {
                    continue;
                }
                $row = $this->priceRow($price, $entry, $catalog);
                $chains[] = ['k' => $chainKey, 't' => $row['text'], 'c' => $row['comparable'], 'old' => $row['old'], 'src' => $row['source'], 'd' => $row['date']->format('d/m/Y')];
            }
            $articles = [];
            foreach ($entry['articles'] as $article) {
                $articles[] = ['id' => $article['id'], 'name' => trim(($article['brand'] ?? '') . ' ' . $article['contentText']) ?: $article['name'], 'label' => $article['name']];
            }
            $items[] = [
                'key' => $entry['key'],
                'name' => $entry['name'],
                'fold' => CourseChains::fold($entry['name'] . ' ' . implode(' ', array_map(static fn (array $article): string => (string) $article['brand'], $entry['articles']))),
                'named' => $entry['named'],
                'family' => $entry['family'],
                'sub' => $entry['sub'],
                'image' => $entry['image'],
                'unit' => $entry['unitLabel'],
                'unitCode' => $entry['unit'],
                'weighed' => in_array($entry['unit'], [CourseProduct::UNIT_KG, CourseProduct::UNIT_L], true) && count(array_filter($entry['articles'], static fn (array $article): bool => $article['product']->getDefaultUnit() !== CourseProduct::UNIT_PIECE)) === count($entry['articles']),
                'chains' => $chains,
                'purchases' => $entry['purchases'],
                'recent' => $entry['recent'],
                'missing' => $entry['missing'],
                'articles' => $articles,
            ];
        }

        return ['families' => $families, 'items' => $items, 'chains' => array_values(array_map(static fn (array $chain): array => ['k' => $chain['key'], 'name' => $chain['name'], 'logo' => $chain['logo'], 'usual' => $chain['usual']], $catalog['chains']))];
    }

    private function picture(string $ref): string
    {
        return $this->urls->generate('app_courses_picture', ['publicId' => $ref]);
    }
}
