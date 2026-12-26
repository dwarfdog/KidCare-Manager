<?php

namespace App\Service\Course;

use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\User;
use App\Repository\CourseSettingsRepository;
use App\Service\FrenchNumber;

/**
 * Ce qui a bouge sur les articles d'habitude (App\Service\Course\CourseHabit, article par article), calcule sur le
 * releve unique des prix (App\Service\Course\CoursePriceBook):
 *  - hausse ou baisse: l'ecart entre le premier et le dernier prix normal des derniers mois, sur le meme
 *    article (meme enseigne et meme libelle, a defaut prix au kilo ou au litre); deux paquets de contenus differents se
 *    comparent au kilo, au litre ou a l'unite, et l'alerte ecrit les deux contenus (CoursePackPrices);
 *  - paquet reduit: dans la meme enseigne, la contenance lue sur le ticket a baisse alors que le prix du
 *    paquet n'a pas baisse;
 *  - moins cher ailleurs: le dernier prix au kilo ou au litre du produit dans un autre magasin d'habitude est
 *    plus bas que dans le magasin du dernier achat (un produit sans contenance connue ne se compare pas).
 *    Les promotions et les prix anciens n'entrent pas en compte, ni un contenu douteux (contradicts()). Un ecart de
 *    plus de courseAlertDoubtfulPercent n'est pas annonce: il est a verifier (doubtful(), ecran « Prix à vérifier »).
 *    Une fois le prix confirme (« Ce prix est juste »), il est annonce comme les autres, tant que la confirmation tient
 *    (confirmed()).
 * Le seuil (en pour cent) et la periode (en mois) sont dans config/services.yaml.
 */
final class CoursePriceAlerts
{
    public const KIND_RISE = 'rise';
    public const KIND_DROP = 'drop';
    public const KIND_SHRINK = 'shrink';
    public const KIND_ELSEWHERE = 'elsewhere';

    public function __construct(
        private readonly CoursePriceBook $book,
        private readonly CourseProductPriceAnalyticsService $analytics,
        private readonly CourseCatalog $catalog,
        private readonly CourseSettingsRepository $settings,
        private readonly CourseArticles $articles,
        private readonly int $courseAlertPercent,
        private readonly int $courseAlertMonths,
        private readonly int $courseAlertDoubtfulPercent,
    ) {
    }

    /**
     * Les alertes, les plus forts ecarts d'abord.
     *
     * @return list<array{kind: string, key: string, name: string, percent: float, title: string, detail: string}>
     */
    public function forUser(User $user): array
    {
        return $this->scan($user)['alerts'];
    }

    /**
     * Les « moins cher ailleurs » dont l'ecart est trop grand pour etre annonce: les deux prix, ramenes a la meme
     * unite.
     *
     * @return list<array{product: CourseProduct, home: array<string, mixed>, cheaper: array<string, mixed>, measure: array{unit: string, label: string, values: array{0: float, 1: float}}, percent: float}>
     */
    public function doubtful(User $user): array
    {
        return $this->scan($user)['doubtful'];
    }

    /** @return array{alerts: list<array{kind: string, key: string, name: string, percent: float, title: string, detail: string}>, doubtful: list<array{product: CourseProduct, home: array<string, mixed>, cheaper: array<string, mixed>, measure: array{unit: string, label: string, values: array{0: float, 1: float}}, percent: float}>} */
    private function scan(User $user): array
    {
        $today = new \DateTimeImmutable('today');
        $habitSince = CourseHabit::since($today);
        $since = $today->modify('-' . $this->courseAlertMonths . ' months');
        $oldBefore = $today->modify('-' . $this->settings->forUser($user)->getPriceMaxAgeDays() . ' days');

        $byProduct = [];
        foreach ($this->book->points($user) as $point) {
            if ($point['product']->getArchivedAt() === null) {
                $byProduct[(int) $point['product']->getId()][] = $point;
            }
        }
        $latest = $this->book->latest($user)['products'];

        $alerts = [];
        $doubtful = [];
        foreach ($byProduct as $productId => $points) {
            $days = [];
            foreach ($points as $point) {
                if ($point['date'] >= $habitSince) {
                    $days[$point['date']->format('Y-m-d')] = true;
                }
            }
            if (!CourseHabit::isUsual(count($days))) {
                continue;
            }
            $last = end($points);
            /** @var CourseProduct $product */
            $product = $last['product'];
            $base = ['key' => $this->catalog->keyOf($product), 'name' => $this->articles->label($product), 'cardName' => $this->articles->cardName($product)];

            // 1. Hausse ou baisse sur la periode, dans l'enseigne du dernier achat: changer de magasin n'est pas une
            //    hausse (c'est le « moins cher ailleurs » qui le dit).
            $chain = self::chain($last);
            $change = $this->analytics->changeOf(array_values(array_filter($points, static fn (array $point): bool => $point['date'] >= $since && self::chain($point) === $chain)));
            if ($change !== null && abs($change['percent']) >= $this->courseAlertPercent) {
                $rise = $change['percent'] > 0;
                $alerts[] = $base + [
                    'kind' => $rise ? self::KIND_RISE : self::KIND_DROP,
                    'percent' => $change['percent'],
                    'title' => sprintf('%s : %s %s %%', $base['name'], $rise ? '+' : '-', self::number(abs($change['percent']), 0)),
                    'detail' => sprintf(
                        '%s → %s%s, du %s au %s%s.',
                        $change['unit'] === CourseProductGroup::COMPARE_UNIT ? $change['firstText'] : self::price($change['first'], $change['unit']),
                        $change['unit'] === CourseProductGroup::COMPARE_UNIT ? $change['lastText'] : self::price($change['last'], $change['unit']),
                        $change['lastStore'] === null ? '' : ($change['firstStore'] === $change['lastStore'] ? ' chez ' . $change['lastStore'] : ' (' . $change['firstStore'] . ' puis ' . $change['lastStore'] . ')'),
                        $change['firstDate']->format('d/m/Y'),
                        $change['lastDate']->format('d/m/Y'),
                        match (true) {
                            $change['firstSize'] !== null => sprintf(' (prix ramené %s ; contenus : « %s » puis « %s »)', CourseUnits::per($change['label']), $change['firstSize'], $change['lastSize']),
                            $change['basis'] === 'reference' && $last['unit'] === CourseProduct::UNIT_PIECE => sprintf(' (prix ramené %s avec le contenu de chaque achat)', CourseUnits::per($change['label'])),
                            default => '',
                        }
                    ),
                ];
            }

            // 2. Paquet reduit: meme enseigne, contenance lue sur le ticket en baisse, prix du paquet qui ne baisse
            //    pas.
            $shrink = $this->shrink($points, $since);
            if ($shrink !== null) {
                [$before, $after] = $shrink;
                $reduced = (float) CourseUnits::convert($after['content']['quantity'], $after['content']['unit'], $before['content']['unit']);
                $percent = round(($before['content']['quantity'] - $reduced) / $before['content']['quantity'] * 100, 1);
                $alerts[] = $base + [
                    'kind' => self::KIND_SHRINK,
                    'percent' => $percent,
                    'title' => sprintf('%s : le paquet est passé de %s à %s', $base['name'], CourseUnits::content($before['content']['quantity'], $before['content']['unit']), CourseUnits::content($after['content']['quantity'], $after['content']['unit'])),
                    'detail' => sprintf(
                        '%s, %s le %s contre %s le %s%s.',
                        abs($after['unitPrice'] - $before['unitPrice']) < 0.005 ? 'Au même prix' : 'Et plus cher',
                        self::price($after['unitPrice'], CourseProduct::UNIT_PIECE),
                        $after['date']->format('d/m/Y'),
                        self::price($before['unitPrice'], CourseProduct::UNIT_PIECE),
                        $before['date']->format('d/m/Y'),
                        $after['storeName'] !== null ? ' chez ' . $after['storeName'] : ''
                    ),
                ];
            }

            // 3. Moins cher ailleurs, dans un autre magasin d'habitude. Un article peut reunir des paquets de tailles
            //    differentes: seuls des prix ramenes a la meme mesure (CoursePackPrices::common()) se comparent d'un
            //    magasin a l'autre.
            $home = $last['store'] !== null ? ($latest[$productId][(int) $last['store']->getId()] ?? null) : null;
            $home = $home !== null ? CoursePackPrices::known($home, $product) : null;
            if ($home !== null && self::regular($home, $oldBefore)) {
                $cheaper = null;
                $doubt = null;
                $confirmed = $this->confirmed($user, $base['key'], $product);
                foreach ($latest[$productId] as $storeId => $price) {
                    $price = CoursePackPrices::known($price, $product);
                    $measure = $storeId !== (int) $last['store']->getId() && self::regular($price, $oldBefore) && $price['store']->isUsual() ? CoursePackPrices::common($home, $price, $product) : null;
                    if ($measure === null) {
                        continue;
                    }
                    $found = ['price' => $price, 'measure' => $measure, 'ratio' => $measure['values'][1] / $measure['values'][0]];
                    if (!$confirmed && $found['ratio'] < 1 - $this->courseAlertDoubtfulPercent / 100) {
                        $doubt = $doubt === null || $found['ratio'] < $doubt['ratio'] ? $found : $doubt;
                        continue;
                    }
                    // Un prix confirme n'est pas ecarte pour un contenu douteux.
                    if (!$confirmed && self::contradicts($home, $price, $product, $measure['unit'] === CourseProductGroup::COMPARE_UNIT)) {
                        continue;
                    }
                    if ($found['ratio'] <= 1 - $this->courseAlertPercent / 100 && ($cheaper === null || $found['ratio'] < $cheaper['ratio'])) {
                        $cheaper = $found;
                    }
                }
                if ($doubt !== null) {
                    $doubtful[] = ['product' => $product, 'home' => $home, 'cheaper' => $doubt['price'], 'measure' => $doubt['measure'], 'percent' => round((1 - $doubt['ratio']) * 100, 1)];
                }
                if ($cheaper !== null) {
                    $percent = round((1 - $cheaper['ratio']) * 100, 1);
                    $measure = $cheaper['measure'];
                    $byUnit = $measure['unit'] === CourseProductGroup::COMPARE_UNIT;
                    $text = static fn (float $value): string => $byUnit ? CourseUnits::price($value, $measure['label']) : self::price($value, $measure['unit']);
                    $cheaper = $cheaper['price'];
                    $sizes = CoursePackPrices::differ($cheaper, $home) ? CoursePackPrices::sizes($cheaper, $home, $byUnit ? $measure['label'] : null) : ['', ''];
                    $alerts[] = $base + [
                        'kind' => self::KIND_ELSEWHERE,
                        'percent' => $percent,
                        'title' => sprintf('%s : %s %% de moins chez %s', $base['name'], self::number($percent, 0), $cheaper['storeName']),
                        'detail' => sprintf(
                            '%s (%s) contre %s chez %s, où vous l\'avez acheté le %s.%s',
                            $text($measure['values'][1]),
                            self::seen($cheaper),
                            $text($measure['values'][0]),
                            $home['storeName'],
                            $last['date']->format('d/m/Y'),
                            $sizes[0] !== '' && $sizes[1] !== '' && $sizes[0] !== $sizes[1] ? sprintf(' Contenus : « %s » et « %s ».', ...$sizes) : ''
                        ),
                    ];
                }
            }
        }
        usort($alerts, static fn (array $a, array $b): int => abs($b['percent']) <=> abs($a['percent']) ?: CourseOrder::compare($a['name'], $b['name']));

        return ['alerts' => $alerts, 'doubtful' => $doubtful];
    }

    /** « Ce prix est juste » a ete dit de cet article, et aucun achat tres different ne l'a annule depuis. */
    private function confirmed(User $user, string $key, CourseProduct $product): bool
    {
        if ($product->getPriceCheckedAt() === null) {
            return false;
        }
        $entry = $this->catalog->entry($user, $key);
        foreach ($entry['articles'] ?? [] as $article) {
            if ($article['product'] === $product) {
                return CoursePriceOutliers::changedSince($entry, $article) === null;
            }
        }

        return true;
    }

    /** Seuil et periode en vigueur, pour le dire a l'ecran. */
    public function rule(): array
    {
        return ['percent' => $this->courseAlertPercent, 'months' => $this->courseAlertMonths, 'habit' => CourseHabit::words()];
    }

    /**
     * Le dernier achat et celui qui le precede dans la meme enseigne, quand le paquet a retreci sans que son prix
     * baisse.
     *
     * @param list<array<string, mixed>> $points
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}|null
     */
    private function shrink(array $points, \DateTimeImmutable $since): ?array
    {
        $sized = array_values(array_filter($points, static fn (array $point): bool => $point['unit'] === CourseProduct::UNIT_PIECE && $point['contentFromLabel'] && $point['content'] !== null && $point['content']['quantity'] > 0 && $point['store'] !== null));
        $after = end($sized);
        if ($after === false || $after['date'] < $since) {
            return null;
        }
        $chain = self::chain($after);
        for ($index = count($sized) - 2; $index >= 0; --$index) {
            $before = $sized[$index];
            if ($before['date']->format('Y-m-d') === $after['date']->format('Y-m-d') || self::chain($before) !== $chain) {
                continue;
            }

            // « 1 L » puis « 900 ml »: les deux contenus se comparent dans la meme unite.
            $reduced = CourseUnits::convert($after['content']['quantity'], $after['content']['unit'], $before['content']['unit']);

            return $reduced !== null && $reduced < $before['content']['quantity'] - 0.0005 && $after['unitPrice'] >= $before['unitPrice'] - 0.005 ? [$before, $after] : null;
        }

        return null;
    }

    /** @param array<string, mixed> $point */
    private static function chain(array $point): ?string
    {
        return $point['store'] !== null ? CourseChains::fold(CourseChains::of($point['store'], (string) $point['storeName'])) : null;
    }

    /**
     * Un prix normal et recent: ni offre, ni promotion, ni prix plus vieux que le delai des reglages.
     *
     * @param array<string, mixed> $price
     */
    private static function regular(array $price, \DateTimeImmutable $oldBefore): bool
    {
        return $price['store'] !== null
            && $price['source'] !== CoursePriceObservation::SOURCE_OFFER
            && !($price['discounted'] ?? false)
            && $price['date'] >= $oldBefore
            && $price['unitPrice'] > 0;
    }

    /**
     * Vrai quand l'ecart entre deux prix du meme article ne tient qu'a un contenu douteux: d'un cote le contenu est lu
     * sur le ticket (« 6X1,15L »), de l'autre il est repris de la fiche, qui en dit un autre (1,15 l) sans saisie
     * manuelle. Le paquet achete est alors inconnu: rien n'est annonce. $counted: les prix se comparent a l'unite, c'est
     * le nombre d'unites qui est examine.
     *
     * @param array<string, mixed> $one
     * @param array<string, mixed> $two
     */
    private static function contradicts(array $one, array $two, CourseProduct $product, bool $counted = false): bool
    {
        if ($counted) {
            // Un nombre inconnu, compte pour 1 piece, est aussi incertain que celui de la fiche.
            $sources = array_map(static fn (array $price): ?string => ($price['countSource'] ?? null) === 'assumed' ? 'article' : $price['countSource'] ?? null, [$one, $two]);

            return $product->getContentSource() !== 'user' && in_array('article', $sources, true) && $sources[0] !== $sources[1] && !CourseUnits::sameCount($one['count'], $two['count']);
        }
        $sources = [$one['contentSource'] ?? null, $two['contentSource'] ?? null];
        if ($product->getContentSource() === 'user' || $one['content'] === null || $two['content'] === null || !in_array('article', $sources, true) || $sources[0] === $sources[1]) {
            return false;
        }
        // Dans la meme unite de reference, comparer les contenus revient a comparer ce que vaudrait un meme prix.
        [$first, $second] = [CourseUnits::reference(1000.0, CourseProduct::UNIT_PIECE, $one['content']), CourseUnits::reference(1000.0, CourseProduct::UNIT_PIECE, $two['content'])];

        return $first !== null && $second !== null && abs($first['price'] - $second['price']) > 0.01 * max($first['price'], $second['price']);
    }

    /** @param array<string, mixed> $price */
    public static function seen(array $price): string
    {
        $date = $price['date']->format('d/m/Y');

        return match ($price['source']) {
            CoursePriceObservation::SOURCE_WEB => 'trouvé sur le web le ' . $date,
            CoursePriceObservation::SOURCE_PUBLIC => 'prix public relevé le ' . $date,
            CoursePriceObservation::SOURCE_SHELF => 'vu en rayon le ' . $date,
            default => 'ticket du ' . $date,
        };
    }

    private static function price(float $value, string $unit): string
    {
        return CourseUnits::sold($value, $unit);
    }

    private static function number(float $value, int $decimals): string
    {
        return FrenchNumber::decimal($value, $decimals);
    }
}
