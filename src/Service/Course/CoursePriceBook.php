<?php

namespace App\Service\Course;

use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Repository\CourseProductRepository;
use App\Repository\CourseStoreRepository;
use App\Service\BankEncryptionService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Le seul lecteur des prix du module Courses. Il lit le releve des prix observes
 * (App\Entity\CoursePriceObservation) et repond a deux questions, les memes pour tous les ecrans:
 *
 *  - points(): tous les achats lus sur les tickets confirmes, du plus ancien au plus recent (courbes,
 *    ecarts de prix, panier type, magasins ou un article a ete achete);
 *  - latest(): le dernier prix connu d'un article dans un magasin, toutes sources confondues (catalogue,
 *    liste de courses, comparaison des enseignes, fiche d'un produit).
 *
 * Regle du dernier prix, unique:
 *  1. le prix le plus recent l'emporte, qu'il vienne d'un ticket, d'un prix vu en rayon, du web ou d'un releve public;
 *  2. a date egale: le web passe devant le ticket, qui passe devant le prix vu en rayon, qui passe devant le releve
 *     public;
 *  3. un prix du web, en promotion ou non, ne compte qu'une fois accepte (CourseDayPriceResult) et que le jour ou il
 *     a ete trouve: le lendemain, les autres prix releves reviennent. Un prix public donne « en promotion »
 *     n'est pas un prix normal: il est ecarte;
 *  4. une offre saisie valable aujourd'hui passe devant tout le reste.
 *
 * Le prix au kilo ou au litre est calcule ici, a la lecture. Le contenu d'un achat vient, dans cet ordre:
 * de la saisie faite sur la ligne du ticket, de ce qui est ecrit dans le libelle du ticket,
 * de la fiche de l'article. Meme ordre pour le nombre d'unites (« count »), ou celui garde sur la ligne a la reunion de
 * deux articles vaut un nombre saisi.
 */
final class CoursePriceBook implements ResetInterface
{
    /**
     * A date egale, la source de rang le plus haut l'emporte: le ticket (prix paye) passe devant le prix vu en rayon.
     */
    private const RANK = [CoursePriceObservation::SOURCE_PUBLIC => 0, CoursePriceObservation::SOURCE_SHELF => 1, CoursePriceObservation::SOURCE_TICKET => 2, CoursePriceObservation::SOURCE_WEB => 3];

    private int $generation = -1;

    /** @var array<int, bool>|null prix du web comptes (vrai) ou non (faux) le temps d'une comparaison: voir assume() */
    private ?array $assumed = null;

    private bool $withoutWeb = false;

    /** Jour suppose etre aujourd'hui, le temps d'une lecture (voir assume()). */
    private ?\DateTimeImmutable $day = null;

    /** @var array<int, list<array<string, mixed>>> achats de chaque utilisateur, gardes le temps de la requete */
    private array $points = [];

    /** @var array<int, array{products: array<int, array<int, array<string, mixed>>>, groups: array<int, array<int, array<string, mixed>>>}> */
    private array $latest = [];

    /** @var array<int, array<int, CourseStore>> */
    private array $stores = [];

    /** @var array<int, array<int, CourseProduct>> */
    private array $products = [];

    /** @var array<int, string> */
    private array $storeNames = [];

    /** @var array<string, \DateTimeImmutable> */
    private array $dates = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly CoursePriceObservationWriter $writer,
        private readonly CourseProductRepository $productRepository,
        private readonly CourseStoreRepository $storeRepository,
        private readonly BankEncryptionService $encryption,
    ) {
    }

    /** Le jour des prix lus: aujourd'hui, ou celui que suppose assume(). */
    public function today(): \DateTimeImmutable
    {
        return $this->day ?? new \DateTimeImmutable('today');
    }

    /** Oublie ce qui a ete lu (apres une modification dans la meme requete). */
    public function reset(): void
    {
        $this->points = $this->latest = $this->stores = $this->products = $this->storeNames = [];
    }

    /**
     * Comparaison: lit les prix comme si ces prix du web (par identifiant) comptaient, ou ne comptaient pas. Sans
     * $counts et avec $withoutWeb, aucun prix du web ne compte. Avec $day, comme si ce jour etait aujourd'hui (offres
     * finies ou commencees d'ici la). Sans rien, retour a la regle normale. Passer par CourseCatalog::assuming() ou
     * onDay(), qui remettent tout en ordre.
     *
     * @param array<int, bool>|null $counts
     */
    public function assume(?array $counts, bool $withoutWeb = false, ?\DateTimeImmutable $day = null): void
    {
        [$this->assumed, $this->withoutWeb, $this->day] = [$counts, $withoutWeb, $day];
        // Les achats, articles et magasins deja lus ne dependent ni du jour, ni des prix du web.
        $this->latest = [];
    }

    /**
     * Les premiers jours (AAAA-MM-JJ) des offres saisies qui n'ont pas encore commence.
     *
     * @param array{types: list<int>, products: list<int>}|null $only seulement pour ces types et ces articles (null: toutes)
     *
     * @return list<string>
     */
    public function offerStarts(User $user, ?array $only = null): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT DISTINCT o.observed_on, o.product_id, o.product_group_id, p.product_group_id AS type_id FROM course_price_observation o LEFT JOIN course_product p ON p.id = o.product_id WHERE o.user_id = ? AND o.source = ? AND o.observed_on > ?', [(int) $user->getId(), CoursePriceObservation::SOURCE_OFFER, $this->today()->format('Y-m-d')]);
        $days = [];
        foreach ($rows as $row) {
            if ($only === null || in_array((int) $row['product_id'], $only['products'], true) || in_array((int) ($row['product_group_id'] ?? $row['type_id']), $only['types'], true)) {
                $days[substr((string) $row['observed_on'], 0, 10)] = true;
            }
        }
        unset($days[$this->today()->format('Y-m-d')]);
        ksort($days);

        return array_map('strval', array_keys($days));
    }

    /**
     * Achats lus sur les tickets confirmes, du plus ancien au plus recent.
     *
     * @param CourseProduct[]|null $products seulement ces produits (null: tous ceux de l'utilisateur)
     *
     * @return list<array{date:\DateTimeImmutable, store:?CourseStore, storeName:?string, label:string, unit:string, unitPrice:float, paidUnitPrice:float, discounted:bool, referencePrice:?float, referenceUnit:?string, content:?array{quantity:float, unit:string}, contentFromLabel:bool, contentSource:?string, count:?float, product:CourseProduct, lineId:?int, quantity:float, lineTotal:float, paid:float}>
     */
    public function points(User $user, ?array $products = null): array
    {
        $this->fresh();
        $userId = (int) $user->getId();
        if ($products === null && isset($this->points[$userId])) {
            return $this->points[$userId];
        }
        $known = $this->productMap($user, $products);
        $stores = $this->storeMap($user);
        $points = [];
        foreach ($this->rows($userId, [CoursePriceObservation::SOURCE_TICKET], $products) as $row) {
            $product = $known[(int) $row['product_id']] ?? null;
            if ($product === null) {
                continue;
            }
            $points[] = $this->point($row, $product, $row['store_id'] !== null ? ($stores[(int) $row['store_id']] ?? null) : null);
        }
        if ($products === null) {
            $this->points[$userId] = $points;
        }

        return $points;
    }

    /**
     * Prix vus en rayon, tous (latest() n'en garde que le dernier par magasin), du plus ancien au plus recent.
     *
     * @return list<array{date: \DateTimeImmutable, store: CourseStore, storeName: string, unit: string, unitPrice: float, content: ?array{quantity: float, unit: string}, count: ?float, product: CourseProduct}>
     */
    public function shelf(User $user): array
    {
        $this->fresh();
        $known = $this->productMap($user, null);
        $stores = $this->storeMap($user);
        $seen = [];
        foreach ($this->rows((int) $user->getId(), [CoursePriceObservation::SOURCE_SHELF], null) as $row) {
            $product = $known[(int) $row['product_id']] ?? null;
            $store = $stores[(int) $row['store_id']] ?? null;
            if ($product !== null && $store !== null) {
                $seen[] = [
                    'date' => $this->date((string) $row['observed_on']),
                    'store' => $store,
                    'storeName' => $this->storeName($store),
                    'unit' => (string) $row['unit'],
                    'unitPrice' => (float) $row['unit_price'],
                    'content' => self::rowContent($row) ?? self::productContent($product),
                    'count' => $row['unit_count'] !== null ? (float) $row['unit_count'] : $product->getUnitCount(),
                    'product' => $product,
                ];
            }
        }

        return $seen;
    }

    /**
     * Dernier prix connu de chaque article dans chaque magasin (regle en tete de classe), et dernier prix
     * du web de chaque nom usuel quand il ne porte pas sur un article precis.
     *
     * Les magasins et les produits archives ne sont pas ecartes ici: chaque ecran decide.
     *
     * @param CourseProduct[]|null $products seulement ces produits (null: tous)
     *
     * @return array{products: array<int, array<int, array<string, mixed>>>, groups: array<int, array<int, array<string, mixed>>>} par identifiant de produit (ou de nom usuel), puis de magasin
     */
    public function latest(User $user, ?array $products = null): array
    {
        $this->fresh();
        $userId = (int) $user->getId();
        if ($products === null && isset($this->latest[$userId])) {
            return $this->latest[$userId];
        }
        $today = $this->today();
        $known = $this->productMap($user, $products);
        $stores = $this->storeMap($user);
        $byProduct = [];
        $byGroup = [];
        $offers = [];

        // Les achats d'abord (deja en ordre de date), puis les autres sources, inserees a leur date.
        $candidates = [];
        foreach ($this->points($user, $products) as $point) {
            if ($point['store'] === null) {
                continue;
            }
            $candidates[] = [
                'productId' => (int) $point['product']->getId(),
                'groupId' => null,
                'storeId' => (int) $point['store']->getId(),
                'store' => $point['store'],
                'storeName' => (string) $point['storeName'],
                'unitPrice' => $point['unitPrice'],
                'unit' => $point['unit'],
                'content' => $point['content'],
                'contentFromLabel' => $point['contentFromLabel'],
                'contentSource' => $point['contentSource'],
                'count' => $point['count'],
                'countSource' => $point['countSource'],
                'date' => $point['date'],
                'source' => CoursePriceObservation::SOURCE_TICKET,
                'promo' => $point['discounted'] ? $point['paidUnitPrice'] : null,
                'until' => null,
                'label' => trim($point['label']),
                'url' => null,
                'referencePrice' => $point['referencePrice'],
                'referenceUnit' => $point['referenceUnit'],
                'lineId' => $point['lineId'],
            ];
        }
        foreach ($this->rows($userId, [CoursePriceObservation::SOURCE_PUBLIC, CoursePriceObservation::SOURCE_SHELF, CoursePriceObservation::SOURCE_WEB, CoursePriceObservation::SOURCE_OFFER, ...($this->assumed !== null ? [CoursePriceObservation::SOURCE_WEB_WAITING, CoursePriceObservation::SOURCE_WEB_REFUSED] : [])], $products) as $row) {
            if (in_array($row['source'], [CoursePriceObservation::SOURCE_WEB, CoursePriceObservation::SOURCE_WEB_WAITING, CoursePriceObservation::SOURCE_WEB_REFUSED], true)) {
                // Du jour seulement, et accepte (ou suppose l'etre: assume()).
                if ($this->withoutWeb || !($this->assumed[(int) $row['id']] ?? $row['source'] === CoursePriceObservation::SOURCE_WEB) || $this->date((string) $row['observed_on']) != $today) {
                    continue;
                }
                $row['source'] = CoursePriceObservation::SOURCE_WEB;
            }
            $store = $row['store_id'] !== null ? ($stores[(int) $row['store_id']] ?? null) : null;
            $product = $row['product_id'] !== null ? ($known[(int) $row['product_id']] ?? null) : null;
            if ($store === null || ($product === null && ($row['product_id'] !== null || $row['product_group_id'] === null))) {
                continue;
            }
            $date = $this->date((string) $row['observed_on']);
            $discounted = (bool) $row['discounted'];
            $until = null;
            if ($row['source'] === CoursePriceObservation::SOURCE_PUBLIC && $discounted) {
                continue;
            }
            if ($row['source'] === CoursePriceObservation::SOURCE_WEB && $discounted) {
                $until = $date;
            }
            if ($row['source'] === CoursePriceObservation::SOURCE_OFFER) {
                $until = $row['valid_until'] !== null ? $this->date((string) $row['valid_until']) : null;
                if ($date > $today || ($until !== null && $until < $today)) {
                    continue;
                }
            }
            $unitPrice = (float) $row['unit_price'];
            $given = self::rowContent($row);
            $content = $given ?? ($product !== null ? self::productContent($product) : null);
            $reference = CourseUnits::reference($unitPrice, (string) $row['unit'], $content);
            $candidate = [
                'productId' => $product !== null ? (int) $product->getId() : null,
                'groupId' => $product === null ? (int) $row['product_group_id'] : null,
                'storeId' => (int) $store->getId(),
                'store' => $store,
                'storeName' => $this->storeName($store),
                'unitPrice' => $unitPrice,
                'unit' => (string) $row['unit'],
                'content' => $content,
                'contentFromLabel' => false,
                'contentSource' => $given !== null ? 'source' : ($content !== null ? 'article' : null),
                'count' => $row['unit_count'] !== null ? (float) $row['unit_count'] : $product?->getUnitCount(),
                'countSource' => $row['unit_count'] !== null ? 'source' : ($product?->getUnitCount() !== null ? 'article' : null),
                'date' => $date,
                'source' => (string) $row['source'],
                'promo' => null,
                'until' => $until,
                'label' => $this->encryption->decrypt($row['encrypted_source_label']),
                'url' => $row['encrypted_source_url'] !== null ? $this->encryption->decrypt($row['encrypted_source_url']) : null,
                'referencePrice' => $reference['price'] ?? null,
                'referenceUnit' => $reference['unit'] ?? null,
            ];
            if ($row['source'] === CoursePriceObservation::SOURCE_WEB) {
                $candidate['discounted'] = $discounted;
            }
            if ($row['source'] === CoursePriceObservation::SOURCE_OFFER) {
                $offers[] = $candidate;
            } else {
                $candidates[] = $candidate;
            }
        }
        // Tri stable par date: a date egale, l'ordre d'arrivee (achats dans l'ordre des lignes) est garde.
        $order = 0;
        foreach ($candidates as &$candidate) {
            $candidate['order'] = $order++;
        }
        unset($candidate);
        usort($candidates, static fn (array $a, array $b): int => [$a['date'], $a['order']] <=> [$b['date'], $b['order']]);
        foreach ($candidates as $candidate) {
            unset($candidate['order']);
            if ($candidate['productId'] === null) {
                $byGroup[$candidate['groupId']][$candidate['storeId']] = $candidate;
                continue;
            }
            $current = $byProduct[$candidate['productId']][$candidate['storeId']] ?? null;
            if ($current === null || $candidate['date'] > $current['date'] || self::RANK[$candidate['source']] >= self::RANK[$current['source']]) {
                $byProduct[$candidate['productId']][$candidate['storeId']] = $candidate;
            }
        }
        // Une offre saisie valable aujourd'hui passe devant tout le reste; de plusieurs, la moins chere.
        foreach ($offers as $offer) {
            if ($offer['productId'] === null) {
                continue;
            }
            $current = $byProduct[$offer['productId']][$offer['storeId']] ?? null;
            if ($current === null || $current['source'] !== CoursePriceObservation::SOURCE_OFFER || !self::cheaper($current, $offer, $known[$offer['productId']])) {
                $byProduct[$offer['productId']][$offer['storeId']] = $offer;
            }
        }

        $latest = ['products' => $byProduct, 'groups' => $byGroup];
        if ($products === null) {
            $this->latest[$userId] = $latest;
        }

        return $latest;
    }

    /**
     * Vrai quand la premiere offre bat la seconde (meme article, meme magasin, meme jour): moins chere dans l'unite de
     * comparaison de l'article, comme partout; a defaut (contenu inconnu), au prix affiche si elles se vendent dans la
     * meme unite. A egalite, celle qui dure le plus longtemps. Sans comparaison possible, la derniere saisie reste.
     *
     * @param array<string, mixed> $first
     * @param array<string, mixed> $second
     */
    private static function cheaper(array $first, array $second, CourseProduct $product): bool
    {
        $by = $product->getGroup() ?? $product;
        $byCount = CourseUnits::severalCounts([$first, $second]);
        $compare = static fn (array $offer): ?array => CourseUnits::compare($offer['unitPrice'], $offer['unit'], $offer['content'], $offer['count'], $by->getCompareUnit(), $by->getCompareLabel(), $byCount);
        [$a, $b] = [$compare($first), $compare($second)];
        if ($a !== null && $b !== null && $a['unit'] === $b['unit']) {
            $gap = $a['price'] - $b['price'];
        } elseif (CoursePackPrices::differ($first, $second)) {
            // Deux paquets differents: au kilo, au litre ou a l'unite, jamais au prix du paquet.
            $values = CoursePackPrices::bring([$first, $second], $first, $product)['values'] ?? [];
            if (count($values) !== 2) {
                return false;
            }
            $gap = $values[0] - $values[1];
        } elseif ($first['unit'] === $second['unit']) {
            $gap = $first['unitPrice'] - $second['unitPrice'];
        } else {
            return false;
        }

        return abs($gap) > 0.00005 ? $gap < 0 : $first['until'] > $second['until'];
    }

    /**
     * Prix d'un article dans une enseigne, parmi ceux de ses magasins: une offre valable passe devant un prix date, et
     * de plusieurs offres la moins chere compte, comme dans un magasin (latest()).
     *
     * @param array<string, mixed> $current   prix deja retenu
     * @param array<string, mixed> $candidate prix d'un autre magasin de l'enseigne
     *
     * @return bool|null vrai: le second remplace le premier; null: aucun des deux n'est une offre, la date decide
     */
    public static function offerFirst(array $current, array $candidate, CourseProduct $product): ?bool
    {
        [$one, $two] = [$current['source'] === CoursePriceObservation::SOURCE_OFFER, $candidate['source'] === CoursePriceObservation::SOURCE_OFFER];

        return $one && $two ? self::cheaper($candidate, $current, $product) : ($one || $two ? $two : null);
    }

    /**
     * Quand chaque ligne de ticket est entree dans l'historique des prix: la confirmation de son ticket.
     *
     * @param list<int> $lineIds
     *
     * @return array<int, \DateTimeImmutable> par identifiant de ligne
     */
    public function confirmedAt(array $lineIds): array
    {
        $dates = [];
        foreach (array_chunk($lineIds, 400) as $chunk) {
            foreach ($this->connection->fetchAllKeyValue('SELECT l.id, r.confirmed_at FROM course_receipt_line l INNER JOIN course_receipt r ON r.id = l.receipt_id WHERE r.confirmed_at IS NOT NULL AND l.id IN (?)', [$chunk], [ArrayParameterType::INTEGER]) as $id => $date) {
                $dates[(int) $id] = new \DateTimeImmutable((string) $date);
            }
        }

        return $dates;
    }

    /**
     * Tous les produits du compte, archives compris, par identifiant: latest() rend des identifiants, et
     * un ecran qui en part (page d'un magasin, panier type) retrouve ici la fiche sans autre requete.
     *
     * @return array<int, CourseProduct>
     */
    public function products(User $user): array
    {
        $this->fresh();

        return $this->productMap($user, null);
    }

    /**
     * Contenu total (poids ou volume) du paquet d'un article, quand il est connu.
     *
     * @return array{quantity: float, unit: string}|null
     */
    public static function productContent(CourseProduct $product): ?array
    {
        return $product->getPackageQuantity() !== null && in_array($product->getContentUnit(), CourseProduct::CONTENT_UNITS, true) && $product->getPackageQuantity() > 0
            ? ['quantity' => (float) $product->getPackageQuantity(), 'unit' => (string) $product->getContentUnit()]
            : null;
    }

    /**
     * Poids ou volume porte par une ligne du releve elle-meme (note sur la ligne du ticket, ou donne par la source).
     *
     * @param array<string, mixed> $row
     *
     * @return array{quantity: float, unit: string}|null
     */
    private static function rowContent(array $row): ?array
    {
        return $row['content_quantity'] !== null && in_array($row['content_unit'], CourseProduct::CONTENT_UNITS, true) && (float) $row['content_quantity'] > 0
            ? ['quantity' => (float) $row['content_quantity'], 'unit' => (string) $row['content_unit']]
            : null;
    }

    /**
     * Contenu (poids ou volume) et prix au kilo ou au litre d'un achat. Une seule regle, la meme partout:
     * ce qui est saisi sur la ligne du ticket passe devant ce qui est ecrit dans le libelle du ticket, qui
     * passe devant la fiche de l'article (le meme article peut etre vendu en paquets de tailles differentes
     * d'un magasin a l'autre, ou au poids variable).
     * Le nombre d'unites lu dans le libelle est rendu a part (« count »), qu'il soit seul (« X10 », qui ne dit rien du
     * poids: le contenu reste celui de l'article) ou avec la taille d'une unite (« 12X33CL »).
     *
     * @param array{quantity: float, unit: string}|null $known contenu de la fiche de l'article
     * @param array{quantity: float, unit: string}|null $typed poids ou volume saisi sur la ligne du ticket
     *
     * @return array{content: ?array{quantity: float, unit: string}, contentFromLabel: bool, contentSource: ?string, count: ?float, referencePrice: ?float, referenceUnit: ?string}
     *                                                                                                                                                                contentSource: « line », « label », « article » ou null; count: nombre d'unites lu dans le libelle
     */
    public static function measure(string $label, string $unit, float $unitPrice, ?array $known, ?array $typed = null): array
    {
        $read = CourseContentParser::parse($label);
        $count = CourseContentParser::units($label);
        $read = $read !== null && $read['unit'] !== CourseProduct::UNIT_PIECE ? $read : null;
        [$content, $source] = match (true) {
            $typed !== null => [$typed, 'line'],
            $read !== null => [$read, 'label'],
            $known !== null => [$known, 'article'],
            default => [null, null],
        };
        $reference = CourseUnits::reference($unitPrice, $unit, $content);

        return ['content' => $content, 'contentFromLabel' => $source === 'label', 'contentSource' => $source, 'count' => $count, 'referencePrice' => $reference['price'] ?? null, 'referenceUnit' => $reference['unit'] ?? null];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function point(array $row, CourseProduct $product, ?CourseStore $store): array
    {
        $label = $row['encrypted_label'] !== null ? $this->encryption->decrypt((string) $row['encrypted_label']) : '';
        $unitPrice = (float) $row['unit_price'];
        $measure = self::measure($label, (string) $row['unit'], $unitPrice, self::productContent($product), self::rowContent($row));
        // Nombre d'unites de cet achat: saisi ou garde sur la ligne, sinon lu dans le libelle, sinon celui de
        // l'article.
        [$measure['count'], $measure['countSource']] = match (true) {
            ($row['unit_count'] ?? null) !== null && (float) $row['unit_count'] > 0 => [(float) $row['unit_count'], 'line'],
            $measure['count'] !== null => [$measure['count'], 'label'],
            $product->getUnitCount() !== null => [$product->getUnitCount(), 'article'],
            default => [null, null],
        };

        return [
            'date' => $this->date((string) $row['observed_on']),
            'store' => $store,
            'storeName' => $store !== null ? $this->storeName($store) : null,
            'label' => $label,
            'unit' => (string) $row['unit'],
            'unitPrice' => $unitPrice,
            'paidUnitPrice' => (float) $row['paid_unit_price'],
            'discounted' => (bool) $row['discounted'],
        ] + $measure + [
            'product' => $product,
            'lineId' => ($row['receipt_line_id'] ?? null) !== null ? (int) $row['receipt_line_id'] : null,
            'quantity' => (float) $row['quantity'],
            'lineTotal' => (float) $row['total_amount'],
            'paid' => (float) $row['paid_amount'],
        ];
    }

    /**
     * @param list<string>         $sources
     * @param CourseProduct[]|null $products
     *
     * @return list<array<string, mixed>>
     */
    private function rows(int $userId, array $sources, ?array $products): array
    {
        $sql = 'SELECT * FROM course_price_observation WHERE user_id = ? AND source IN (?)';
        $params = [$userId, $sources];
        $types = [\PDO::PARAM_INT, ArrayParameterType::STRING];
        if ($products !== null) {
            $ids = array_values(array_filter(array_map(static fn (CourseProduct $product): ?int => $product->getId(), $products)));
            if ($ids === []) {
                return [];
            }
            $rows = [];
            foreach (array_chunk($ids, 400) as $chunk) {
                $rows = [...$rows, ...$this->connection->fetchAllAssociative($sql . ' AND product_id IN (?)', [...$params, $chunk], [...$types, ArrayParameterType::INTEGER])];
            }
            usort($rows, static fn (array $a, array $b): int => [$a['observed_on'], (int) $a['receipt_line_id'], (int) $a['id']] <=> [$b['observed_on'], (int) $b['receipt_line_id'], (int) $b['id']]);

            return $rows;
        }

        return $this->connection->fetchAllAssociative($sql . ' ORDER BY observed_on ASC, receipt_line_id ASC, id ASC', $params, $types);
    }

    /**
     * @param CourseProduct[]|null $products
     *
     * @return array<int, CourseProduct>
     */
    private function productMap(User $user, ?array $products): array
    {
        if ($products !== null) {
            $map = [];
            foreach ($products as $product) {
                $map[(int) $product->getId()] = $product;
            }

            return $map;
        }
        $userId = (int) $user->getId();
        if (!isset($this->products[$userId])) {
            $this->products[$userId] = [];
            foreach ($this->productRepository->findAllForUser($user) as $product) {
                $this->products[$userId][(int) $product->getId()] = $product;
            }
        }

        return $this->products[$userId];
    }

    /** @return array<int, CourseStore> */
    private function storeMap(User $user): array
    {
        $userId = (int) $user->getId();
        if (!isset($this->stores[$userId])) {
            $this->stores[$userId] = [];
            foreach ($this->storeRepository->findBy(['user' => $user]) as $store) {
                $this->stores[$userId][(int) $store->getId()] = $store;
            }
        }

        return $this->stores[$userId];
    }

    private function storeName(CourseStore $store): string
    {
        return $this->storeNames[(int) $store->getId()] ??= $this->encryption->decrypt($store->getEncryptedName());
    }

    private function date(string $day): \DateTimeImmutable
    {
        return $this->dates[$day] ??= new \DateTimeImmutable(substr($day, 0, 10) . ' 00:00:00');
    }

    /** Le releve a change depuis la derniere lecture: tout ce qui etait garde est oublie. */
    private function fresh(): void
    {
        if ($this->generation !== $this->writer->generation()) {
            $this->generation = $this->writer->generation();
            $this->reset();
        }
    }
}
