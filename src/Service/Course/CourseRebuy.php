<?php

namespace App\Service\Course;

use App\Entity\CourseProduct;
use App\Entity\CourseShoppingList;
use App\Entity\User;
use App\Repository\CourseShopGestureRepository;
use App\Repository\CourseShoppingListRepository;

/**
 * « À racheter bientôt »: les types de produit dont le rythme d'achat dit qu'ils vont manquer.
 *
 *  - Un jour d'achat: un jour ou un ticket confirme et non archive porte le type (plusieurs lignes = un seul jour).
 *  - Le rythme: l'ecart median entre deux jours d'achat, sur les 12 derniers mois, a partir de 3 jours d'achat.
 *  - Propose des que 80 % du rythme est passe depuis le dernier achat, et jusqu'a 3 fois ce rythme.
 *  - Non propose quand il a ete coche depuis TICK_DAYS jours au plus dans une liste ni terminee ni archivee (ticked()).
 *  - Jamais: un type dont la proposition est desactivee sur sa fiche, une famille exclue (Reglages), un article sans
 *    type de produit (compte a part, pour l'affichage).
 * Le rythme est calcule ici; « aujourd'hui » est lu sur l'appareil (assets/alpine/shop/rebuy.js), pour que la page
 * gardee hors reseau reste exacte: la regle de due() y est la meme.
 */
final class CourseRebuy
{
    public const MONTHS = 12;
    public const MIN_DAYS = 3;
    public const FROM = 0.8;
    public const UNTIL = 3.0;
    /** Une coche plus ancienne ne masque pas le type: seuls les tickets confirmes comptent. */
    public const TICK_DAYS = 7;

    public function __construct(
        private readonly CoursePriceBook $book,
        private readonly CourseCatalog $catalog,
        private readonly CourseShoppingListRepository $lists,
        private readonly CourseShopGestureRepository $gestures,
    ) {
    }

    /**
     * Les types qui ont un rythme, proposables ou non aujourd'hui (l'appareil en decide), et la regle.
     *
     * @return array{from: float, until: float, untyped: int, rows: list<array{key: string, every: float, last: string, qty: ?float, unit: ?string}>, tickDays: int, ticked: array<string, array{version: int, days: array<string, string>|\stdClass}>|\stdClass}
     */
    public function forUser(User $user): array
    {
        $catalog = $this->catalog->build($user);
        $rows = [];
        $untyped = 0;
        foreach ($this->purchases($user) as $key => $purchases) {
            $entry = $catalog['entries'][$key] ?? null;
            $rhythm = $entry !== null ? self::rhythm($purchases, new \DateTimeImmutable('today')) : null;
            if ($entry === null || $rhythm === null || ($entry['family'] !== null && $catalog['families'][$entry['family']]['category']->isRebuyExcluded())) {
                continue;
            }
            if ($entry['group'] === null) {
                ++$untyped;
                continue;
            }
            if ($entry['group']->getRebuyHiddenAt() !== null) {
                continue;
            }
            $known = $rhythm['unit'] !== null && self::listed($rhythm['unit'], $entry['unit']);
            $rows[] = ['key' => $key, 'every' => $rhythm['every'], 'last' => $rhythm['last'], 'qty' => $known ? $rhythm['quantity'] : null, 'unit' => $known ? $rhythm['unit'] : null];
        }

        return ['from' => self::FROM, 'until' => self::UNTIL, 'untyped' => $untyped, 'rows' => $rows, 'tickDays' => self::TICK_DAYS, 'ticked' => $this->ticked($user)];
    }

    /**
     * Types coches dans chaque liste ni terminee ni archivee: avec le jour de la coche.
     *
     * Pris en magasin, ils ne sont pas proposes pendant TICK_DAYS jours tant que la liste reste ouverte (l'appareil
     * compte les jours). « version »: l'appareil garde la plus recente de cette lecture et de sa propre copie de la
     * liste.
     *
     * @return array<string, array{version: int, days: array<string, string>|\stdClass}>|\stdClass
     */
    private function ticked(User $user): array|\stdClass
    {
        $ticked = [];
        $open = array_filter($this->lists->findActiveForUser($user), static fn (CourseShoppingList $list): bool => !$list->isCompleted());
        $tickDays = $this->gestures->tickDays($open);
        foreach ($open as $list) {
            $days = [];
            foreach ($list->getItems() as $item) {
                $key = match (true) {
                    !$item->isChecked() => null,
                    $item->getGroup() !== null => 'g' . $item->getGroup()->getPublicId(),
                    $item->getProduct() !== null => $this->catalog->keyOf($item->getProduct()),
                    default => null,
                };
                if ($key !== null) {
                    $days[$key] = max($days[$key] ?? '', $tickDays[$item->getPublicId()]);
                }
            }
            $ticked[$list->getPublicId()] = ['version' => $list->getVersion(), 'days' => $days !== [] ? $days : new \stdClass()];
        }

        return $ticked !== [] ? $ticked : new \stdClass();
    }

    /**
     * Ou en est un type, pour sa fiche.
     *
     * Null pour un article sans type.
     *
     * @param array<string, mixed> $entry fiche de CourseCatalog
     *
     * @return array{hiddenAt: ?\DateTimeInterface, excluded: ?string, days: int, every: ?int, from: ?\DateTimeImmutable, until: ?\DateTimeImmutable}|null
     */
    public function describe(User $user, array $entry): ?array
    {
        if ($entry['group'] === null) {
            return null;
        }
        $today = new \DateTimeImmutable('today');
        $purchases = $this->purchases($user)[$entry['key']] ?? [];
        $rhythm = self::rhythm($purchases, $today);
        $family = $entry['family'] !== null ? $this->catalog->build($user)['families'][$entry['family']]['category'] : null;
        $last = $rhythm !== null ? new \DateTimeImmutable($rhythm['last']) : null;

        return [
            'hiddenAt' => $entry['group']->getRebuyHiddenAt(),
            'excluded' => $family !== null && $family->isRebuyExcluded() ? $family->getName() : null,
            'days' => count(self::totals($purchases, $today)),
            'every' => $rhythm !== null ? (int) round($rhythm['every']) : null,
            // Premier et dernier jour ou il est propose.
            'from' => $last?->modify('+' . (int) ceil(self::FROM * $rhythm['every'] - 1e-9) . ' days'),
            'until' => $last?->modify('+' . (int) floor(self::UNTIL * $rhythm['every'] + 1e-9) . ' days'),
        ];
    }

    /**
     * Rythme d'achat, date du dernier achat et quantite d'un jour d'achat (mediane des totaux par jour), ou null sans
     * au moins MIN_DAYS jours d'achat.
     *
     * La quantite est nulle quand les achats melangent des unites de vente.
     *
     * @param list<array{day: string, quantity: float, unit: string}> $purchases dans n'importe quel ordre; day: AAAA-MM-JJ
     *
     * @return array{every: float, last: string, days: int, quantity: ?float, unit: ?string}|null
     */
    public static function rhythm(array $purchases, \DateTimeImmutable $today): ?array
    {
        $totals = self::totals($purchases, $today);
        $days = array_keys($totals);
        if (count($days) < self::MIN_DAYS) {
            return null;
        }
        $gaps = [];
        for ($index = 1; $index < count($days); ++$index) {
            $gaps[] = self::elapsed($days[$index - 1], $days[$index]);
        }
        $units = [];
        foreach ($totals as $byUnit) {
            $units += $byUnit;
        }
        $unit = count($units) === 1 ? (string) array_key_first($units) : null;
        $quantity = $unit !== null ? self::median(array_column($totals, $unit)) : null;
        if ($quantity !== null) {
            // Une piece ne se coupe pas; un poids ou un volume se lit a deux decimales.
            $quantity = $unit === CourseProduct::UNIT_PIECE ? max(1.0, round($quantity)) : max(0.01, round($quantity, 2));
        }

        return ['every' => self::median($gaps), 'last' => $days[count($days) - 1], 'days' => count($days), 'quantity' => $quantity, 'unit' => $unit];
    }

    /**
     * Vrai quand le type est propose ce jour-la: de 80 % a 3 fois le rythme depuis le dernier achat, bornes comprises.
     */
    public static function due(float $every, string $last, string $today): bool
    {
        $elapsed = self::elapsed($last, $today);

        return $elapsed >= self::FROM * $every - 1e-9 && $elapsed <= self::UNTIL * $every + 1e-9;
    }

    /**
     * Achats de chaque fiche du catalogue, lus sur les tickets confirmes et non archives.
     *
     * Un article archive a quitte le catalogue: ses achats n'y comptent pas.
     *
     * @return array<string, list<array{day: string, quantity: float, unit: string}>>
     */
    private function purchases(User $user): array
    {
        $purchases = [];
        foreach ($this->book->points($user) as $point) {
            if ($point['product']->getArchivedAt() === null) {
                $purchases[$this->catalog->keyOf($point['product'])][] = ['day' => $point['date']->format('Y-m-d'), 'quantity' => (float) $point['quantity'], 'unit' => $point['unit']];
            }
        }

        return $purchases;
    }

    /**
     * Quantite achetee par jour et par unite de vente, jours dans l'ordre, sur les MONTHS derniers mois.
     *
     * @param list<array{day: string, quantity: float, unit: string}> $purchases
     *
     * @return array<string, array<string, float>>
     */
    private static function totals(array $purchases, \DateTimeImmutable $today): array
    {
        $since = $today->modify('-' . self::MONTHS . ' months')->format('Y-m-d');
        $until = $today->format('Y-m-d');
        $totals = [];
        foreach ($purchases as ['day' => $day, 'quantity' => $quantity, 'unit' => $unit]) {
            if ($day >= $since && $day <= $until) {
                $totals[$day][$unit] = ($totals[$day][$unit] ?? 0.0) + $quantity;
            }
        }
        ksort($totals);

        return $totals;
    }

    /** Jours entre deux dates, sans heure ni changement d'heure. */
    private static function elapsed(string $from, string $to): int
    {
        $utc = new \DateTimeZone('UTC');

        return (int) (new \DateTimeImmutable($from, $utc))->diff(new \DateTimeImmutable($to, $utc))->format('%r%a');
    }

    /** @param non-empty-list<int|float> $values */
    private static function median(array $values): float
    {
        sort($values);
        $middle = intdiv(count($values), 2);

        return count($values) % 2 === 1 ? (float) $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
    }

    /**
     * Vrai quand l'unite de vente se choisit sur une ligne de liste de ce type (memes choix que l'ecran: unitChoices,
     * shop/catalogue.js).
     */
    private static function listed(string $unit, string $compared): bool
    {
        return $unit === CourseProduct::UNIT_PIECE
            || ($compared === CourseProduct::UNIT_KG && in_array($unit, [CourseProduct::UNIT_KG, CourseProduct::UNIT_G], true))
            || ($compared === CourseProduct::UNIT_L && $unit === CourseProduct::UNIT_L);
    }
}
