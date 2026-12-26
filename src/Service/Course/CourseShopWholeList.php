<?php

namespace App\Service\Course;

use App\Entity\CourseShoppingList;
use App\Entity\CourseShoppingListItem;
use App\Entity\User;
use App\Repository\CourseShopGestureRepository;

/**
 * Les gestes qui portent sur toute une liste: « Retirer les articles pris », « Tout décocher », « Terminer cette liste ».
 *
 * Ils ne touchent que les lignes que l'ecran montrait (« lines »: [{ id, quantity, unit, checked }], jointes au geste par
 * l'appareil). Ce qu'un autre appareil a coche, decoche ou ajoute depuis demeure, et un message nomme ces lignes. Sans
 * « lines » (page chargee avant une mise a jour), le geste vaut pour la liste du serveur.
 *
 * Rien n'est enregistre ici: a l'appelant de faire le flush.
 */
final class CourseShopWholeList
{
    public function __construct(
        private readonly CourseShopListEditor $editor,
        private readonly CourseShopGestureRepository $gestures,
        private readonly CourseShopSync $sync,
    ) {
    }

    /**
     * @param array<string, mixed> $data removeChecked, uncheckAll ou completed; lines; id: l'identifiant du geste, qui le
     *                                   fait reconnaitre quand il est renvoye
     *
     * @return array{reason: string, message: string}|null ce que l'ecran doit dire
     */
    public function apply(User $user, CourseShoppingList $list, array $data): ?array
    {
        $shown = self::shown($data);
        $messages = [];
        $logs = [];
        if (($data['uncheckAll'] ?? false) === true) {
            [$messages, $logs] = $this->uncheck($list, $shown);
        }
        if (($data['removeChecked'] ?? false) === true) {
            [$said, $removed] = $this->remove($user, $list, $shown);
            [$messages, $logs] = [[...$messages, ...$said], [...$logs, ...$removed]];
        }
        if (($data['completed'] ?? false) === true && $shown !== null) {
            $messages = [...$messages, ...$this->finished($list, $shown)];
        }
        $note = $messages !== [] ? ['reason' => 'split', 'message' => implode(' ', $messages)] : null;
        $id = self::id($data);
        foreach ($logs as $rank => [$line, $op]) {
            $this->editor->log($user, $list, $line, $op, null, $rank === 0 ? $id : null);
        }
        if ($note !== null && $id !== null && $logs !== []) {
            $this->sync->keepNote($user, $id, $logs[0][1], CourseShopListEditor::nowMs(), $note);
        }

        return $note;
    }

    /** @param array<string, mixed> $data */
    public static function id(array $data): ?string
    {
        $id = $data['id'] ?? null;

        return is_string($id) && $id !== '' && strlen($id) <= 40 ? $id : null;
    }

    /** Reunit deux lignes a prendre du meme produit, quand rien ne les distingue (CourseShopListEditor::rejoin()). */
    public function rejoin(User $user, CourseShoppingList $list, CourseShoppingListItem $item, CourseShoppingListItem $twin): void
    {
        foreach ($this->joined($list, $item, $twin) as [$line, $op]) {
            $this->editor->log($user, $list, $line, $op);
        }
    }

    /** @return list<array{0: string, 1: string}> les gestes a noter: [ligne, op] */
    private function joined(CourseShoppingList $list, CourseShoppingListItem $item, CourseShoppingListItem $twin): array
    {
        if (!$this->editor->rejoin($list, $item, $twin)) {
            return [];
        }
        $this->gestures->followAdditions($list, $twin->getPublicId(), $item->getPublicId());

        return [[$twin->getPublicId(), CourseShopListEditor::OP_REMOVE], [$item->getPublicId(), CourseShopListEditor::OP_ADD]];
    }

    /**
     * @param array<string, array<string, mixed>>|null $shown
     *
     * @return array{0: list<string>, 1: list<array{0: string, 1: string}>} les messages, et les gestes a noter
     */
    private function uncheck(CourseShoppingList $list, ?array $shown): array
    {
        $elsewhere = [];
        $logs = [];
        $known = $shown;
        foreach ($list->getItems() as $item) {
            $id = $item->getPublicId();
            if (!$item->isChecked()) {
                continue;
            }
            if ($shown !== null && ($shown[$id]['checked'] ?? false) !== true) {
                $elsewhere[] = $this->editor->name($item);
                continue;
            }
            $item->setChecked(false);
            $logs[] = [$id, CourseShopListEditor::OP_UNCHECK];
            if ($known !== null) {
                // Le reste d'une coche appartient a la ligne decochee, que l'ecran le montre ou non.
                $known[(string) $this->gestures->restOf($list, $id)] = [];
            }
        }
        // Les parts d'une meme ligne, toutes a prendre, n'en font plus qu'une.
        $lines = array_filter($list->getItems()->toArray(), static fn (CourseShoppingListItem $item): bool => $known === null || isset($known[$item->getPublicId()]));
        foreach ($lines as $item) {
            foreach ($lines as $twin) {
                if ($list->getItems()->contains($item) && $list->getItems()->contains($twin)) {
                    $logs = [...$logs, ...$this->joined($list, $item, $twin)];
                }
            }
        }

        return [self::said($elsewhere, '%s a été coché entre-temps, sans que votre écran le montre : il reste coché.', '%s ont été cochés entre-temps, sans que votre écran les montre : ils restent cochés.'), $logs];
    }

    /**
     * @param array<string, array<string, mixed>>|null $shown
     *
     * @return array{0: list<string>, 1: list<array{0: string, 1: string}>} les messages, et les gestes a noter
     */
    private function remove(User $user, CourseShoppingList $list, ?array $shown): array
    {
        $elsewhere = [];
        $unticked = [];
        $messages = [];
        $logs = [];
        foreach ($list->getItems()->toArray() as $item) {
            $id = $item->getPublicId();
            $line = $shown[$id] ?? [];
            $taken = $shown === null || ($line['checked'] ?? false) === true;
            if (!$item->isChecked() || !$taken) {
                if ($item->isChecked()) {
                    $elsewhere[] = $this->editor->name($item);
                } elseif ($taken && $shown !== null) {
                    $unticked[] = $this->editor->name($item);
                }
                continue;
            }
            // Une ligne prise s'en va pour la quantite de l'ecran, comme avec « Retirer ».
            $less = $shown === null ? 0.0 : CourseShopListEditor::less($item, $line, true, null);
            if ($less === null) {
                $messages[] = CourseShopSync::otherUnit($this->editor->name($item));
            } elseif ($less !== 0.0) {
                $this->editor->step($list, $item, $less, true, false);
                $messages[] = $this->editor->lessNote($item, $line)['message'];
                $logs[] = [$id, CourseShopListEditor::OP_STEP];
            } else {
                $this->editor->change($user, $list, $item, ['remove' => true]);
                $logs[] = [$id, CourseShopListEditor::OP_REMOVE];
            }
        }

        return [[
            ...$messages,
            ...self::said($unticked, '%s a été décoché entre-temps : il reste dans la liste.', '%s ont été décochés entre-temps : ils restent dans la liste.'),
            ...self::said($elsewhere, '%s a été coché entre-temps, sans que votre écran le montre : il reste dans la liste, coché.', '%s ont été cochés entre-temps, sans que votre écran les montre : ils restent dans la liste, cochés.'),
        ], $logs];
    }

    /**
     * Une liste terminee garde toutes ses lignes: le message nomme celles qui sont a prendre sans que l'ecran le montre.
     *
     * @param array<string, array<string, mixed>> $shown
     *
     * @return list<string>
     */
    private function finished(CourseShoppingList $list, array $shown): array
    {
        $left = [];
        foreach ($list->getItems() as $item) {
            if (!$item->isChecked() && ($shown[$item->getPublicId()]['checked'] ?? true) === true) {
                $left[] = $this->editor->name($item);
            }
        }

        return self::said($left, 'La liste est terminée, mais %s est encore à prendre, sans que votre écran le montre. « Rouvrir cette liste » la remet en cours.', 'La liste est terminée, mais %s sont encore à prendre, sans que votre écran les montre. « Rouvrir cette liste » la remet en cours.');
    }

    /**
     * Les lignes que l'ecran montrait, par identifiant; null: l'appareil ne les a pas jointes.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, array<string, mixed>>|null
     */
    private static function shown(array $data): ?array
    {
        if (!is_array($data['lines'] ?? null)) {
            return null;
        }
        $shown = [];
        foreach ($data['lines'] as $line) {
            if (is_array($line) && is_string($line['id'] ?? null)) {
                $shown[$line['id']] = ['quantity' => $line['quantity'] ?? null, 'unit' => $line['unit'] ?? null, 'checked' => ($line['checked'] ?? false) === true];
            }
        }

        return $shown;
    }

    /**
     * @param list<string> $names
     *
     * @return list<string> une phrase, au singulier ou au pluriel; vide sans nom
     */
    private static function said(array $names, string $one, string $several): array
    {
        $names = array_map(static fn (string $name): string => '« ' . $name . ' »', array_values(array_unique($names)));
        if ($names === []) {
            return [];
        }
        $last = array_pop($names);

        return [$names === [] ? sprintf($one, $last) : sprintf($several, implode(', ', $names) . ' et ' . $last)];
    }
}
