<?php

namespace App\Service\Course;

use App\Service\RequestText;

/**
 * Contenu d'un article saisi dans une liste (« Articles à compléter », « Prix à vérifier »): nombre d'unites × contenu
 * d'une unite. Une case vide ne dit rien; une case qui n'est pas un nombre plus grand que zero refuse toute sa ligne.
 */
final class CourseTypedContent
{
    /**
     * @param array<array-key, mixed> $row
     *
     * @return array{count: ?float, each: ?float, refused: ?string} refused: la saisie illisible, telle quelle
     */
    public static function read(array $row): array
    {
        $refused = null;
        $number = static function (string $name) use ($row, &$refused): ?float {
            $typed = trim(RequestText::of($row[$name] ?? null));
            $read = CourseNumbers::tryParse($typed);
            if ($typed !== '' && ($read === null || round($read, 3) <= 0)) {
                $refused ??= $typed;
            }

            return $read;
        };
        [$count, $each] = [$number('unitCount'), $number('unitQuantity')];

        return $refused === null ? ['count' => $count, 'each' => $each, 'refused' => null] : ['count' => null, 'each' => null, 'refused' => $refused];
    }

    /** Une ligne refusee, dans le message: « Beurre (« 250 g ») ». */
    public static function named(string $article, string $typed): string
    {
        return sprintf('%s (« %s »)', $article, mb_substr($typed, 0, 40));
    }

    /** @param array<string, string> $named lignes refusees (named()) */
    public static function message(array $named): string
    {
        return (count($named) > 1 ? count($named) . ' lignes n\'ont pas été enregistrées' : '1 ligne n\'a pas été enregistrée') . ' : ' . implode(', ', $named)
            . '. Écrivez un nombre plus grand que zéro ; l\'unité se choisit à côté.';
    }

    /**
     * Les lignes refusees, telles que saisies, dans la forme des champs (templates/courses/_content_fields.html.twig).
     *
     * @param array<array-key, mixed> $rows
     * @param list<string>            $ids
     *
     * @return array<string, array{count: string, each: string, unit: string}>
     */
    public static function shown(array $rows, array $ids): array
    {
        $shown = [];
        foreach ($ids as $id) {
            $row = is_array($rows[$id] ?? null) ? $rows[$id] : [];
            $shown[$id] = ['count' => RequestText::of($row['unitCount'] ?? null), 'each' => RequestText::of($row['unitQuantity'] ?? null), 'unit' => RequestText::of($row['contentUnit'] ?? null)];
        }

        return $shown;
    }
}
