<?php

namespace App\Service\Course;

use App\Entity\CoursePicture;
use App\Entity\CoursePriceObservation;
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
use Symfony\Contracts\Service\ResetInterface;

/**
 * Le catalogue lu pour la preparation des courses: des familles, leurs sous-categories, et dans
 * chacune les types de produit (« Mimolette », « Œufs ») avec, pour chaque enseigne, le dernier prix connu
 * ramene a une seule unite de comparaison (kilo, litre, ou unite: oeuf, rouleau, piece...).
 *
 * Familles et sous-categories sont rendues dans l'ordre commun (App\Service\Course\CourseOrder).
 *
 * Un prix vient d'une offre saisie valable aujourd'hui, d'un ticket confirme, d'un prix vu en rayon, d'un prix du
 * jour trouve sur le web, ou d'un releve public (Open Prices): le plus recent est montre. Sa source et sa date
 * le suivent partout.
 *
 * Les prix viennent tous du releve des prix (App\Service\Course\CoursePriceBook), lu une fois par requete.
 */
final class CourseCatalog implements ResetInterface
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
        private readonly CourseArticles $articleNames,
        private readonly CourseVariants $variants,
    ) {
    }

    /** Oublie le catalogue calcule (apres une modification dans la meme requete). */
    public function reset(): void
    {
        $this->built = [];
        $this->book->reset();
    }

    /**
     * Lit le catalogue et chiffre une liste en supposant que des prix du web comptent ou non
     * (CoursePriceBook::assume()), puis revient aux prix normaux. $counts: par identifiant de prix; null: sans aucun
     * prix du web.
     *
     * @template T
     *
     * @param array<int, bool>|null $counts
     * @param callable(): T         $do
     *
     * @return T
     */
    public function assuming(?array $counts, callable $do): mixed
    {
        return $this->reading($do, fn () => $this->book->assume($counts, $counts === null));
    }

    /**
     * CoursePriceBook::offerStarts().
     *
     * @param array{types: list<int>, products: list<int>}|null $only
     *
     * @return list<string>
     */
    public function offerStarts(User $user, ?array $only = null): array
    {
        return $this->book->offerStarts($user, $only);
    }

    /**
     * Lit le catalogue et chiffre une liste comme si ce jour etait aujourd'hui: les offres finies n'y comptent pas.
     *
     * @template T
     *
     * @param callable(): T $do
     *
     * @return T
     */
    public function onDay(\DateTimeImmutable $day, callable $do): mixed
    {
        return $this->reading($do, fn () => $this->book->assume(null, true, $day));
    }

    /**
     * @template T
     *
     * @param callable(): T    $do
     * @param callable(): void $assume
     *
     * @return T
     */
    private function reading(callable $do, callable $assume): mixed
    {
        $built = $this->built;
        $this->built = [];
        $assume();
        try {
            return $do();
        } finally {
            $this->book->assume(null);
            $this->built = $built;
        }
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
        $today = $this->book->today();
        $oldBefore = $today->modify('-' . $this->settings->forUser($user)->getPriceMaxAgeDays() . ' days');
        $recentSince = CourseHabit::since($today);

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
            $chains[$key] ??= ['key' => $key, 'name' => $chain, 'logo' => $this->picture($logos[$key] ?? null), 'slot' => $slots[mb_strtolower($chain)] ?? -1, 'country' => $store->getCountry(), 'usual' => false];
            $chains[$key]['usual'] = $chains[$key]['usual'] || $store->isUsual();
        }

        // Achats de chaque article (nombre, date du dernier, libelles de ticket par enseigne).
        $stats = [];
        $history = [];
        $bought = [];
        foreach ($this->book->points($user) as $order => $point) {
            $product = $point['product'];
            // Dernier achat (tickets confirmes, du plus ancien au plus recent), magasin connu ou non: comment il a ete
            // vendu.
            $bought[(int) $product->getId()] = ['date' => $point['date'], 'order' => $order, 'unit' => $point['unit']];
            $storeId = $point['store'] !== null ? (int) $point['store']->getId() : null;
            if ($product->getArchivedAt() !== null || $storeId === null) {
                continue;
            }
            $productId = (int) $product->getId();
            $stats[$productId] ??= ['purchases' => 0, 'recentDays' => [], 'lastDate' => null, 'labels' => []];
            ++$stats[$productId]['purchases'];
            if ($point['date'] >= $recentSince) {
                // Plusieurs lignes le meme jour: un seul jour d'achat (CourseHabit).
                $stats[$productId]['recentDays'][$point['date']->format('Y-m-d')] = true;
            }
            if ($stats[$productId]['lastDate'] === null || $point['date'] > $stats[$productId]['lastDate']) {
                $stats[$productId]['lastDate'] = $point['date'];
            }
            // Un magasin archive garde ses achats dans le compte; ses libelles et ses prix ne servent plus.
            if (!isset($stores[$storeId])) {
                continue;
            }
            $stats[$productId]['labels'][$stores[$storeId]['chainKey']][trim($point['label'])] = true;
            // Prix confirme (« Prix à vérifier »): ses achats, pour savoir a quel prix il l'a ete et ce qu'il est
            // devenu.
            if ($product->getPriceCheckedAt() !== null) {
                $history[$productId][] = ['storeId' => $storeId, 'source' => 'ticket', 'promo' => $point['discounted'] ? $point['paidUnitPrice'] : null]
                    + array_intersect_key($point, array_flip(['unitPrice', 'unit', 'content', 'contentSource', 'count', 'date', 'lineId']));
            }
        }
        $confirmedAt = $history !== [] ? $this->book->confirmedAt(array_values(array_filter(array_column(array_merge(...$history), 'lineId')))) : [];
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

        // Articles, regroupes par type de produit.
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
            $stat = $stats[$productId] ?? ['purchases' => 0, 'recentDays' => [], 'lastDate' => null, 'labels' => []];
            $productContent = $content($product);
            $brand = $this->articleNames->brand($product);
            $precision = $this->articleNames->precision($product);
            // « 6 × 1,15 l », « 12 œufs », « 250 g »: le contenu du paquet, dit comme partout.
            $pack = CourseUnits::pack($product->getUnitCount(), $productContent['quantity'] ?? null, $productContent['unit'] ?? null, $group !== null ? $group->getCompareLabel() : $product->getCompareLabel());
            $entries[$key]['articles'][] = [
                'product' => $product,
                'id' => $product->getPublicId(),
                'name' => $name,
                'brand' => $brand,
                'precision' => $precision,
                // « Marque · précision · contenu »: le nom de l'article, le meme sur tous les ecrans.
                'label' => CourseUnits::article($brand, $precision, $pack, $name),
                'content' => $productContent,
                'contentText' => $pack,
                'count' => $product->getUnitCount(),
                'contentSource' => $product->getContentSource(),
                'proposedContent' => $product->getProposedContent(),
                'proposedCount' => $product->getProposedCount(),
                'image' => $this->picture($product->getPictureRef()) ?? $product->getImageUrl(),
                'purchases' => $stat['purchases'],
                // Jours d'achat differents des derniers mois, leur nombre, et « habituel » ou non (CourseHabit).
                'recentDays' => $stat['recentDays'],
                'recent' => count($stat['recentDays']),
                'usual' => CourseHabit::isUsual(count($stat['recentDays'])),
                'lastDate' => $stat['lastDate'],
                'bought' => $bought[$productId] ?? null,
                'labels' => array_map(static fn (array $labels): array => array_keys($labels), $stat['labels']),
                'prices' => $prices[$productId] ?? [],
                'history' => array_map(static fn (array $price): array => $price + ['knownAt' => $confirmedAt[$price['lineId']] ?? null], $history[$productId] ?? []),
            ];
        }

        foreach ($entries as $key => &$entry) {
            $group = $entry['group'];
            // Sans type de produit, l'article garde sa propre unite de comparaison (null = automatique).
            $compareUnit = $group !== null ? $group->getCompareUnit() : $entry['product']?->getCompareUnit();
            // La valeur heritee « a la piece » se lit comme « à l'unité » sans nom d'unite.
            $compareUnit = $compareUnit === CourseProduct::UNIT_PIECE ? CourseProductGroup::COMPARE_UNIT : $compareUnit;
            $compareLabel = $group !== null ? $group->getCompareLabel() : $entry['product']?->getCompareLabel();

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

            // Chaque prix ramene a l'unite de comparaison. Sans unite choisie, des paquets sans poids ni volume qui ne
            // comptent pas autant d'unites se comparent a l'unite, pas au paquet.
            $byCount = $compareUnit === null && CourseUnits::severalCounts(array_merge($entry['extra'], ...array_map(array_values(...), array_column($entry['articles'], 'prices'))));
            $offers = [];
            $missing = 0;
            foreach ($entry['articles'] as &$article) {
                $article['missing'] = false;
                foreach ($article['history'] as &$bought) {
                    $bought['compare'] = CourseUnits::compare($bought['unitPrice'], $bought['unit'], $bought['content'], $bought['count'], $compareUnit, $compareLabel, $byCount);
                }
                unset($bought);
                $article['reason'] = null;
                $reasonDate = null;
                foreach ($article['prices'] as $storeId => &$price) {
                    $price['compare'] = CourseUnits::compare($price['unitPrice'], $price['unit'], $price['content'], $price['count'], $compareUnit, $compareLabel, $byCount);
                    // Un contenu connu, mais d'une autre famille que l'unite de comparaison (un poids pour une
                    // comparaison au litre): le prix ne se ramene pas, sans qu'il manque rien. Le prix le plus recent
                    // est dit.
                    if ($price['compare'] === null && $price['unit'] === CourseProduct::UNIT_PIECE && $price['content'] !== null
                        && ($reasonDate === null || $price['date'] > $reasonDate)) {
                        $reason = self::otherFamily($price['content'], $compareUnit, match ($price['contentSource'] ?? null) {
                            'line' => 'La ligne du ticket porte',
                            'label' => 'Le ticket indique',
                            'article' => 'La fiche de l\'article indique',
                            default => 'Ce prix a été donné avec',
                        });
                        if ($reason !== null) {
                            $reasonDate = $price['date'];
                            $article['reason'] = $reason;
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
                // Sans achat, l'article manque d'information des que son prix ne pourrait pas etre ramene a l'unite de
                // comparaison.
                if ($article['prices'] === [] && $compareUnit !== null && CourseUnits::compare(1.0, $article['product']->getDefaultUnit(), $article['content'], $article['count'], $compareUnit, $compareLabel) === null) {
                    $article['missing'] = true;
                    $article['reason'] = self::otherFamily($article['content'], $compareUnit, 'La fiche de l\'article indique');
                }
                $missing += $article['missing'] ? 1 : 0;
            }
            unset($article);
            foreach ($entry['extra'] as $price) {
                $price['compare'] = CourseUnits::compare($price['unitPrice'], $price['unit'], $price['content'], $price['count'], $compareUnit, $compareLabel, $byCount);
                $price['old'] = $price['date'] < $oldBefore;
                $price['article'] = null;
                $offers[] = $price;
            }

            // Unite lue sur la fiche: celle du type de produit, sinon celle de la majorite des prix.
            $unitVotes = [];
            foreach ($offers as $offer) {
                // Paquets compares a l'unite: un paquet au nombre inconnu ne donne pas l'unite de la fiche.
                if ($offer['compare'] !== null && !($byCount && $offer['compare']['unit'] === CourseProduct::UNIT_PIECE)) {
                    $unitVotes[$offer['compare']['unit'] . '|' . $offer['compare']['label']] = ($unitVotes[$offer['compare']['unit'] . '|' . $offer['compare']['label']] ?? 0) + 1;
                }
            }
            arsort($unitVotes);
            [$unit, $label] = $unitVotes !== [] ? explode('|', (string) array_key_first($unitVotes), 2) : [$compareUnit ?? CourseProduct::UNIT_PIECE, CourseUnits::label($compareUnit ?? CourseProduct::UNIT_PIECE)];
            if ($compareUnit === CourseProductGroup::COMPARE_UNIT) {
                $label = CourseUnits::countLabel($compareLabel);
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
                // Un prix ancien ne l'emporte pas sur un prix recent, meme plus bas: il peut etre perime.
                if ($candidate['old'] !== $current['old']) {
                    return !$candidate['old'];
                }

                return $comparable ? $candidate['compare']['price'] < $current['compare']['price'] : $candidate['date'] > $current['date'];
            };
            $byStore = [];
            $byChain = [];
            $rivals = [];
            foreach ($offers as $offer) {
                $offer['comparable'] = $offer['compare'] !== null && $offer['compare']['unit'] === $unit;
                $storeId = $offer['storeId'];
                $rivals[$storeId] = ($rivals[$storeId] ?? 0) + ($offer['comparable'] ? 1 : 0);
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
            // « Le moins cher » (« cheapest ») se dit a partir de deux prix comparables: entre les articles d'un magasin, et
            // entre les enseignes (a egalite, chacune).
            foreach ($byStore as $storeId => $price) {
                $byStore[$storeId]['cheapest'] = $price['comparable'] && $rivals[$storeId] > 1;
            }
            $first = reset($byChain);
            $compared = count(array_filter($byChain, static fn (array $price): bool => $price['comparable']));
            foreach ($byChain as $chainKey => $price) {
                $byChain[$chainKey]['cheapest'] = $price['comparable'] && $compared > 1 && [$price['old'], $price['compare']['price']] === [$first['old'], $first['compare']['price']];
            }

            $purchases = array_sum(array_column($entry['articles'], 'purchases'));
            // Deux articles du type achetes le meme jour: un seul jour d'achat du type.
            $recent = count(array_merge(...array_column($entry['articles'], 'recentDays')));
            $lastDate = null;
            $image = $this->picture($group?->getPictureRef());
            foreach ($entry['articles'] as $article) {
                $image ??= $article['image'];
                if ($article['lastDate'] !== null && ($lastDate === null || $article['lastDate'] > $lastDate)) {
                    $lastDate = $article['lastDate'];
                }
            }
            usort($entry['articles'], static fn (array $a, array $b): int => $b['purchases'] <=> $a['purchases'] ?: CourseOrder::compare($a['label'], $b['label']));

            foreach ($entry['articles'] as &$article) {
                $article['addUnit'] = self::addUnit([$article], $unit);
            }
            unset($article);
            $entry['articles'] = self::apart($entry['articles'], $chains, $stores);
            $entry += [
                'family' => $familyId,
                'familyName' => $familyId !== null ? $families[$familyId]['name'] : 'Sans famille',
                'sub' => $subId,
                'subName' => $subId !== null ? $families[$familyId]['subs'][$subId]['name'] : null,
                'unit' => $unit,
                'unitLabel' => $label,
                'addUnit' => self::addUnit($entry['articles'], $unit),
                'unitChosen' => $compareUnit !== null,
                // Le reglage lui-meme (kg, l, unit ou null) et le nom de son unite quand il est donne (null:
                // « pièce »).
                'compareUnit' => $compareUnit,
                // Aucune unite choisie, et des paquets compares a l'unite (CourseUnits::severalCounts()).
                'byCount' => $byCount,
                'compareLabel' => $compareUnit === CourseProductGroup::COMPARE_UNIT && CourseUnits::isNamedUnit($compareLabel) ? CourseUnits::countLabel($compareLabel) : null,
                'byStore' => $byStore,
                'byChain' => $byChain,
                'best' => $byChain !== [] && reset($byChain)['comparable'] ? array_key_first($byChain) : null,
                'purchases' => $purchases,
                'recent' => $recent,
                'usual' => CourseHabit::isUsual($recent),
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
        uasort($entries, static fn (array $a, array $b): int => CourseOrder::compare($a['name'], $b['name']));
        uasort($chains, static fn (array $a, array $b): int => CourseOrder::compare($a['name'], $b['name']));

        return $this->built[$userId] = ['families' => $families, 'entries' => $entries, 'stores' => $stores, 'chains' => $chains];
    }

    /**
     * Deux articles d'un meme type qui se nomment pareil (« Beurre demi-sel · 250 g » chez deux enseignes): ce qui les
     * distingue s'ajoute a leur nom, ici pour tous les ecrans. L'enseigne ou chacun s'achete; a defaut le libelle de
     * l'article; a defaut les deux, puis un numero.
     *
     * @param list<array<string, mixed>>          $articles
     * @param array<string, array<string, mixed>> $chains
     * @param array<int, array<string, mixed>>    $stores
     *
     * @return list<array<string, mixed>>
     */
    private static function apart(array $articles, array $chains, array $stores): array
    {
        $same = [];
        foreach ($articles as $index => $article) {
            $same[CourseChains::fold($article['label'])][] = $index;
        }
        foreach ($same as $twins) {
            if (count($twins) < 2) {
                continue;
            }
            $where = [];
            $names = [];
            foreach ($twins as $index) {
                $keys = array_keys($articles[$index]['labels']);
                foreach ($articles[$index]['prices'] as $storeId => $price) {
                    $keys[] = $stores[$storeId]['chainKey'];
                }
                $found = array_map(static fn (int|string $key): string => (string) ($chains[$key]['name'] ?? $key), array_unique($keys));
                usort($found, CourseOrder::compare(...));
                $where[$index] = implode(', ', $found);
                // Un article sans marque ni precision porte deja son libelle: le repeter ne distingue rien.
                $names[$index] = str_contains($articles[$index]['label'], $articles[$index]['name']) ? '' : '« ' . $articles[$index]['name'] . ' »';
            }
            $both = array_map(static fn (string $chain, string $name): string => implode(' · ', array_filter([$chain, $name])), $where, $names);
            $both = array_combine(array_keys($where), $both);
            $distinct = static fn (array $texts): bool => count(array_unique(array_map(CourseChains::fold(...), $texts))) === count($texts);
            $told = match (true) {
                $distinct($where) => $where,
                $distinct($names) => $names,
                default => $both,
            };
            if (!$distinct($told)) {
                // Rien ne les distingue: le plus ancien porte le numero 1.
                $ids = array_combine($twins, array_map(static fn (int $index): int => (int) $articles[$index]['product']->getId(), $twins));
                asort($ids);
                $rank = array_flip(array_keys($ids));
                foreach ($told as $index => $text) {
                    $told[$index] = implode(' · ', array_filter([$text, 'n° ' . ($rank[$index] + 1)]));
                }
            }
            foreach ($told as $index => $text) {
                $articles[$index]['label'] .= $text !== '' ? ' · ' . $text : '';
            }
        }

        return $articles;
    }

    /** @return array<string, mixed>|null fiche d'un type de produit ("g" + identifiant) ou d'un article sans type ("p" + identifiant) */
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
     * Prix d'une fiche par enseigne, prets a afficher, le moins cher d'abord, les prix anciens apres les recents.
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
        $sold = CourseUnits::sold($price['unitPrice'], $price['unit']);
        // Ce que contenait le paquet de ce prix (contenu et nombre d'unites de cet achat, pas forcement ceux de la
        // fiche).
        $size = $price['unit'] === CourseProduct::UNIT_PIECE ? self::packOf($price, $entry) : '';

        return [
            'store' => $catalog['stores'][$price['storeId']],
            // Pourquoi il ne se compare pas alors que son contenu est connu; null: le contenu manque.
            'gap' => CourseUnits::mismatch($price['content'], $price['unit'], $entry['unit']),
            'comparable' => $price['comparable'] ?? ($price['compare'] !== null && $price['compare']['unit'] === $entry['unit']),
            'cheapest' => $price['cheapest'] ?? false,
            'value' => $price['compare']['price'] ?? null,
            // Un prix qui ne peut pas etre ramene a l'unite de comparaison garde son unite de vente, dite en toutes
            // lettres.
            'text' => $price['compare'] !== null ? CourseUnits::price($price['compare']['price'], $price['compare']['label']) : $sold . ($price['unit'] === CourseProduct::UNIT_PIECE ? ' / pièce' : ''),
            'sold' => $sold,
            'size' => $size,
            // "1,60 € les 300 g", "18,95 € les 40 couches", "2,00 € la tablette".
            'sizePhrase' => $size === '' ? '' : CourseUnits::phrase($price['count'] ?? null, $price['content']['quantity'] ?? null, $price['content']['unit'] ?? null, $entry['compareLabel'] ?? null),
            'date' => $price['date'],
            'old' => $price['old'],
            'source' => $price['source'],
            'until' => $price['until'],
            'promo' => $price['promo'],
            // Le prix paye en promotion, toujours avec son unite de vente: le prix affiche a cote peut etre au kilo.
            'promoText' => $price['promo'] !== null ? CourseUnits::unitPrice($price['promo'], $price['unit']) : null,
            'url' => $price['url'],
            'label' => $price['label'],
            // Consigne comprise, pour l'affichage seulement: « text » et toutes les comparaisons restent hors consigne.
            'withDeposit' => $article !== null ? CourseDeposits::withDeposit($price, $article['product'], $entry['unit'], $entry['compareLabel'] ?? null) : null,
            'article' => $article,
            // L'article sans son contenu (deja dit par « size »): marque et precision, sinon son libelle.
            'articleText' => $article !== null ? CourseUnits::article($article['brand'], $article['precision'], '', $article['name']) : ($price['source'] === 'web' ? $price['label'] : ''),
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
        $labels = array_column($entry['articles'], 'label', 'id');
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
            $compare = CourseUnits::compare($point['unitPrice'], $point['unit'], $point['content'], $point['count'], $group !== null ? $group->getCompareUnit() : $product->getCompareUnit(), $group !== null ? $group->getCompareLabel() : $product->getCompareLabel(), $entry['byCount']);
            $plotted = $compare !== null && $compare['unit'] === $entry['unit'];
            $skipped += $plotted ? 0 : 1;
            $name = $labels[$product->getPublicId()] ?? $this->articleNames->label($product);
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
                'article' => $name,
                'articleId' => $product->getPublicId(),
                // Contenu propre a cet achat (note sur la ligne du ticket, ou lu dans son libelle), dit en clair.
                'own' => in_array($point['contentSource'], ['line', 'label'], true) && $point['content'] !== null ? CourseUnits::content($point['content']['quantity'], $point['content']['unit']) : '',
                'ownSource' => $point['contentSource'],
                'gap' => CourseUnits::mismatch($point['content'], $point['unit'], $entry['unit']),
                'label' => $point['label'],
                'sold' => CourseUnits::sold($point['unitPrice'], $point['unit']),
                'compare' => $compare !== null ? CourseUnits::price($compare['price'], $compare['label']) : null,
                'plotted' => $plotted,
                'discounted' => $point['discounted'],
                'paid' => $point['paid'],
                // Prix paye a l'unite quand une remise a joue: « sold » reste le prix normal.
                'paidEach' => $point['discounted'] ? CourseUnits::sold($point['paidUnitPrice'], $point['unit']) : null,
                'quantity' => CourseUnits::quantity($point['quantity'], $point['unit']),
            ];
        }
        foreach ($series as &$one) {
            usort($one['points'], static fn (array $a, array $b): int => $a['t'] <=> $b['t']);
        }
        unset($one);
        $series = array_values($series);
        usort($series, static fn (array $a, array $b): int => [$a['slot'] < 0, $a['slot']] <=> [$b['slot'] < 0, $b['slot']] ?: CourseOrder::compare($a['chain'], $b['chain']));
        usort($rows, static fn (array $a, array $b): int => $b['date'] <=> $a['date']);

        return ['hasData' => $series !== [], 'unitLabel' => $entry['unitLabel'], 'series' => $series, 'rows' => $rows, 'skipped' => $skipped, 'points' => array_sum(array_map(static fn (array $one): int => count($one['points']), $series))];
    }

    /**
     * Le catalogue pour l'ecran de preparation: familles, sous-categories et fiches, en donnees legeres
     * que la page filtre sans retour au serveur.
     *
     * @param bool $detailed avec, pour chaque article, sa photo et ses propres derniers prix par enseigne (catalogue
     *                       « Au détail »): la page « Mes courses » n'en a pas besoin et ne les recoit pas
     *
     * @return array{families: list<array<string, mixed>>, items: list<array<string, mixed>>, chains: list<array<string, mixed>>}
     */
    public function clientData(User $user, bool $detailed = false): array
    {
        $catalog = $this->build($user);
        $variants = $this->variants->shown($user);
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
        // Familles et sous-categories restent dans l'ordre commun (de A a Z, « Autres » et « Divers » en dernier).

        $items = [];
        foreach ($catalog['entries'] as $entry) {
            $chains = [];
            foreach ($entry['byChain'] as $chainKey => $price) {
                if (!$catalog['chains'][$chainKey]['usual']) {
                    continue;
                }
                $row = $this->priceRow($price, $entry, $catalog);
                // « p »: le prix paye quand le dernier ticket portait une remise (le prix affiche reste le prix
                // normal). « w »: d'ou vient ce prix, et de quel article quand le type en a plusieurs.
                $chains[] = ['k' => $chainKey, 't' => $row['text'], 'c' => $row['comparable'], 'old' => $row['old'], 'src' => $row['source'], 'd' => $row['date']->format('d/m/Y'), 'w' => self::origin($row) . (count($entry['articles']) > 1 && $row['article'] !== null ? ' · ' . $row['article']['label'] : '')] + ($row['promoText'] !== null ? ['p' => $row['promoText']] : []);
            }
            $articles = [];
            // Autres ecritures du meme produit (noms des articles, libelles lus sur les tickets): la recherche de
            // l'ecran s'en sert pour retrouver « lait » en tapant ce qui est imprime sur le ticket.
            $aliases = [];
            foreach ($entry['articles'] as $article) {
                // « name »: le nom de l'article tel qu'il se dit partout (« Marque · précision · contenu »).
                $row = ['id' => $article['id'], 'name' => $article['label'], 'label' => $article['name'], 'brand' => $article['brand'], 'precision' => $article['precision'], 'pack' => $article['contentText']];
                $texts = self::searchTexts($article, $this->encryption->decrypt($article['product']->getEncryptedGermanName()));
                $articles[] = $detailed ? $row + $this->articleTile($article, $entry, $catalog) + ['extra' => implode(' ', $texts)] : $row;
                foreach ($texts as $alias) {
                    if ($alias !== '' && CourseChains::fold($alias) !== CourseChains::fold($entry['name'])) {
                        $aliases[CourseChains::fold($alias)] ??= $alias;
                    }
                }
            }
            $items[] = [
                'key' => $entry['key'],
                'name' => $entry['name'],
                'aliases' => array_values($aliases),
                'fold' => CourseChains::fold($entry['name'] . ' ' . implode(' ', array_map(static fn (array $article): string => $article['brand'] . ' ' . $article['precision'], $entry['articles']))),
                'named' => $entry['named'],
                'family' => $entry['family'],
                'sub' => $entry['sub'],
                'image' => $entry['image'],
                'unit' => $entry['unitLabel'],
                'unitCode' => $entry['unit'],
                'weighed' => $entry['addUnit'] !== CourseProduct::UNIT_PIECE,
                'chains' => $chains,
                'purchases' => $entry['purchases'],
                // Jours d'achat des derniers mois (ordre des tuiles), et « habituel » ou non (CourseHabit).
                'recent' => $entry['recent'],
                'usual' => $entry['usual'],
                'missing' => $entry['missing'],
                'articles' => $articles,
            ] + (isset($variants[(string) $entry['group']?->getPublicId()]) ? ['variants' => $variants[(string) $entry['group']?->getPublicId()]] : []);
        }

        return ['families' => $families, 'items' => $items, 'chains' => array_values(array_map(static fn (array $chain): array => ['k' => $chain['key'], 'name' => $chain['name'], 'logo' => $chain['logo'], 'usual' => $chain['usual']], $catalog['chains']))];
    }

    /**
     * Unite d'un ajout a la liste: « kg » ou « l » seulement quand tous les articles qui ont un prix sont vendus au
     * poids ou au volume (leur dernier prix connu est un prix au kilo ou au litre: le meme fait que « vendu au poids »
     * sur une ligne de la liste). Sinon la piece: un paquet, meme quand son contenu est un poids. Le reglage « Vendu »
     * de l'article ne suffit pas: il est souvent au kilo ou au litre pour des paquets.
     *
     * Des prix connus des deux sortes (au kilo ou au litre, et a la piece): l'unite du dernier achat, tel qu'il est sur
     * le ticket confirme; jamais achete: la piece.
     *
     * @param list<array<string, mixed>> $articles articles de build()
     */
    private static function addUnit(array $articles, string $unit): string
    {
        if (!in_array($unit, [CourseProduct::UNIT_KG, CourseProduct::UNIT_L], true)) {
            return CourseProduct::UNIT_PIECE;
        }
        $sold = [];
        $last = null;
        foreach ($articles as $article) {
            foreach ($article['prices'] as $price) {
                $sold[$price['unit']] = true;
            }
            if ($article['bought'] !== null && ($last === null || [$article['bought']['date'], $article['bought']['order']] > [$last['date'], $last['order']])) {
                $last = $article['bought'];
            }
        }
        if (count($sold) > 1 && isset($sold[CourseProduct::UNIT_PIECE])) {
            return ($last['unit'] ?? null) === $unit ? $unit : CourseProduct::UNIT_PIECE;
        }

        return array_keys($sold) === [$unit] ? $unit : CourseProduct::UNIT_PIECE;
    }

    /**
     * Tout ce qui permet de retrouver un article en le cherchant: son libelle, sa marque, sa precision, son contenu,
     * les libelles lus sur les tickets, son nom allemand, son code-barres.
     *
     * @param array<string, mixed> $article article de build()
     *
     * @return list<string>
     */
    public static function searchTexts(array $article, ?string $germanName): array
    {
        $texts = [$article['name'], $article['brand'], $article['precision'], $article['contentText'], $germanName, $article['product']->getBarcode(), ...array_merge([], ...array_values($article['labels']))];

        return array_values(array_unique(array_filter(array_map(static fn (?string $text): string => trim((string) $text), $texts), static fn (string $text): bool => $text !== '')));
    }

    /**
     * Ce qu'une recherche regarde en plus du nom affiche, pour chaque article: son type et searchTexts().
     *
     * @return array<string, string> par identifiant public d'article
     */
    public function searchIndex(User $user): array
    {
        $texts = [];
        foreach ($this->build($user)['entries'] as $entry) {
            foreach ($entry['articles'] as $article) {
                $texts[$article['id']] = implode(' ', [$entry['name'], ...self::searchTexts($article, $this->encryption->decrypt($article['product']->getEncryptedGermanName()))]);
            }
        }

        return $texts;
    }

    /**
     * Ce que la tuile d'un article montre en plus dans le catalogue « Au détail »: sa photo, et son propre prix
     * dans chaque enseigne d'habitude (une offre valable, sinon le dernier prix), tel que vendu et ramene a l'unite de
     * comparaison de son type.
     *
     * @param array<string, mixed> $article
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $catalog
     * @param bool                 $everyChain toutes les enseignes, pas seulement celles d'habitude
     *
     * @return array{image: ?string, recent: int, usual: bool, missing: bool, weighed: bool, chains: list<array<string, mixed>>}
     */
    private function articleTile(array $article, array $entry, array $catalog, bool $everyChain = false): array
    {
        $latest = [];
        foreach ($article['prices'] as $storeId => $price) {
            $chainKey = $catalog['stores'][$storeId]['chainKey'];
            if (($everyChain || $catalog['chains'][$chainKey]['usual']) && (!isset($latest[$chainKey]) || (CoursePriceBook::offerFirst($latest[$chainKey], $price, $article['product']) ?? $price['date'] > $latest[$chainKey]['date']))) {
                $latest[$chainKey] = $price;
            }
        }
        $chains = [];
        foreach ($latest as $chainKey => $price) {
            $row = $this->priceRow($price, $entry, $catalog);
            // « s »: le prix tel que vendu; « t »: le meme, ramene a l'unite de mesure (absent quand c'est deja le cas,
            // ou impossible); « w »: d'ou il vient. Un paquet de plusieurs pieces dit combien il en contient.
            $several = $price['unit'] === CourseProduct::UNIT_PIECE && $price['compare'] !== null && $price['compare']['unit'] === CourseProductGroup::COMPARE_UNIT && str_ends_with($row['text'], ' / pièce') && abs($price['compare']['price'] - $price['unitPrice']) >= 0.00005;
            $chains[] = ['k' => $chainKey, 's' => $row['sold'] . ($several ? ' ' . $row['sizePhrase'] : ($price['unit'] === CourseProduct::UNIT_PIECE ? ' / pièce' : '')), 'v' => $row['comparable'] ? $row['value'] : null, 'old' => $row['old'], 'src' => $row['source'], 'd' => $row['date']->format('d/m/Y'), 'w' => self::origin($row)]
                + ($price['compare'] !== null && $price['unit'] === CourseProduct::UNIT_PIECE && ($several || !str_ends_with($row['text'], ' / pièce')) ? ['t' => $row['text']] : [])
                + ($row['promoText'] !== null ? ['p' => $row['promoText']] : []);
        }
        usort($chains, static fn (array $a, array $b): int => [$a['v'] === null, $a['old'], $a['v'], $a['k']] <=> [$b['v'] === null, $b['old'], $b['v'], $b['k']]);

        return [
            'image' => $article['image'],
            'recent' => $article['recent'],
            'usual' => $article['usual'],
            'missing' => $article['missing'],
            'weighed' => $article['addUnit'] !== CourseProduct::UNIT_PIECE,
            'chains' => $chains,
        ];
    }

    /**
     * D'ou vient un prix, en quelques mots: « Offre jusqu'au 31/12/2026 », « Ticket du 05/12/2026 ».
     *
     * @param array<string, mixed> $row prix rendu par priceRow()
     */
    private static function origin(array $row): string
    {
        $date = $row['date']->format('d/m/Y');

        return match ($row['source']) {
            CoursePriceObservation::SOURCE_OFFER => $row['until'] !== null ? 'Offre jusqu\'au ' . $row['until']->format('d/m/Y') : 'Offre du ' . $date,
            CoursePriceObservation::SOURCE_SHELF => 'Vu en rayon le ' . $date,
            CoursePriceObservation::SOURCE_WEB => 'Trouvé sur le web le ' . $date,
            CoursePriceObservation::SOURCE_PUBLIC => 'Relevé public du ' . $date,
            default => 'Ticket du ' . $date,
        };
    }

    /**
     * Les articles d'une fiche dans l'ordre ou elle les montre: les declinaisons d'un meme produit (CourseVariants) se
     * suivent sous un titre, chacune avec son propre dernier prix par enseigne; les autres articles restent a leur
     * place.
     *
     * @param array<string, mixed> $entry
     *
     * @return array{articles: list<array<string, mixed>>, heads: array<string, array<string, mixed>>, prices: array<string, list<array<string, mixed>>>} heads: le
     *                                                                                                                                                 titre au-dessus du premier article de chaque groupe; prices: seulement pour les declinaisons
     */
    public function cardArticles(User $user, array $entry): array
    {
        $groups = $entry['group'] !== null && count($entry['articles']) > 1 ? ($this->variants->shown($user, $entry['group'])[(string) $entry['group']->getPublicId()] ?? []) : [];
        $byId = array_column($entry['articles'], null, 'id');
        $heads = [];
        $prices = [];
        foreach ($groups as $group) {
            $heads[$group['ids'][0]] = $group;
            foreach ($group['ids'] as $id) {
                $prices[$id] = isset($byId[$id]) ? $this->articleTile($byId[$id], $entry, $this->build($user), true)['chains'] : [];
            }
        }

        return ['articles' => CourseVariants::together(array_values($entry['articles']), $groups), 'heads' => $heads, 'prices' => $prices];
    }

    /**
     * Pour le bloc « Prix et unités » d'une fiche: ce que devient un dernier prix reel du type avec chacun des
     * trois reglages (au kilo, au litre, a l'unite), ou pourquoi il ne s'y ramene pas.
     *
     * @param array<string, mixed> $entry
     *
     * @return array{kg: ?array{ok: bool, text: string}, l: ?array{ok: bool, text: string}, unit: ?array{ok: bool, text: string, sold: string, price: float, count: ?float}, mass: int, volume: int}
     *                                                                                                                                                             null: aucun prix connu; mass et volume: nombre d'articles dont le contenu est un poids, un volume
     */
    public function unitExamples(array $entry): array
    {
        $prices = [];
        foreach ($entry['articles'] as $article) {
            foreach ($article['prices'] as $price) {
                $prices[] = $price;
            }
        }
        // Le prix le plus recent d'abord; a date egale, celui d'un ticket.
        usort($prices, static fn (array $a, array $b): int => [$b['date'], $b['source'] === 'ticket'] <=> [$a['date'], $a['source'] === 'ticket']);
        $sold = static fn (array $price): string => CourseUnits::sold($price['unitPrice'], $price['unit']);
        $label = $entry['compareLabel'] ?? null;
        $examples = ['kg' => null, 'l' => null, 'unit' => null];
        foreach (['kg', 'l'] as $unit) {
            foreach ($prices as $price) {
                $compare = CourseUnits::compare($price['unitPrice'], $price['unit'], $price['content'], $price['count'], $unit);
                if ($compare !== null) {
                    $pack = $price['unit'] === CourseProduct::UNIT_PIECE ? CourseUnits::phrase($price['count'], $price['content']['quantity'] ?? null, $price['content']['unit'] ?? null, $label) : '';
                    $examples[$unit] = ['ok' => true, 'text' => $sold($price) . ($pack !== '' ? ' ' . $pack : '') . ' → ' . CourseUnits::price($compare['price'], $compare['label'])];
                    break;
                }
            }
            if ($examples[$unit] === null && $prices !== []) {
                $price = $prices[0];
                $family = $price['content'] !== null ? CourseUnits::family($price['content']['unit']) : null;
                $why = match (true) {
                    $price['unit'] !== CourseProduct::UNIT_PIECE => $unit === 'kg' ? 'ce prix est au litre, il ne se ramène pas au kilo' : 'ce prix est au kilo, il ne se ramène pas au litre',
                    $family === null => $unit === 'kg' ? 'il manque le poids du paquet pour ramener ce prix au kilo' : 'il manque le volume du paquet pour ramener ce prix au litre',
                    default => $unit === 'kg' ? 'son contenu est un volume (' . CourseUnits::content($price['content']['quantity'], $price['content']['unit']) . '), il ne se ramène pas au kilo' : 'son contenu est un poids (' . CourseUnits::content($price['content']['quantity'], $price['content']['unit']) . '), il ne se ramène pas au litre',
                };
                $examples[$unit] = ['ok' => false, 'text' => $sold($price) . ' : ' . $why];
            }
        }
        // A l'unite: un prix au paquet, de preference celui d'un article dont le nombre d'unites est connu.
        $packed = array_values(array_filter($prices, static fn (array $price): bool => $price['unit'] === CourseProduct::UNIT_PIECE));
        usort($packed, static fn (array $a, array $b): int => ($b['count'] !== null) <=> ($a['count'] !== null));
        if ($packed !== []) {
            $price = $packed[0];
            $compare = CourseUnits::compare($price['unitPrice'], $price['unit'], null, $price['count'], 'unit', $label);
            $examples['unit'] = [
                'ok' => $compare !== null,
                'text' => $compare !== null
                    ? $sold($price) . ($price['count'] !== null && $price['count'] > 1 ? ' ' . CourseUnits::phrase($price['count'], null, null, $label) : '') . ' → ' . CourseUnits::price($compare['price'], $compare['label'])
                    : $sold($price) . ' : il manque le nombre de ' . CourseUnits::plural(CourseUnits::countLabel($label), 2) . ' du paquet',
                'sold' => $sold($price),
                'price' => (float) $price['unitPrice'],
                'count' => $price['count'] !== null ? (float) $price['count'] : null,
            ];
        } elseif ($prices !== []) {
            $examples['unit'] = ['ok' => false, 'text' => $sold($prices[0]) . ' : ce prix est au poids ou au volume, il ne se ramène pas à l\'unité', 'sold' => $sold($prices[0]), 'price' => 0.0, 'count' => null];
        }
        $mass = $volume = 0;
        foreach ($entry['articles'] as $article) {
            $family = $article['content'] !== null ? CourseUnits::family($article['content']['unit']) : null;
            $mass += $family === 'mass' ? 1 : 0;
            $volume += $family === 'volume' ? 1 : 0;
        }

        return $examples + ['mass' => $mass, 'volume' => $volume];
    }

    /**
     * « La fiche de l'article indique un poids (630 g) : la comparaison est au litre. », ou null quand ce contenu se
     * compare.
     *
     * @param array{quantity: float, unit: string}|null $content
     */
    private static function otherFamily(?array $content, ?string $compareUnit, string $start): ?string
    {
        if ($content === null || CourseUnits::mismatch($content, CourseProduct::UNIT_PIECE, $compareUnit) === null) {
            return null;
        }

        return sprintf('%s %s (%s) : la comparaison est %s.', $start, CourseUnits::family($content['unit']) === 'mass' ? 'un poids' : 'un volume', CourseUnits::content($content['quantity'], $content['unit']), $compareUnit === CourseProduct::UNIT_L ? 'au litre' : 'au kilo');
    }

    /**
     * Contenu du paquet d'un prix (« 300 g », « 6 × 1,15 l », « 12 œufs »), avec le nom d'unite de la fiche.
     *
     * @param array<string, mixed> $price
     * @param array<string, mixed> $entry
     */
    private static function packOf(array $price, array $entry): string
    {
        return CourseUnits::pack($price['count'] ?? null, $price['content']['quantity'] ?? null, $price['content']['unit'] ?? null, $entry['compareLabel'] ?? null);
    }

    /** Adresse d'une image gardee; null sans image, ou quand la reference n'est pas un identifiant. */
    private function picture(?string $ref): ?string
    {
        return !CoursePicture::isReference($ref) ? null : $this->urls->generate('app_courses_picture', ['publicId' => $ref]);
    }
}
