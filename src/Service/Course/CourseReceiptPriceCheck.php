<?php

namespace App\Service\Course;

use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\User;
use App\Repository\CourseSettingsRepository;

/**
 * A la relecture d'un ticket: le prix lu d'une ligne s'ecarte-t-il fort du dernier prix connu du produit ?
 * Une lecture optique qui prend « 3 x 1,41 » pour un prix a l'unite de 4,23 € se voit ainsi tout de suite.
 *
 * Le dernier prix connu vient du releve unique (App\Service\Course\CoursePriceBook): le prix normal le
 * plus recent du produit, toutes enseignes confondues, sans les offres, les promotions ni les prix plus
 * vieux que le delai des reglages. La comparaison se fait au kilo ou au litre quand la contenance se lit
 * des deux cotes, sinon a unite de vente egale; a defaut, rien n'est signale. C'est un signalement: la
 * confirmation du ticket n'est jamais bloquee. Les seuils sont dans config/services.yaml.
 */
final class CourseReceiptPriceCheck
{
    public function __construct(
        private readonly CoursePriceBook $book,
        private readonly CourseSettingsRepository $settings,
        private readonly float $coursePriceCheckHigh,
        private readonly float $coursePriceCheckLow,
    ) {
    }

    /** @var array<int, array<int, array<int, array<string, mixed>>>> derniers prix deja lus, par compte puis par produit */
    private array $primed = [];

    /**
     * Lit en une fois le dernier prix de tous les produits d'un ticket: sa relecture n'interroge plus le
     * releve des prix une fois par ligne. Sans cet appel, check() lit le releve pour son seul produit.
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
     * @return array{known: bool, alert: bool, last?: string, lastDate?: string, lastStore?: string, lastSource?: string, ratio?: float, kind?: string, unit?: string}
     */
    public function check(User $user, CourseProduct $product, float $unitPrice, string $unit, string $label = ''): array
    {
        if ($unitPrice <= 0) {
            return ['known' => false, 'alert' => false];
        }
        $oldBefore = (new \DateTimeImmutable('today'))->modify('-' . $this->settings->forUser($user)->getPriceMaxAgeDays() . ' days');
        $read = CoursePriceBook::measure($label, $unit, $unitPrice, CoursePriceBook::productContent($product));
        $last = null;
        $prices = $this->primed[(int) $user->getId()][(int) $product->getId()] ?? $this->book->latest($user, [$product])['products'][(int) $product->getId()] ?? [];
        foreach ($prices as $price) {
            if ($price['source'] === CoursePriceObservation::SOURCE_OFFER || ($price['discounted'] ?? false) || $price['date'] < $oldBefore || $price['unitPrice'] <= 0) {
                continue;
            }
            // Au kilo ou au litre quand c'est possible des deux cotes, sinon a unite de vente egale.
            if ($read['referencePrice'] !== null && $price['referencePrice'] !== null && $price['referenceUnit'] === $read['referenceUnit']) {
                $candidate = ['price' => (float) $price['referencePrice'], 'against' => (float) $read['referencePrice'], 'unit' => (string) $price['referenceUnit']];
            } elseif ($price['unit'] === $unit) {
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
            'last' => number_format($last['price'], 2, '.', ''),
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
