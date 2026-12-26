<?php

namespace App\Service\Course;

use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;

/**
 * « Prix à vérifier »: les articles dont le prix, ramene a l'unite de comparaison de leur type, est tres loin de ceux
 * des autres articles du type. C'est le plus souvent un contenu faux (100 g notes pour un paquet de 350 g). Rien n'est
 * corrige ici: c'est une liste de verification.
 *
 * La regle, a un seul endroit (far()): face a au moins deux autres articles, plus de FACTOR fois leur mediane, ou moins
 * d'un FACTOR-ieme; face a un seul autre, un rapport de plus de PAIR_FACTOR (les deux articles sont alors listes, rien
 * ne dit lequel est faux). Un prix en promotion ne sert jamais de repere aux autres.
 *
 * Un article seul dans son type se compare aux articles de sa sous-categorie (lonely()): signale au-dela de
 * $courseSubcategoryFactor fois leur mediane, et seulement s'ils sont au moins $courseSubcategoryMin.
 *
 * Un prix confirme (« Ce prix est juste ») revient quand un achat fait depuis, hors promotion, s'ecarte de plus de
 * FACTOR fois du prix confirme (boughtSince()); un autre contenu ou un autre type retirent la confirmation
 * (CourseProduct).
 */
final class CoursePriceOutliers
{
    public const FACTOR = 3.0;
    public const PAIR_FACTOR = 5.0;

    /**
     * Reglages: app.courses.price_check_subcategory_factor et app.courses.price_check_subcategory_min
     * (config/services.yaml).
     */
    public function __construct(private readonly float $courseSubcategoryFactor = 10.0, private readonly int $courseSubcategoryMin = 3)
    {
    }

    /**
     * @param array<array-key, array{price: float, promotion: bool}> $articles prix de chaque article du type, dans la meme unite
     *
     * @return array<array-key, array{around: float, others: int}> les articles loin des autres: mediane des autres, et combien ils sont
     */
    public static function far(array $articles): array
    {
        $far = [];
        foreach ($articles as $key => $article) {
            $others = [];
            foreach ($articles as $otherKey => $other) {
                if ($otherKey !== $key && !$other['promotion'] && $other['price'] > 0) {
                    $others[] = $other['price'];
                }
            }
            if ($others === [] || $article['price'] <= 0) {
                continue;
            }
            $around = self::median($others);
            $factor = count($others) === 1 ? self::PAIR_FACTOR : self::FACTOR;
            if ($article['price'] > $around * $factor || $article['price'] * $factor < $around) {
                $far[$key] = ['around' => $around, 'others' => count($others)];
            }
        }

        return $far;
    }

    /**
     * Le prix confirme et l'achat fait depuis a un prix tres different, ou null. Le prix confirme n'est pas garde:
     * c'est le dernier prix connu a cette date (tickets deja confirmes alors, et autres sources), ramene a l'unite du
     * type.
     *
     * @param list<array<string, mixed>> $prices achats et autres prix de l'article; « knownAt »: quand un achat est entre dans l'historique
     *
     * @return array{validated: array<string, mixed>, bought: array<string, mixed>}|null le plus recent de ces achats
     */
    public static function boughtSince(array $prices, \DateTimeInterface $checkedAt, string $unit): ?array
    {
        $day = $checkedAt->format('Y-m-d');
        $before = array_filter($prices, static fn (array $price): bool => $price['date']->format('Y-m-d') <= $day);
        $known = static fn (array $price): bool => ($price['knownAt'] ?? null) === null || $price['knownAt'] <= $checkedAt;
        // Un ticket reouvert puis reconfirme depuis n'est plus « connu alors »: a defaut, sa date d'achat suffit.
        $validated = self::lastPrice(array_filter($before, $known), $unit) ?? self::lastPrice($before, $unit);
        if ($validated === null) {
            return null;
        }
        $reference = (float) $validated['compare']['price'];
        $since = array_filter($prices, static function (array $price) use ($known, $day, $validated, $reference): bool {
            if ($price['source'] !== CoursePriceObservation::SOURCE_TICKET || $price['compare'] === null || $price['date'] < $validated['date'] || ($price['date']->format('Y-m-d') <= $day && $known($price))) {
                return false;
            }
            $value = (float) $price['compare']['price'];

            return !self::isPromotion($price) && ($value > $reference * self::FACTOR || $value * self::FACTOR < $reference);
        });
        $bought = self::lastPrice($since, $unit);

        return $bought !== null ? ['validated' => $validated, 'bought' => $bought] : null;
    }

    /**
     * Ce qui annule la confirmation d'un article (« Ce prix est juste »): boughtSince(), dans l'unite de son type.
     *
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $article
     *
     * @return array{validated: array<string, mixed>, bought: array<string, mixed>}|null
     */
    public static function changedSince(array $entry, array $article): ?array
    {
        $checkedAt = $article['product']->getPriceCheckedAt();
        if ($checkedAt === null || !self::compares($entry)) {
            return null;
        }
        $others = array_filter($article['prices'], static fn (array $price): bool => $price['source'] !== CoursePriceObservation::SOURCE_TICKET);

        return self::boughtSince([...($article['history'] ?? []), ...array_values($others)], $checkedAt, $entry['unit']);
    }

    /** @param array<string, mixed> $entry */
    private static function compares(array $entry): bool
    {
        return $entry['compareUnit'] !== null || in_array($entry['unit'], [CourseProduct::UNIT_KG, CourseProduct::UNIT_L], true);
    }

    /**
     * Les articles a verifier de tout le catalogue, le plus gros ecart d'abord (a ecart egal, le plus cher). Les
     * articles au prix confirme (« Ce prix est juste ») n'y figurent pas (sauf nouvel achat tres different), mais leur
     * prix reste un repere pour les autres.
     *
     * @param array<string, array<string, mixed>> $entries CourseCatalog::build()['entries']
     *
     * @return list<array{entry: array<string, mixed>, article: array<string, mixed>, price: array<string, mixed>, reason: string, fix: string, gap: float}>
     *                                                                                                                                                    fix: ou se corrige le contenu: « article », « ticket » (lu ou saisi sur la ligne) ou « none » (achete au poids)
     */
    public function rows(array $entries): array
    {
        $rows = [];
        foreach ($entries as $entry) {
            // Sans unite de comparaison (prix « tel que vendu »), deux articles du type ne se comparent pas.
            if (!self::compares($entry)) {
                continue;
            }
            foreach ($entry['articles'] as $article) {
                $checkedAt = $article['product']->getPriceCheckedAt();
                $change = self::changedSince($entry, $article);
                if ($change === null) {
                    continue;
                }
                [$suspect, $fix] = self::suspect($article, $change['bought'], $entry);
                [$old, $new] = [(float) $change['validated']['compare']['price'], (float) $change['bought']['compare']['price']];
                $rows[] = [
                    'entry' => $entry,
                    'article' => $article,
                    'price' => $change['bought'],
                    'reason' => sprintf('Validé à %s le %s, acheté depuis à %s : %s.', CourseUnits::price($old, $entry['unitLabel']), $checkedAt->format('d/m/Y'), CourseUnits::price($new, $entry['unitLabel']), $suspect),
                    'fix' => $fix,
                    'gap' => max($new / $old, $old / $new),
                ];
            }
            $prices = [];
            foreach ($entry['articles'] as $index => $article) {
                $price = self::lastPrice($article['prices'], $entry['unit']);
                if ($price !== null) {
                    $prices[$index] = $price;
                }
            }
            foreach (self::far(array_map(static fn (array $price): array => ['price' => (float) $price['compare']['price'], 'promotion' => self::isPromotion($price)], $prices)) as $index => $gap) {
                $article = $entry['articles'][$index];
                if ($article['product']->getPriceCheckedAt() !== null) {
                    continue;
                }
                $price = $prices[$index];
                $value = (float) $price['compare']['price'];
                [$suspect, $fix] = self::suspect($article, $price, $entry);
                $rows[] = [
                    'entry' => $entry,
                    'article' => $article,
                    'price' => $price,
                    'reason' => sprintf(
                        '%s, alors que %s : %s.',
                        CourseUnits::price($value, $entry['unitLabel']),
                        self::others($gap, count($entry['articles']) - 1, $entry['unitLabel']),
                        $suspect
                    ),
                    'fix' => $fix,
                    'gap' => max($value / $gap['around'], $gap['around'] / $value),
                ];
            }
        }
        $rows = [...$rows, ...$this->lonely($entries)];
        // A ecart egal (deux articles seulement), le plus cher d'abord: un contenu trop petit gonfle le prix.
        usort($rows, static fn (array $a, array $b): int => round($b['gap'], 4) <=> round($a['gap'], 4) ?: CourseOrder::compare($a['entry']['name'], $b['entry']['name']) ?: $b['price']['compare']['price'] <=> $a['price']['compare']['price']);

        return $rows;
    }

    /**
     * Les articles seuls dans leur type dont le prix depasse de beaucoup ceux de leur sous-categorie. Seulement
     * au-dessus: un contenu trop petit gonfle le prix. Memes unite et nom d'unite (« œuf », « couche »); une promotion
     * ne sert pas de repere.
     *
     * @param array<string, array<string, mixed>> $entries
     *
     * @return list<array<string, mixed>> memes lignes que rows()
     */
    private function lonely(array $entries): array
    {
        $known = [];
        $alone = [];
        foreach ($entries as $entry) {
            if (($entry['sub'] ?? null) === null || !self::compares($entry)) {
                continue;
            }
            $shelf = implode('|', [$entry['sub'], $entry['unit'], $entry['unitLabel']]);
            foreach ($entry['articles'] as $article) {
                $price = self::lastPrice($article['prices'], $entry['unit']);
                if ($price === null || $price['compare']['price'] <= 0) {
                    continue;
                }
                if (!self::isPromotion($price)) {
                    $known[$shelf][$article['id']] = (float) $price['compare']['price'];
                }
                if (($entry['group'] ?? null) !== null && count($entry['articles']) === 1 && $article['product']->getPriceCheckedAt() === null) {
                    $alone[] = [$shelf, $entry, $article, $price];
                }
            }
        }
        $rows = [];
        foreach ($alone as [$shelf, $entry, $article, $price]) {
            $others = array_values(array_diff_key($known[$shelf] ?? [], [$article['id'] => true]));
            if (count($others) < max(1, $this->courseSubcategoryMin)) {
                continue;
            }
            $around = self::median($others);
            $value = (float) $price['compare']['price'];
            if ($value <= $around * $this->courseSubcategoryFactor) {
                continue;
            }
            [$suspect, $fix] = self::suspect($article, $price, $entry);
            $rows[] = [
                'entry' => $entry,
                'article' => $article,
                'price' => $price,
                'reason' => sprintf(
                    '%s, seul article de son type, alors que les %d autres articles de la sous-catégorie « %s » comparés dans cette unité et dont le prix normal est connu sont autour de %s : %s.',
                    CourseUnits::price($value, $entry['unitLabel']),
                    count($others),
                    (string) ($entry['subName'] ?? ''),
                    CourseUnits::price($around, $entry['unitLabel']),
                    $suspect
                ),
                'fix' => $fix,
                'gap' => $value / $around,
            ];
        }

        return $rows;
    }

    /**
     * Dernier prix de l'article dans l'unite du type: le dernier prix normal; a defaut (toujours vu en promotion), le
     * dernier.
     *
     * @param array<array-key, array<string, mixed>> $prices
     *
     * @return array<string, mixed>|null
     */
    private static function lastPrice(array $prices, string $unit): ?array
    {
        $last = null;
        foreach ($prices as $price) {
            if ($price['compare'] === null || $price['compare']['unit'] !== $unit) {
                continue;
            }
            // Le meme jour, la derniere ligne de ticket: l'historique et les derniers prix par magasin designent ainsi
            // le meme achat.
            if ($last === null || [!self::isPromotion($price), $price['date'], $price['lineId'] ?? 0] > [!self::isPromotion($last), $last['date'], $last['lineId'] ?? 0]) {
                $last = $price;
            }
        }

        return $last;
    }

    /** @param array<string, mixed> $price */
    private static function isPromotion(array $price): bool
    {
        return ($price['promo'] ?? null) !== null || ($price['discounted'] ?? false) || $price['source'] === CoursePriceObservation::SOURCE_OFFER;
    }

    /** @param array{around: float, others: int} $gap */
    private static function others(array $gap, int $inType, string $label): string
    {
        $known = $gap['others'] < $inType ? ' dont le prix normal est connu' : '';

        return $gap['others'] === 1
            ? sprintf('l\'autre article de ce type%s est à %s', $known, CourseUnits::price($gap['around'], $label))
            : sprintf('les %d autres articles de ce type%s sont autour de %s', $gap['others'], $known, CourseUnits::price($gap['around'], $label));
    }

    /**
     * Ce qui est peut-etre faux, et ou cela se corrige.
     *
     * @param array<string, mixed> $article
     * @param array<string, mixed> $price
     * @param array<string, mixed> $entry
     *
     * @return array{string, string}
     */
    private static function suspect(array $article, array $price, array $entry): array
    {
        if ($price['unit'] !== CourseProduct::UNIT_PIECE) {
            return ['il est vendu ' . (CourseUnits::family($price['unit']) === 'volume' ? 'au litre' : 'au poids') . ', c\'est donc le prix lu ou le type de produit qui est peut-être faux', 'none'];
        }
        if ($entry['unit'] === CourseProduct::COMPARE_UNIT) {
            $count = $price['count'];
            if ($count === null) {
                return ['il est compté pour une seule unité, le nombre d\'unités du paquet manque peut-être', 'article'];
            }
            $own = $article['count'] !== null && abs($count - $article['count']) < 0.0005;
            $shown = CourseUnits::quantity($count, CourseProduct::UNIT_PIECE);

            if ($own && $count <= 1.0 && ($article['contentText'] ?? '') !== '') {
                // L'ecran dit « Enregistré aujourd'hui : 2 g »: la phrase parle du meme paquet, dans les memes mots.
                return [sprintf('ce paquet (%s) est compté pour une seule unité, son nombre d\'unités est peut-être faux', $article['contentText']), 'article'];
            }

            return $own
                ? [sprintf('le nombre d\'unités enregistré (%s) est peut-être faux', $shown), 'article']
                : [sprintf('le nombre d\'unités de cet achat (%s) est peut-être faux', $shown), 'ticket'];
        }
        $content = $price['content'] !== null ? CourseUnits::content($price['content']['quantity'], $price['content']['unit']) : '';

        return match ($price['contentSource'] ?? null) {
            'line' => [sprintf('le contenu propre à cet achat (%s) est peut-être faux', $content), 'ticket'],
            'label' => [sprintf('le contenu lu dans le libellé du ticket (%s) est peut-être faux', $content), 'ticket'],
            'source' => [sprintf('le contenu donné avec ce prix (%s) est peut-être faux', $content), 'none'],
            default => [sprintf('le contenu enregistré (%s) est peut-être faux', $content), 'article'],
        };
    }

    /** @param non-empty-list<float> $values */
    private static function median(array $values): float
    {
        sort($values);
        $middle = intdiv(count($values), 2);

        return count($values) % 2 === 1 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
    }
}
