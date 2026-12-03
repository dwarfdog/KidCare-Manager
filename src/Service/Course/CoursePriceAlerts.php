<?php

namespace App\Service\Course;

use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\User;
use App\Repository\CourseSettingsRepository;
use App\Service\BankEncryptionService;

/**
 * Ce qui a bouge sur les produits d'habitude (achetes au moins deux fois en six mois), calcule sur le
 * releve unique des prix (App\Service\Course\CoursePriceBook):
 *  - hausse ou baisse: l'ecart entre le premier et le dernier prix normal des derniers mois, sur le meme
 *    article (meme enseigne et meme libelle, a defaut prix au kilo ou au litre lu sur les tickets);
 *  - paquet reduit: dans la meme enseigne, la contenance lue sur le ticket a baisse alors que le prix du
 *    paquet n'a pas baisse;
 *  - moins cher ailleurs: le dernier prix au kilo ou au litre du produit dans un autre magasin d'habitude est
 *    plus bas que dans le magasin du dernier achat (un produit sans contenance connue ne se compare pas).
 *    Les promotions et les prix anciens n'entrent pas en compte.
 * Le seuil (en pour cent) et la periode (en mois) sont dans config/services.yaml.
 */
final class CoursePriceAlerts
{
    public const HABIT_MONTHS = 6;
    public const HABIT_PURCHASES = 2;

    public const KIND_RISE = 'rise';
    public const KIND_DROP = 'drop';
    public const KIND_SHRINK = 'shrink';
    public const KIND_ELSEWHERE = 'elsewhere';

    public function __construct(
        private readonly CoursePriceBook $book,
        private readonly CourseProductPriceAnalyticsService $analytics,
        private readonly CourseCatalog $catalog,
        private readonly CourseSettingsRepository $settings,
        private readonly BankEncryptionService $encryption,
        private readonly int $courseAlertPercent,
        private readonly int $courseAlertMonths,
    ) {
    }

    /**
     * Les alertes, les plus forts ecarts d'abord.
     *
     * @return list<array{kind: string, key: string, name: string, percent: float, title: string, detail: string}>
     */
    public function forUser(User $user): array
    {
        $today = new \DateTimeImmutable('today');
        $habitSince = $today->modify('-' . self::HABIT_MONTHS . ' months');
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
        foreach ($byProduct as $productId => $points) {
            if (count(array_filter($points, static fn (array $point): bool => $point['date'] >= $habitSince)) < self::HABIT_PURCHASES) {
                continue;
            }
            $last = end($points);
            /** @var CourseProduct $product */
            $product = $last['product'];
            $base = ['key' => $this->catalog->keyOf($product), 'name' => $this->encryption->decrypt($product->getEncryptedName())];

            // 1. Hausse ou baisse sur la periode, dans l'enseigne du dernier achat: changer de magasin n'est pas une hausse
            //    (c'est le « moins cher ailleurs » qui le dit).
            $chain = self::chain($last);
            $change = $this->analytics->changeOf(array_values(array_filter($points, static fn (array $point): bool => $point['date'] >= $since && self::chain($point) === $chain)));
            if ($change !== null && abs($change['percent']) >= $this->courseAlertPercent) {
                $rise = $change['percent'] > 0;
                $alerts[] = $base + [
                    'kind' => $rise ? self::KIND_RISE : self::KIND_DROP,
                    'percent' => $change['percent'],
                    'title' => sprintf('%s : %s %s %%', $base['name'], $rise ? '+' : '−', self::number(abs($change['percent']), 0)),
                    'detail' => sprintf(
                        '%s → %s%s, du %s au %s%s.',
                        self::price($change['first'], $change['unit']),
                        self::price($change['last'], $change['unit']),
                        $change['lastStore'] === null ? '' : ($change['firstStore'] === $change['lastStore'] ? ' chez ' . $change['lastStore'] : ' (' . $change['firstStore'] . ' puis ' . $change['lastStore'] . ')'),
                        $change['firstDate']->format('d/m/Y'),
                        $change['lastDate']->format('d/m/Y'),
                        $change['basis'] === 'reference' ? ' (prix ramené à l\'unité, lu sur les tickets)' : ''
                    ),
                ];
            }

            // 2. Paquet reduit: meme enseigne, contenance lue sur le ticket en baisse, prix du paquet qui ne baisse pas.
            $shrink = $this->shrink($points, $since);
            if ($shrink !== null) {
                [$before, $after] = $shrink;
                $percent = round(($before['content']['quantity'] - $after['content']['quantity']) / $before['content']['quantity'] * 100, 1);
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

            // 3. Moins cher ailleurs, dans un autre magasin d'habitude. Un produit peut reunir des paquets de tailles
            //    differentes: seuls des prix au kilo ou au litre se comparent d'un magasin a l'autre.
            $home = $last['store'] !== null ? ($latest[$productId][(int) $last['store']->getId()] ?? null) : null;
            if ($home !== null && self::regular($home, $oldBefore)) {
                $cheaper = null;
                foreach ($latest[$productId] as $storeId => $price) {
                    if ($storeId === (int) $last['store']->getId() || !self::regular($price, $oldBefore) || !$price['store']->isUsual() || $price['referenceUnit'] !== $home['referenceUnit']) {
                        continue;
                    }
                    if ($price['referencePrice'] <= $home['referencePrice'] * (1 - $this->courseAlertPercent / 100) && ($cheaper === null || $price['referencePrice'] < $cheaper['referencePrice'])) {
                        $cheaper = $price;
                    }
                }
                if ($cheaper !== null) {
                    $percent = round(($home['referencePrice'] - $cheaper['referencePrice']) / $home['referencePrice'] * 100, 1);
                    $alerts[] = $base + [
                        'kind' => self::KIND_ELSEWHERE,
                        'percent' => $percent,
                        'title' => sprintf('%s : %s %% de moins chez %s', $base['name'], self::number($percent, 0), $cheaper['storeName']),
                        'detail' => sprintf(
                            '%s (%s) contre %s chez %s, où vous l\'avez acheté le %s.',
                            self::price($cheaper['referencePrice'], $cheaper['referenceUnit']),
                            self::seen($cheaper),
                            self::price($home['referencePrice'], $home['referenceUnit']),
                            $home['storeName'],
                            $last['date']->format('d/m/Y')
                        ),
                    ];
                }
            }
        }
        usort($alerts, static fn (array $a, array $b): int => [abs($b['percent']), $a['name']] <=> [abs($a['percent']), $b['name']]);

        return $alerts;
    }

    /** Seuil et periode en vigueur, pour le dire a l'ecran. */
    public function rule(): array
    {
        return ['percent' => $this->courseAlertPercent, 'months' => $this->courseAlertMonths, 'habitMonths' => self::HABIT_MONTHS, 'habitPurchases' => self::HABIT_PURCHASES];
    }

    /**
     * Le dernier achat et celui qui le precede dans la meme enseigne, quand le paquet a retreci sans que son prix baisse.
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

            return $before['content']['unit'] === $after['content']['unit'] && $after['content']['quantity'] < $before['content']['quantity'] && $after['unitPrice'] >= $before['unitPrice'] - 0.005 ? [$before, $after] : null;
        }

        return null;
    }

    /** @param array<string, mixed> $point */
    private static function chain(array $point): ?string
    {
        return $point['store'] !== null ? CourseChains::fold(CourseChains::of($point['store'], (string) $point['storeName'])) : null;
    }

    /**
     * Un prix normal, recent et ramene au kilo ou au litre: ni offre, ni promotion, ni prix plus vieux que le delai des reglages.
     *
     * @param array<string, mixed> $price
     */
    private static function regular(array $price, \DateTimeImmutable $oldBefore): bool
    {
        return $price['store'] !== null
            && ($price['referencePrice'] ?? null) !== null && $price['referencePrice'] > 0 && ($price['referenceUnit'] ?? null) !== null
            && $price['source'] !== CoursePriceObservation::SOURCE_OFFER
            && !($price['discounted'] ?? false)
            && $price['date'] >= $oldBefore
            && $price['unitPrice'] > 0;
    }

    /** @param array<string, mixed> $price */
    private static function seen(array $price): string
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
        return self::number($value, 2) . ' €' . ($unit !== CourseProduct::UNIT_PIECE ? ' / ' . CourseUnits::label($unit) : '');
    }

    private static function number(float $value, int $decimals): string
    {
        return number_format($value, $decimals, ',', ' ');
    }
}
