<?php

namespace App\Service\Course;

/**
 * L'ordre des familles et des sous-categories, le meme partout ou elles sont listees (catalogue, listes
 * deroulantes, page des familles, classement, fiche, reglages): de A a Z sans tenir compte des accents ni
 * des majuscules, « Autres » et « Divers » en dernier.
 */
final class CourseOrder
{
    /** Noms fourre-tout, toujours ranges apres les autres. */
    private const LAST = ['autres' => true, 'autre' => true, 'divers' => true];

    public static function compare(string $a, string $b): int
    {
        $keyA = CourseProductOrganizer::key($a);
        $keyB = CourseProductOrganizer::key($b);

        return (isset(self::LAST[$keyA]) <=> isset(self::LAST[$keyB])) ?: strnatcmp($keyA, $keyB) ?: strcmp($a, $b);
    }

    /**
     * @template T
     *
     * @param iterable<T>         $items
     * @param callable(T): string $name
     *
     * @return list<T>
     */
    public static function sort(iterable $items, callable $name): array
    {
        $items = [...$items];
        usort($items, static fn (mixed $a, mixed $b): int => self::compare($name($a), $name($b)));

        return $items;
    }
}
