<?php

namespace App\Service\Course;

use App\Entity\CourseShoppingList;
use App\Entity\User;
use App\Repository\CourseShopGestureRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Rejoue sur une liste les gestes faits sans reseau, envoyes en lot a la reconnexion.
 *
 *  - Un geste deja recu (meme identifiant) n'est pas refait: un envoi rejoue apres une coupure n'ajoute
 *    rien deux fois.
 *  - Entre deux appareils du meme compte, le geste le plus recent l'emporte: un geste plus ancien que le
 *    dernier geste de meme nature recu sur la meme ligne est refuse (« conflict »).
 *  - Une ligne retiree entre-temps: le geste est refuse (« missing »), et l'ecran le dit.
 *
 * Les gestes sont gardes 30 jours.
 */
final class CourseShopSync
{
    public const KEEP_DAYS = 30;
    public const MAX_GESTURES = 500;
    /** Une heure d'appareil en avance de plus de cinq minutes sur le serveur est ramenee a l'heure du serveur. */
    private const MAX_AHEAD_MS = 300_000;

    public function __construct(
        private readonly CourseShopListEditor $editor,
        private readonly CourseShopGestureRepository $gestures,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param array<int, mixed> $gestures chacun: id, at (ISO 8601), op, item, tempId, key, label, quantity, unit, article, store
     * @return array{applied: list<string>, rejected: list<array{id: string, reason: string, message: string}>, idMap: array<string, string>, checks: list<array{item: string, store: string}>}
     */
    public function sync(User $user, CourseShoppingList $list, array $gestures): array
    {
        $applied = [];
        $rejected = [];
        $idMap = [];
        $checks = [];
        $reject = static function (string $id, string $reason, string $message) use (&$rejected): void {
            $rejected[] = ['id' => $id, 'reason' => $reason, 'message' => $message];
        };

        // Ce qui a deja ete recu: par identifiant (rejeu), et le dernier geste de chaque nature par ligne (conflit).
        $known = [];
        $latest = [];
        $removed = [];
        foreach ($this->gestures->findBy(['user' => $user, 'shoppingList' => $list]) as $past) {
            $known[$past->getGestureId()] = $past->getItemPublicId();
            $item = (string) $past->getItemPublicId();
            $nature = self::nature($past->getOp());
            $latest[$item][$nature] = max($latest[$item][$nature] ?? 0, $past->getMadeAtMs());
            if ($past->getOp() === CourseShopListEditor::OP_REMOVE) {
                $removed[$item] = true;
            }
        }

        $rows = [];
        foreach (array_slice(array_values($gestures), 0, self::MAX_GESTURES) as $index => $gesture) {
            if (is_array($gesture)) {
                $rows[] = ['index' => $index, 'at' => self::ms($gesture['at'] ?? null), 'data' => $gesture];
            }
        }
        // Dans l'ordre ou ils ont ete faits; a heure egale, dans l'ordre d'envoi.
        usort($rows, static fn (array $a, array $b): int => [$a['at'], $a['index']] <=> [$b['at'], $b['index']]);

        $changed = false;
        foreach ($rows as $row) {
            $data = $row['data'];
            $id = is_string($data['id'] ?? null) ? trim($data['id']) : '';
            $op = is_string($data['op'] ?? null) ? $data['op'] : '';
            $tempId = is_string($data['tempId'] ?? null) ? $data['tempId'] : '';
            if ($id === '' || strlen($id) > 40 || !in_array($op, CourseShopListEditor::OPS, true)) {
                $reject($id, 'invalid', 'Ce geste n\'a pas été compris.');
                continue;
            }
            if (array_key_exists($id, $known)) {
                // Deja recu: rien n'est refait.
                $applied[] = $id;
                if ($op === CourseShopListEditor::OP_ADD && $tempId !== '' && $known[$id] !== null) {
                    $idMap[$tempId] = $known[$id];
                }
                continue;
            }
            if ($list->isArchived()) {
                $reject($id, 'archived', 'Cette liste est archivée.');
                continue;
            }

            if ($op === CourseShopListEditor::OP_ADD) {
                $result = $this->editor->add($user, $list, $data);
                if ($result['item'] === null) {
                    $reject($id, 'invalid', (string) $result['error']);
                    continue;
                }
                $itemId = $result['item']->getPublicId();
                if ($tempId !== '') {
                    $idMap[$tempId] = $itemId;
                }
            } else {
                $itemId = is_string($data['item'] ?? null) ? $data['item'] : '';
                $itemId = $idMap[$itemId] ?? $itemId;
                $item = $this->editor->find($list, $itemId);
                if ($item === null) {
                    $reject($id, 'missing', isset($removed[$itemId]) ? 'Cet article a été retiré de la liste entre-temps.' : 'Cet article n\'est plus dans la liste.');
                    continue;
                }
                if (($latest[$itemId][self::nature($op)] ?? 0) > $row['at']) {
                    $reject($id, 'conflict', 'Cet article a été modifié plus récemment depuis un autre appareil : ce geste n\'a pas été appliqué.');
                    continue;
                }
                $this->editor->change($user, $list, $item, match ($op) {
                    CourseShopListEditor::OP_CHECK => ['checked' => true],
                    CourseShopListEditor::OP_UNCHECK => ['checked' => false],
                    CourseShopListEditor::OP_QUANTITY => ['quantity' => $data['quantity'] ?? 1],
                    CourseShopListEditor::OP_UNIT => ['unit' => $data['unit'] ?? null],
                    CourseShopListEditor::OP_ARTICLE => ['article' => $data['article'] ?? ''],
                    default => ['remove' => true],
                });
                if ($op === CourseShopListEditor::OP_REMOVE) {
                    $removed[$itemId] = true;
                }
                if ($op === CourseShopListEditor::OP_CHECK && is_string($data['store'] ?? null) && $data['store'] !== '') {
                    $checks[] = ['item' => $itemId, 'store' => $data['store']];
                }
            }
            $this->editor->log($user, $list, $itemId, $op, $row['at'], $id);
            $known[$id] = $itemId;
            $latest[$itemId][self::nature($op)] = max($latest[$itemId][self::nature($op)] ?? 0, $row['at']);
            $applied[] = $id;
            $changed = true;
        }

        if ($changed) {
            $list->touch();
        }
        $this->entityManager->flush();
        $this->purge($user);

        return ['applied' => $applied, 'rejected' => $rejected, 'idMap' => $idMap, 'checks' => $checks];
    }

    /** Oublie les gestes de plus de 30 jours: passe ce delai, un appareil ne rejoue plus rien d'aussi vieux. */
    public function purge(User $user): void
    {
        $this->entityManager->createQuery('DELETE FROM App\\Entity\\CourseShopGesture g WHERE g.user = :user AND g.receivedAt < :limit')
            ->setParameter('user', $user)
            ->setParameter('limit', new \DateTime('-' . self::KEEP_DAYS . ' days'))
            ->execute();
    }

    /** Cocher et decocher sont un meme reglage de la ligne: le dernier des deux l'emporte. */
    private static function nature(string $op): string
    {
        return $op === CourseShopListEditor::OP_UNCHECK ? CourseShopListEditor::OP_CHECK : $op;
    }

    /** Heure de l'appareil en millisecondes; illisible ou trop en avance: celle du serveur. */
    private static function ms(mixed $at): int
    {
        $now = CourseShopListEditor::nowMs();
        if (!is_string($at) || $at === '') {
            return $now;
        }
        try {
            $date = new \DateTimeImmutable($at);
        } catch (\Throwable) {
            return $now;
        }
        $ms = (int) $date->format('Uv');

        return $ms > $now + self::MAX_AHEAD_MS || $ms <= 0 ? $now : $ms;
    }
}
