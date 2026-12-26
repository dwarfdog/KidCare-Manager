<?php

namespace App\Service\Course;

use App\Entity\CourseShoppingList;
use App\Entity\CourseShoppingListItem;

/**
 * Une liste telle qu'un ecran la montre: { version, name, completed, lines: [{ id, qty, unit, checked, article }] }. Jointe a
 * « Archiver », elle dit si la liste a change depuis cet affichage.
 */
final class CourseListAsShown
{
    /** @return array{version: int, name: string, completed: bool, lines: list<array{id: string, qty: float, unit: string, checked: bool, article: ?string}>} */
    public static function of(CourseShoppingList $list): array
    {
        return ['version' => $list->getVersion(), 'name' => $list->getName(), 'completed' => $list->isCompleted(), 'lines' => array_values(array_map(static fn (CourseShoppingListItem $item): array => [
            'id' => $item->getPublicId(),
            'qty' => $item->getDesiredQuantity(),
            'unit' => $item->getUnit(),
            'checked' => $item->isChecked(),
            'article' => $item->getGroup() !== null ? $item->getProduct()?->getPublicId() : null,
        ], $list->getItems()->toArray()))];
    }

    /**
     * Vrai quand la liste est, ligne pour ligne, celle que l'ecran montrait; faux sans « lines ».
     *
     * @param array<string, mixed>  $base la liste montree (of())
     * @param array<string, string> $ids  identifiants provisoires de l'appareil => identifiants du serveur
     */
    public static function same(CourseShoppingList $list, array $base, array $ids = []): bool
    {
        if (!is_array($base['lines'] ?? null) || ($base['name'] ?? null) !== $list->getName() || (bool) ($base['completed'] ?? false) !== $list->isCompleted()) {
            return false;
        }
        $line = static fn (string $id, mixed $quantity, mixed $unit, mixed $checked, mixed $article): string => json_encode([$id, number_format(is_numeric($quantity) ? (float) $quantity : 0.0, 3, '.', ''), $unit, (bool) $checked, $article ?: null], JSON_THROW_ON_ERROR);
        $seen = [];
        foreach ($base['lines'] as $row) {
            if (!is_array($row) || !is_string($row['id'] ?? null)) {
                return false;
            }
            $seen[] = $line($ids[$row['id']] ?? $row['id'], $row['qty'] ?? null, $row['unit'] ?? null, $row['checked'] ?? false, is_string($row['article'] ?? null) ? ($ids[$row['article']] ?? $row['article']) : null);
        }
        $now = array_map(static fn (array $row): string => $line($row['id'], $row['qty'], $row['unit'], $row['checked'], $row['article']), self::of($list)['lines']);
        sort($seen);
        sort($now);

        return $seen === $now;
    }

    /**
     * Les lignes de la liste que l'ecran ne montrait pas.
     *
     * @param array<string, mixed> $base
     *
     * @return list<CourseShoppingListItem>
     */
    public static function added(CourseShoppingList $list, array $base): array
    {
        $known = array_column(array_filter(is_array($base['lines'] ?? null) ? $base['lines'] : [], 'is_array'), 'id');

        return array_values(array_filter($list->getItems()->toArray(), static fn (CourseShoppingListItem $item): bool => !in_array($item->getPublicId(), $known, true)));
    }
}
