<?php

namespace App\Service\Course;

use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\User;
use App\Repository\CourseSettingsRepository;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Signale, a la relecture d'un ticket, une ligne dont le prix lu s'ecarte fortement du dernier prix connu du produit.
 *
 * Une lecture optique qui prend « 3 x 1,41 » pour un prix a l'unite de 4,23 € est ainsi detectee.
 *
 * Le dernier prix connu vient du releve unique (App\Service\Course\CoursePriceBook): le prix normal le
 * plus recent du produit, toutes enseignes confondues, sans les offres, les promotions ni les prix plus
 * vieux que le delai des reglages. La comparaison se fait au kilo ou au litre quand la contenance se lit
 * des deux cotes, sinon a unite de vente egale et pour le meme paquet; a defaut, rien n'est signale. C'est un signalement: la
 * confirmation du ticket n'est jamais bloquee. Les seuils sont dans config/services.yaml.
 */
final class CourseReceiptPriceCheck implements ResetInterface
{
    public function __construct(
        private readonly CoursePriceBook $book,
        private readonly CourseSettingsRepository $settings,
        private readonly float $coursePriceCheckHigh,
        private readonly float $coursePriceCheckLow,
    ) {
    }

    /**
     * L'ouvrier de la file garde les services d'un travail a l'autre, mais pas les entites: rien de lu pendant un
     * travail ne sert au suivant.
     */
    public function reset(): void
    {
        $this->primed = [];
    }

    /** @var array<int, array<int, array<int, array<string, mixed>>>> derniers prix deja lus, par compte puis par produit */
    private array $primed = [];

    /**
     * Lit en une fois le dernier prix de tous les produits d'un ticket: sa relecture n'interroge pas le releve des prix
     * une fois par ligne.
     *
     * Sans cet appel, check() lit le releve pour son seul produit.
     *
     * @param array<int, ?CourseProduct> $products
     */
    public function prime(User $user, array $products): void
    {
        $wanted = [];
        foreach ($products as $product) {
            if ($product !== null && $product->getId() !== null) {
                $wanted[(int) $product->getId()] = $product;
            }
        }
        if ($wanted === []) {
            return;
        }
        $latest = $this->book->latest($user, array_values($wanted))['products'];
        foreach (array_keys($wanted) as $id) {
            $this->primed[(int) $user->getId()][$id] = $latest[$id] ?? [];
        }
    }

    /**
     * Le contenu et le nombre d'unites propres a une ligne: ce qui est saisi passe devant ce qui est garde de la reunion
     * de deux articles. Un nombre de pieces saisi est un nombre d'unites.
     *
     * @return array{content: array{quantity: float, unit: string}|null, count: float|null}
     */
    public static function own(?float $typed, ?string $typedUnit, ?float $count, ?float $kept, ?string $keptUnit): array
    {
        $typed = $typed !== null && $typed > 0 ? $typed : null;
        $pieces = $typed !== null && $typedUnit === CourseProduct::UNIT_PIECE;
        [$quantity, $unit] = $typed !== null && !$pieces ? [$typed, $typedUnit] : [$kept, $keptUnit];

        return [
            'content' => $quantity !== null && $quantity > 0 && in_array($unit, CourseProduct::CONTENT_UNITS, true) ? ['quantity' => $quantity, 'unit' => $unit] : null,
            'count' => $pieces ? $typed : $count,
        ];
    }

    /**
     * @param array{content: array{quantity: float, unit: string}|null, count: float|null} $own voir own()
     *
     * @return array{known: bool, alert: bool, last?: string, lastDate?: string, lastStore?: string, lastSource?: string, ratio?: float, kind?: string, unit?: string}
     */
    public function check(User $user, CourseProduct $product, float $unitPrice, string $unit, string $label = '', array $own = ['content' => null, 'count' => null]): array
    {
        if ($unitPrice <= 0) {
            return ['known' => false, 'alert' => false];
        }
        $oldBefore = (new \DateTimeImmutable('today'))->modify('-' . $this->settings->forUser($user)->getPriceMaxAgeDays() . ' days');
        $read = CoursePriceBook::measure($label, $unit, $unitPrice, CoursePriceBook::productContent($product), $own['content']);
        // Le paquet de cette ligne: son propre nombre d'unites, sinon celui du libelle, sinon celui de l'article.
        $bought = ['unit' => $unit, 'unitPrice' => $unitPrice, 'count' => $own['count'] ?? $read['count'] ?? $product->getUnitCount()] + $read;
        $bought = CoursePackPrices::known($bought, $product);
        $last = null;
        $prices = $this->primed[(int) $user->getId()][(int) $product->getId()] ?? $this->book->latest($user, [$product])['products'][(int) $product->getId()] ?? [];
        foreach ($prices as $price) {
            if ($price['source'] === CoursePriceObservation::SOURCE_OFFER || ($price['discounted'] ?? false) || $price['date'] < $oldBefore || $price['unitPrice'] <= 0) {
                continue;
            }
            $price = CoursePackPrices::known($price, $product);
            // Dans la mesure commune aux deux paquets quand il y en a une, sinon a unite de vente egale.
            $measure = CoursePackPrices::common($bought, $price, $product);
            if ($measure !== null) {
                $candidate = ['price' => $measure['values'][1], 'against' => $measure['values'][0], 'unit' => $measure['unit'] === CourseProductGroup::COMPARE_UNIT ? $measure['label'] : $measure['unit']];
            } elseif ($price['unit'] === $unit && !CoursePackPrices::differ($bought, $price)) {
                $candidate = ['price' => (float) $price['unitPrice'], 'against' => $unitPrice, 'unit' => $unit];
            } else {
                continue;
            }
            if ($last === null || $price['date'] > $last['date']) {
                $last = $candidate + ['date' => $price['date'], 'store' => (string) $price['storeName'], 'source' => (string) $price['source']];
            }
        }
        if ($last === null || $last['price'] <= 0) {
            return ['known' => false, 'alert' => false];
        }
        $ratio = round($last['against'] / $last['price'], 2);
        $kind = $ratio >= $this->coursePriceCheckHigh ? 'high' : ($ratio <= $this->coursePriceCheckLow ? 'low' : null);

        return [
            'known' => true,
            'alert' => $kind !== null,
            'last' => number_format($last['price'], $last['price'] < 0.1 ? 4 : 2, '.', ''),
            'lastDate' => $last['date']->format('Y-m-d'),
            'lastStore' => $last['store'],
            'lastSource' => match ($last['source']) {
                CoursePriceObservation::SOURCE_WEB => 'web',
                CoursePriceObservation::SOURCE_PUBLIC => 'releve',
                CoursePriceObservation::SOURCE_SHELF => 'rayon',
                default => 'ticket',
            },
            'ratio' => $ratio,
            'kind' => $kind ?? 'none',
            'unit' => $last['unit'],
        ];
    }
}
