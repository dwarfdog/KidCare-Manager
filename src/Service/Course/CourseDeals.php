<?php

namespace App\Service\Course;

use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\User;
use App\Repository\CourseOfferRepository;
use App\Repository\CourseSettingsRepository;

/**
 * « Bonnes affaires »: les types de produit habituels (CourseHabit) qui ont, dans un magasin d'habitude,
 *  - une offre saisie, en cours ou a venir (meme sur un article jamais achete, meme si elle n'est pas la moins chere);
 *  - ou un prix releve depuis 30 jours au plus, a la fois le plus bas releve en 12 mois et 10 % au moins sous le
 *    dernier prix paye (isRecord()).
 * Le repere est le prix normal du dernier achat du type, quel que soit le magasin. Tout est compare dans l'unite de
 * comparaison du type; un type dont le dernier achat ne s'y ramene pas (contenu inconnu) est laisse de cote.
 * Prix lus: tickets, prix vus en rayon, prix du web acceptes et du jour. Les releves publics ne comptent pas.
 * Les dates partent avec la page: c'est l'appareil qui dit ce qui est en cours (assets/alpine/shop/deals.js).
 */
final class CourseDeals
{
    public const MONTHS = 12;
    public const RECENT_DAYS = 30;
    /** Ecart minimal sous le dernier prix paye. */
    public const DROP = 0.10;
    /** Autres jours de releve necessaires pour qu'un prix « le plus bas » soit significatif. */
    public const MIN_DAYS = 3;

    private const EPSILON = 0.00005;

    public function __construct(
        private readonly CoursePriceBook $book,
        private readonly CourseCatalog $catalog,
        private readonly CourseOfferRepository $offers,
        private readonly CourseSettingsRepository $settings,
    ) {
    }

    /**
     * @return array{recent: int, rows: list<array{key: string, last: string, deals: list<array<string, mixed>>, prices: list<array<string, mixed>>}>}
     *                                                                                                                                                deals: offres et prix bas; prices: autres prix connus du type dans les magasins d'habitude
     */
    public function forUser(User $user): array
    {
        $catalog = $this->catalog->build($user);
        $today = new \DateTimeImmutable('today');
        $since = $today->modify('-' . self::MONTHS . ' months')->format('Y-m-d');
        $recent = $today->modify('-' . self::RECENT_DAYS . ' days')->format('Y-m-d');
        $known = $today->modify('-' . $this->settings->forUser($user)->getPriceMaxAgeDays() . ' days')->format('Y-m-d');

        $seen = $this->seen($user);
        $offers = [];
        foreach ($this->offers->findForUser($user) as $offer) {
            if ($offer->getProduct() !== null && !$offer->getProduct()->isArchived() && $offer->getEndsOn()->format('Y-m-d') >= $today->format('Y-m-d')) {
                $offers[$this->catalog->keyOf($offer->getProduct())][] = $offer;
            }
        }
        $web = $this->web($user);

        $rows = [];
        foreach ($catalog['entries'] as $key => $entry) {
            if (!$entry['usual'] || $entry['group'] === null || $entry['unit'] === CourseProduct::UNIT_PIECE || $entry['byCount']) {
                continue;
            }
            $label = $entry['group']->getCompareLabel();
            $value = static function (float $price, string $unit, ?array $content, ?float $count) use ($entry, $label): ?float {
                $compare = CourseUnits::compare($price, $unit, $content, $count, $entry['compareUnit'], $label);

                return $compare !== null && $compare['unit'] === $entry['unit'] ? $compare['price'] : null;
            };
            $prices = [];
            foreach ($seen[$key] ?? [] as $one) {
                $price = $value($one['unitPrice'], $one['unit'], $one['content'], $one['count']);
                $prices[] = ['price' => $price] + $one;
            }
            $last = self::lastPaid($prices);
            if ($last === null) {
                continue;
            }
            $prices = array_values(array_filter($prices, static fn (array $one): bool => $one['price'] !== null));
            $names = array_column($entry['articles'], 'label', 'id');
            $usual = static fn (?int $storeId): bool => $storeId !== null && ($catalog['stores'][$storeId]['usual'] ?? false);

            // Dernier prix normal de chaque article dans chaque magasin d'habitude; puis les prix du web du jour.
            $current = [];
            foreach ($prices as $one) {
                if ($usual($one['storeId'])) {
                    $current[$one['article'] . ':' . $one['storeId']] = $one;
                }
            }
            foreach ($web[$key] ?? [] as $one) {
                $price = $value($one['unitPrice'], $one['unit'], $one['content'], $one['count']);
                if ($price !== null && $usual($one['storeId'])) {
                    $current[$one['article'] . ':' . $one['storeId']] = ['price' => $price] + $one;
                }
            }
            $current = array_filter($current, static fn (array $one): bool => $one['day'] >= $known);

            $deals = [];
            foreach ($offers[$key] ?? [] as $offer) {
                /** @var CourseProduct $product */
                $product = $offer->getProduct();
                $storeId = (int) $offer->getStore()?->getId();
                $price = $value($offer->getUnitPrice(), $offer->getUnit(), $offer->getContent() ?? CoursePriceBook::productContent($product), $offer->getUnitCount() ?? $product->getUnitCount());
                if ($price === null || !$usual($storeId)) {
                    continue;
                }
                $deals[] = [
                    'id' => $product->getPublicId() . ':' . $storeId,
                    'kind' => 'offer',
                    'price' => $price,
                    'text' => self::money($price, $entry['unitLabel']),
                    'saving' => self::saving($price, $last['price'], $entry['unitLabel']),
                    'percent' => self::percent($price, $last['price']),
                    'store' => $catalog['stores'][$storeId]['name'],
                    'article' => $names[$product->getPublicId()] ?? '',
                    'other' => self::unfamiliar($entry, $product->getPublicId()),
                    'add' => self::adding($entry, $product->getPublicId(), $offer->getUnit()),
                    // La note posee par « Prix vu en rayon » n'est pas une condition saisie.
                    'note' => $offer->getNote() !== CourseShelfPrices::NOTE ? $offer->getNote() : null,
                    'from' => $offer->getStartsOn()->format('Y-m-d'),
                    'to' => $offer->getEndsOn()->format('Y-m-d'),
                ];
            }
            $record = null;
            foreach ($current as $id => $one) {
                if ($one['day'] >= $recent && self::isRecord($one['price'], $one['day'], $last['price'], array_values(array_filter($prices, static fn (array $other): bool => $other['day'] >= $since)))
                    && ($record === null || $one['price'] < $record['price'] - self::EPSILON || (abs($one['price'] - $record['price']) <= self::EPSILON && $one['day'] > $record['day']))) {
                    $record = ['id' => $id] + $one;
                }
            }
            if ($record !== null) {
                $deals[] = [
                    'id' => $record['id'],
                    'kind' => 'record',
                    'price' => $record['price'],
                    'text' => self::money($record['price'], $entry['unitLabel']),
                    'saving' => self::saving($record['price'], $last['price'], $entry['unitLabel']),
                    'percent' => self::percent($record['price'], $last['price']),
                    'store' => $record['storeName'],
                    'article' => $names[$record['article']] ?? $record['name'],
                    'other' => $record['article'] !== '' ? self::unfamiliar($entry, $record['article']) : '',
                    'add' => self::adding($entry, $record['article'], $record['unit']),
                    'note' => $record['source'] === CoursePriceObservation::SOURCE_WEB && $record['discounted'] ? 'en promotion d\'après le site' : null,
                    'day' => $record['day'],
                    'source' => $record['source'],
                ];
            }
            if ($deals === []) {
                continue;
            }
            $rows[] = [
                'key' => $key,
                'last' => sprintf(
                    'votre dernier prix payé : %s (%s%s)%s',
                    self::money($last['price'], $entry['unitLabel']),
                    $last['chain'] !== null ? $last['chain'] . ', ' : '',
                    self::date($last['day']),
                    $last['discounted'] ? ', prix normal : vous l\'aviez eu en promotion' : ''
                ),
                'deals' => $deals,
                'prices' => array_values(array_map(static fn (string $id, array $one): array => [
                    'id' => $id,
                    'price' => $one['price'],
                    'text' => self::money($one['price'], $entry['unitLabel']),
                    'store' => $one['storeName'],
                    'article' => $names[$one['article']] ?? $one['name'],
                    'day' => $one['day'],
                    'source' => $one['source'],
                ], array_keys($current), $current)),
            ];
        }

        return ['recent' => self::RECENT_DAYS, 'rows' => $rows];
    }

    /**
     * Un prix est « le plus bas relevé » quand aucun autre prix des 12 derniers mois n'est plus bas, que ces autres
     * prix viennent d'au moins MIN_DAYS autres jours, et qu'il est 10 % au moins sous le dernier prix paye.
     *
     * @param list<array{price: float, day: string, ...}> $prices prix normaux du type, celui-ci compris ou non
     */
    public static function isRecord(float $price, string $day, float $last, array $prices): bool
    {
        if ($price > $last * (1 - self::DROP) + self::EPSILON) {
            return false;
        }
        $days = [];
        foreach ($prices as $other) {
            if ($other['price'] < $price - self::EPSILON) {
                return false;
            }
            if ($other['day'] !== $day) {
                $days[$other['day']] = true;
            }
        }

        return count($days) >= self::MIN_DAYS;
    }

    /**
     * Le prix normal du dernier achat du type. Plusieurs articles du type achetes ce jour-la: le moins cher, pour ne
     * jamais annoncer un gain superieur au gain reel. Null quand aucun ne se ramene a l'unite de comparaison.
     *
     * @param list<array<string, mixed>> $prices du plus ancien au plus recent; « price » nul: pas comparable
     *
     * @return array<string, mixed>|null
     */
    public static function lastPaid(array $prices): ?array
    {
        $bought = array_filter($prices, static fn (array $one): bool => $one['source'] === CoursePriceObservation::SOURCE_TICKET);
        $day = $bought !== [] ? max(array_column($bought, 'day')) : null;
        $last = null;
        foreach ($bought as $one) {
            if ($one['day'] === $day && $one['price'] !== null && ($last === null || $one['price'] < $last['price'])) {
                $last = $one;
            }
        }

        return $last;
    }

    /** « 8,90 € / kg au lieu de 10,50 € / kg (-15 %) »; un prix qui n'est pas plus bas le dit. */
    public static function saving(float $price, float $last, string $label): string
    {
        $percent = self::percent($price, $last);

        return self::money($price, $label) . match (true) {
            $percent > 0 => sprintf(' au lieu de %s (-%d %%)', self::money($last, $label), $percent),
            $percent < 0 => sprintf(', %d %% de plus que votre dernier prix payé', -$percent),
            default => ', comme votre dernier prix payé',
        };
    }

    /**
     * Ce que « Ajouter » met dans la liste: l'article precis de l'affaire, dans l'unite ou il est vendu. Null quand
     * l'affaire ne dit pas quel article: c'est alors le type qui est ajoute.
     *
     * @param array<string, mixed> $entry
     *
     * @return array{article: string, unit: string}|null
     */
    private static function adding(array $entry, string $articleId, string $soldUnit): ?array
    {
        if (!in_array($articleId, array_column($entry['articles'], 'id'), true)) {
            return null;
        }
        $measured = in_array($soldUnit, [CourseProduct::UNIT_KG, CourseProduct::UNIT_L], true) && $soldUnit === $entry['unit'];

        return ['article' => $articleId, 'unit' => $measured ? $soldUnit : CourseProduct::UNIT_PIECE];
    }

    private static function percent(float $price, float $last): int
    {
        return (int) round(($last - $price) / $last * 100);
    }

    /** « 10,50 € / kg » */
    private static function money(float $price, string $label): string
    {
        return CourseUnits::price($price, $label);
    }

    private static function date(string $day): string
    {
        return (new \DateTimeImmutable($day))->format('d/m/Y');
    }

    /**
     * Ce qui distingue un article jamais achete de ceux que l'utilisateur prend d'habitude; vide s'il l'a deja achete.
     *
     * @param array<string, mixed> $entry
     */
    private static function unfamiliar(array $entry, string $articleId): string
    {
        $brand = null;
        $brands = [];
        foreach ($entry['articles'] as $article) {
            $own = CourseChains::fold((string) $article['brand']);
            if ($article['id'] === $articleId) {
                if ($article['purchases'] > 0) {
                    return '';
                }
                $brand = $own;
            } elseif ($article['purchases'] > 0 && $own !== '') {
                $brands[$own] = true;
            }
        }

        return match (true) {
            $brand === null || $brand === '' || $brands === [] => 'article jamais acheté',
            isset($brands[$brand]) => 'même marque, autre article que d\'habitude',
            default => 'autre marque que d\'habitude',
        };
    }

    /**
     * Prix normaux releves par l'utilisateur (tickets confirmes, rayon), par fiche, du plus ancien au plus recent; le
     * meme jour, le ticket apres le rayon: c'est lui qui reste le dernier prix (regle de CoursePriceBook).
     *
     * @return array<string, list<array{day: string, unitPrice: float, unit: string, content: ?array{quantity: float, unit: string}, count: ?float, article: string, name: string, storeId: ?int, storeName: string, chain: ?string, source: string, discounted: bool}>>
     */
    private function seen(User $user): array
    {
        $seen = [];
        foreach ([[CoursePriceObservation::SOURCE_SHELF, $this->book->shelf($user)], [CoursePriceObservation::SOURCE_TICKET, $this->book->points($user)]] as [$source, $prices]) {
            foreach ($prices as $price) {
                if ($price['product']->getArchivedAt() !== null) {
                    continue;
                }
                $seen[$this->catalog->keyOf($price['product'])][] = [
                    'day' => $price['date']->format('Y-m-d'),
                    'unitPrice' => $price['unitPrice'],
                    'unit' => $price['unit'],
                    'content' => $price['content'],
                    'count' => $price['count'],
                    'article' => $price['product']->getPublicId(),
                    'name' => '',
                    'storeId' => $price['store'] !== null ? (int) $price['store']->getId() : null,
                    'storeName' => (string) $price['storeName'],
                    'chain' => $price['store'] !== null ? CourseChains::of($price['store'], (string) $price['storeName']) : null,
                    'source' => $source,
                    'discounted' => (bool) ($price['discounted'] ?? false),
                ];
            }
        }
        foreach ($seen as &$prices) {
            // Tri stable: a date egale, le rayon reste devant le ticket.
            usort($prices, static fn (array $a, array $b): int => $a['day'] <=> $b['day']);
        }

        return $seen;
    }

    /**
     * Prix du web du jour, acceptes par l'utilisateur: CoursePriceBook::latest() ne rend que ceux-la.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function web(User $user): array
    {
        $latest = $this->book->latest($user);
        $products = $this->book->products($user);
        $found = [];
        foreach ($this->catalog->build($user)['entries'] as $key => $entry) {
            $byStore = $entry['group'] !== null ? array_values($latest['groups'][(int) $entry['group']->getId()] ?? []) : [];
            foreach ($entry['articles'] as $article) {
                $byStore = [...$byStore, ...array_values($latest['products'][(int) $article['product']->getId()] ?? [])];
            }
            foreach ($byStore as $price) {
                if ($price['source'] === CoursePriceObservation::SOURCE_WEB) {
                    $found[$key][] = [
                        'day' => $price['date']->format('Y-m-d'),
                        'unitPrice' => $price['unitPrice'],
                        'unit' => $price['unit'],
                        'content' => $price['content'],
                        'count' => $price['count'],
                        'article' => $price['productId'] !== null ? $products[$price['productId']]->getPublicId() : '',
                        'name' => $price['label'],
                        'storeId' => $price['storeId'],
                        'storeName' => $price['storeName'],
                        'chain' => null,
                        'source' => $price['source'],
                        'discounted' => (bool) ($price['discounted'] ?? false),
                    ];
                }
            }
        }

        return $found;
    }
}
