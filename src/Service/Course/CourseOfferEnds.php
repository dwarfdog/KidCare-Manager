<?php

namespace App\Service\Course;

use App\Entity\CoursePriceObservation;

/**
 * Ce que deviennent les prix quand les offres qui y comptent se terminent, ou qu'une offre deja saisie commence.
 * L'appareil garde ces prix-la avec ceux du jour: sans reseau, le lendemain de la fin d'une offre, il compte le prix
 * normal, et des le premier jour d'une offre son prix, comme le serveur (assets/alpine/shop/prices.js).
 */
final class CourseOfferEnds
{
    public function __construct(private readonly CourseCatalog $catalog)
    {
    }

    /**
     * @template T of array
     *
     * @param array<string, T>                        $now    lignes de liste, ou fiches du releve de prix, par identifiant
     * @param list<string>                            $starts premiers jours (AAAA-MM-JJ) des offres a venir (CoursePriceBook::offerStarts())
     * @param callable(): array<string, T>            $read   les memes, relues pour un autre jour suppose
     * @param callable(T): list<array<string, mixed>> $prices les prix d'une d'elles (CourseShoppingListOptimizer::describe())
     * @param callable(T): array<string, mixed>       $shape  ce qui en est envoye a l'appareil
     *
     * @return array<string, array<string, array<string, mixed>>> par identifiant, puis par premier jour (AAAA-MM-JJ) ou ces prix-la
     *                                                            valent; seulement pour ce qui compte une offre, et les jours ou ses prix changent
     */
    public function after(array $now, array $starts, callable $read, callable $prices, callable $shape): array
    {
        $days = array_fill_keys($starts, true);
        $concerned = [];
        $look = static function (array $rows) use (&$days, &$concerned, $prices): void {
            foreach ($rows as $id => $row) {
                foreach ($prices($row) as $price) {
                    if ($price['source'] === CoursePriceObservation::SOURCE_OFFER) {
                        $concerned[$id] = true;
                        if ($price['until'] !== null) {
                            $days[$price['until']->modify('+1 day')->format('Y-m-d')] = true;
                        }
                    }
                }
            }
        };
        $look($now);
        $write = static fn (array $row): string => json_encode($shape($row), JSON_THROW_ON_ERROR);
        $known = [];
        $after = [];
        while ($days !== []) {
            ksort($days);
            $day = (string) array_key_first($days);
            unset($days[$day]);
            // Une offre lue ce jour-la finit ce jour-la ou plus tard: la boucle avance toujours.
            $rows = $this->catalog->onDay(new \DateTimeImmutable($day), $read);
            $look($rows);
            foreach (array_intersect_key($rows, $concerned) as $id => $row) {
                $known[$id] ??= $write($now[$id]);
                $text = $write($row);
                if ($text !== $known[$id]) {
                    $known[$id] = $text;
                    $after[$id][$day] = $shape($row);
                }
            }
        }

        return $after;
    }
}
