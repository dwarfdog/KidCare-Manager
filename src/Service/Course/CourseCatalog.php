<?php

namespace App\Service\Course;

use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\User;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseProductRepository;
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
 * Les prix viennent tous du releve des prix (App\Service\Course\CoursePriceBook), lu une fois par requete.
 */
final class CourseCatalog
{
    /** @var array<int, array<string, mixed>> */
    private array $built = [];

    public function __construct(
        private readonly CourseProductRepository $products,
        private readonly CoursePriceBook $book,
        private readonly CourseCategoryRepository $categories,
        private readonly CourseSubcategoryRepository $subcategories,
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
        $this->book->reset();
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

        // Achats de chaque article (nombre, date du dernier, libelles de ticket par enseigne).
        $stats = [];
        foreach ($this->book->points($user) as $point) {
            $product = $point['product'];
            $storeId = $point['store'] !== null ? (int) $point['store']->getId() : null;
            if ($product->getArchivedAt() !== null || $storeId === null || !isset($stores[$storeId])) {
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
        }
        // Dernier prix de chaque article dans chaque magasin: celui du releve des prix, le meme sur tous
        // les ecrans (ticket, offre saisie, prix du web, releve public: voir CoursePriceBook::latest()).
        $latest = $this->book->latest($user);
        $active = static fn (array $byStore): array => array_filter($byStore, static fn (int $storeId): bool => isset($stores[$storeId]), ARRAY_FILTER_USE_KEY);
        $prices = array_map($active, $latest['products']);
        $groupPrices = array_map($active, $latest['groups']);
        $content = static fn (CourseProduct $product): ?array => CoursePriceBook::productContent($product);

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
            // Sans nom usuel, l'article garde sa propre unite de comparaison (null = automatique).
            $compareUnit = $group !== null ? $group->getCompareUnit() : $entry['product']?->getCompareUnit();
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
                $article['reason'] = null;
                $reasonDate = null;
                foreach ($article['prices'] as $storeId => &$price) {
                    $price['compare'] = CourseUnits::compare($price['unitPrice'], $price['unit'], $price['content'], $price['count'], $compareUnit, $compareLabel);
                    // Le contenu ecrit sur le ticket passe devant celui de l'article: quand il est d'une autre famille
                    // que l'unite de comparaison (un poids pour une comparaison au litre), le prix ne se ramene pas.
                    if ($price['compare'] === null && ($price['contentFromLabel'] ?? false) && $price['unit'] === CourseProduct::UNIT_PIECE && $price['content'] !== null
                        && ($reasonDate === null || $price['date'] > $reasonDate)) {
                        $family = CourseUnits::family($price['content']['unit']);
                        if ($family !== null && (($compareUnit === CourseProduct::UNIT_L && $family === 'mass') || ($compareUnit === CourseProduct::UNIT_KG && $family === 'volume'))) {
                            $reasonDate = $price['date'];
                            $article['reason'] = sprintf(
                                'Le ticket indique %s (%s) : la comparaison est %s.',
                                $family === 'mass' ? 'un poids' : 'un volume',
                                CourseUnits::content($price['content']['quantity'], $price['content']['unit']),
                                $compareUnit === CourseProduct::UNIT_L ? 'au litre' : 'au kilo'
                            );
                        }
                    }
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
                // Un prix ancien ne l'emporte pas sur un prix recent, meme plus bas: il n'est peut-etre plus vrai.
                if ($candidate['old'] !== $current['old']) {
                    return !$candidate['old'];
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
            // Les prix recents d'abord: une enseigne dont le seul prix est ancien ne passe pas pour la moins chere.
            uasort($byChain, static fn (array $a, array $b): int => [!$a['comparable'], $a['old'], $a['comparable'] ? $a['compare']['price'] : $a['unitPrice']] <=> [!$b['comparable'], $b['old'], $b['comparable'] ? $b['compare']['price'] : $b['unitPrice']]);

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
            // Le prix paye en promotion, toujours avec son unite de vente: le prix affiche a cote peut etre au kilo.
            'promoText' => $price['promo'] !== null ? number_format((float) $price['promo'], 2, ',', ' ') . ' € / ' . ($price['unit'] === CourseProduct::UNIT_PIECE ? 'pièce' : CourseUnits::label($price['unit'])) : null,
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
        foreach ($this->book->points($user, $products) as $point) {
            $product = $point['product'];
            $storeId = $point['store'] !== null ? (int) $point['store']->getId() : null;
            if ($storeId === null) {
                continue;
            }
            $store = $catalog['stores'][$storeId] ?? ['name' => (string) $point['storeName'], 'chain' => CourseChains::of($point['store'], (string) $point['storeName']), 'chainKey' => '', 'country' => $point['store']->getCountry()];
            $compare = CourseUnits::compare($point['unitPrice'], $point['unit'], $point['content'], $product->getUnitCount(), $group !== null ? $group->getCompareUnit() : $product->getCompareUnit(), $group?->getCompareLabel());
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
                'paid' => $point['paid'],
                'quantity' => CourseUnits::quantity($point['quantity'], $point['unit']),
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
                // « p »: le prix paye quand le dernier ticket portait une remise (le prix affiche reste le prix normal).
                $chains[] = ['k' => $chainKey, 't' => $row['text'], 'c' => $row['comparable'], 'old' => $row['old'], 'src' => $row['source'], 'd' => $row['date']->format('d/m/Y')] + ($row['promoText'] !== null ? ['p' => $row['promoText']] : []);
            }
            $articles = [];
            // Autres ecritures du meme produit (noms des articles, libelles lus sur les tickets): la recherche de
            // l'ecran s'en sert pour retrouver « lait » en tapant ce qui est imprime sur le ticket.
            $aliases = [];
            foreach ($entry['articles'] as $article) {
                $articles[] = ['id' => $article['id'], 'name' => trim(($article['brand'] ?? '') . ' ' . $article['contentText']) ?: $article['name'], 'label' => $article['name']];
                foreach ([$article['name'], (string) $article['brand'], ...array_merge([], ...array_values($article['labels']))] as $alias) {
                    $alias = mb_substr(trim((string) $alias), 0, 60);
                    if ($alias !== '' && CourseChains::fold($alias) !== CourseChains::fold($entry['name'])) {
                        $aliases[CourseChains::fold($alias)] ??= $alias;
                    }
                }
            }
            $items[] = [
                'key' => $entry['key'],
                'name' => $entry['name'],
                'aliases' => array_slice(array_values($aliases), 0, 12),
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
