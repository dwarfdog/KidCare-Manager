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

/**
 * Le seul lecteur des prix du module Courses. Il lit le releve des prix observes
 * (App\Entity\CoursePriceObservation) et repond a deux questions, les memes pour tous les ecrans:
 *
 *  - points(): tous les achats lus sur les tickets confirmes, du plus ancien au plus recent (courbes,
 *    ecarts de prix, panier type, magasins ou un article a ete achete);
 *  - latest(): LE dernier prix connu d'un article dans un magasin, toutes sources confondues (catalogue,
 *    liste de courses, comparaison des enseignes, fiche d'un produit).
 *
 * Regle du dernier prix, unique:
 *  1. le prix le plus recent l'emporte, qu'il vienne d'un ticket, d'un prix vu en rayon, du web ou d'un releve public;
 *  2. a date egale: le web passe devant le ticket, qui passe devant le prix vu en rayon, qui passe devant le releve public;
 *  3. un prix public ou du web donne « en promotion » n'est pas un prix normal: le public est ecarte, le
 *     web ne vaut que WEB_PROMO_DAYS jours;
 *  4. une offre saisie valable aujourd'hui passe devant tout le reste.
 *
 * Le prix au kilo ou au litre est calcule ici, a la lecture: avec la contenance ecrite sur le ticket ou
 * donnee par la source, sinon avec celle de la fiche produit.
 */
final class CoursePriceBook
{
    /**
     * Un prix du jour trouve EN PROMOTION sur le web vaut comme une offre courte: il est retenu ce nombre
     * de jours apres son releve, puis oublie (le prix du dernier ticket revient).
     */
    public const WEB_PROMO_DAYS = 7;

    /** A date egale, la source de rang le plus haut l'emporte: le ticket (prix paye) passe devant le prix vu en rayon. */
    private const RANK = [CoursePriceObservation::SOURCE_PUBLIC => 0, CoursePriceObservation::SOURCE_SHELF => 1, CoursePriceObservation::SOURCE_TICKET => 2, CoursePriceObservation::SOURCE_WEB => 3];

    private int $generation = -1;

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

    /** Oublie ce qui a ete lu (apres une modification dans la meme requete). */
    public function reset(): void
    {
        $this->points = $this->latest = $this->stores = $this->products = $this->storeNames = [];
    }

    /**
     * Achats lus sur les tickets confirmes, du plus ancien au plus recent.
     *
     * @param CourseProduct[]|null $products seulement ces produits (null: tous ceux de l'utilisateur)
     *
     * @return list<array{date:\DateTimeImmutable, store:?CourseStore, storeName:?string, label:string, unit:string, unitPrice:float, paidUnitPrice:float, discounted:bool, referencePrice:?float, referenceUnit:?string, content:?array{quantity:float, unit:string}, contentFromLabel:bool, product:CourseProduct, quantity:float, lineTotal:float, paid:float}>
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
        $today = new \DateTimeImmutable('today');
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
                'count' => $point['product']->getUnitCount(),
                'date' => $point['date'],
                'source' => CoursePriceObservation::SOURCE_TICKET,
                'promo' => $point['discounted'] ? $point['paidUnitPrice'] : null,
                'until' => null,
                'label' => trim($point['label']),
                'url' => null,
                'referencePrice' => $point['referencePrice'],
                'referenceUnit' => $point['referenceUnit'],
            ];
        }
        foreach ($this->rows($userId, [CoursePriceObservation::SOURCE_PUBLIC, CoursePriceObservation::SOURCE_SHELF, CoursePriceObservation::SOURCE_WEB, CoursePriceObservation::SOURCE_OFFER], $products) as $row) {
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
                $until = $date->modify('+' . self::WEB_PROMO_DAYS . ' days');
                if ($until < $today) {
                    // Promotion vue sur le web il y a plus d'une semaine: elle n'a plus cours.
                    continue;
                }
            }
            if ($row['source'] === CoursePriceObservation::SOURCE_OFFER) {
                $until = $row['valid_until'] !== null ? $this->date((string) $row['valid_until']) : null;
                if ($date > $today || ($until !== null && $until < $today)) {
                    continue;
                }
            }
            $unitPrice = (float) $row['unit_price'];
            $content = $row['content_quantity'] !== null && $row['content_unit'] !== null && (float) $row['content_quantity'] > 0
                ? ['quantity' => (float) $row['content_quantity'], 'unit' => (string) $row['content_unit']]
                : ($product !== null ? self::productContent($product) : null);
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
                'count' => $row['unit_count'] !== null ? (float) $row['unit_count'] : $product?->getUnitCount(),
                'date' => $date,
                'source' => (string) $row['source'],
                'promo' => null,
                'until' => $until,
                'label' => (string) ($row['source_label'] ?? ''),
                'url' => $row['source_url'] !== null ? (string) $row['source_url'] : null,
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
        // Une offre saisie valable aujourd'hui passe devant tout le reste.
        foreach ($offers as $offer) {
            if ($offer['productId'] !== null) {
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
     * Contenance d'une piece d'un produit, quand elle est connue.
     *
     * @return array{quantity: float, unit: string}|null
     */
    public static function productContent(CourseProduct $product): ?array
    {
        return $product->getPackageQuantity() !== null && $product->getContentUnit() !== null && $product->getPackageQuantity() > 0
            ? ['quantity' => (float) $product->getPackageQuantity(), 'unit' => $product->getContentUnit()]
            : null;
    }

    /**
     * Contenance et prix au kilo ou au litre d'un achat, d'apres son libelle de ticket et la fiche produit.
     *
     * @param array{quantity: float, unit: string}|null $known contenance de la fiche produit
     *
     * @return array{content: ?array{quantity: float, unit: string}, contentFromLabel: bool, referencePrice: ?float, referenceUnit: ?string}
     */
    public static function measure(string $label, string $unit, float $unitPrice, ?array $known): array
    {
        // La contenance ecrite sur le ticket de ce magasin passe devant celle du produit: le meme
        // produit peut etre vendu en paquets de tailles differentes d'un magasin a l'autre.
        $content = CourseContentParser::parse($label);
        // Une contenance mesuree ecrite sur le ticket lui-meme: elle vaut pour cet achat, quel que soit le produit.
        $fromLabel = $content !== null && $content['unit'] !== CourseProduct::UNIT_PIECE;
        // Exception: un simple nombre d'unites sur le ticket (« X10 ») ne dit rien du poids. Quand le produit
        // porte une contenance mesuree (grammes, litres), c'est elle qui sert; sinon ce prix ne pourrait
        // jamais etre ramene au kilo ou au litre, meme une fois la contenance saisie.
        if ($content === null || ($content['unit'] === CourseProduct::UNIT_PIECE && $known !== null && $known['unit'] !== CourseProduct::UNIT_PIECE)) {
            $content = $known;
        }
        $reference = CourseUnits::reference($unitPrice, $unit, $content);

        return ['content' => $content, 'contentFromLabel' => $fromLabel, 'referencePrice' => $reference['price'] ?? null, 'referenceUnit' => $reference['unit'] ?? null];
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

        return [
            'date' => $this->date((string) $row['observed_on']),
            'store' => $store,
            'storeName' => $store !== null ? $this->storeName($store) : null,
            'label' => $label,
            'unit' => (string) $row['unit'],
            'unitPrice' => $unitPrice,
            'paidUnitPrice' => (float) $row['paid_unit_price'],
            'discounted' => (bool) $row['discounted'],
        ] + self::measure($label, (string) $row['unit'], $unitPrice, self::productContent($product)) + [
            'product' => $product,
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
