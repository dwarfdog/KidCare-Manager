<?php

namespace App\Service\Course;

use App\Doctrine\WriteTransaction;
use App\Entity\CourseAuditLog;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseShopGesture;
use App\Entity\CourseShoppingListItem;
use App\Entity\User;
use App\Repository\CourseShopGestureRepository;
use App\Service\BankEncryptionService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;

/**
 * Deux lignes d'une meme liste qui designent le meme produit (types reunis, articles qui ont suivi, reprise) n'en font
 * plus qu'une: la plus ancienne reste, les quantites s'additionnent. La regle:
 *  - meme type, meme article precis (ou aucun), meme marque, meme unite et meme etat « pris » ou « a prendre »;
 *  - unites differentes: les deux restent, rien ne dit combien de pieces font un kilo;
 *  - l'une prise et l'autre non: les deux restent. Les reunir ferait racheter ce qui est deja dans le chariot, ou
 *    oublier ce qui reste a prendre. C'est aussi la regle de l'ajout (CourseShopListEditor::add()).
 * Une liste archivee ne change pas.
 *
 * Chaque reunion est notee (CourseAuditLog): annuler dans le journal de Claude le changement qui l'a causee rend les
 * deux lignes (release()). Un geste fait hors ligne avant la reunion est refuse et dit a son retour (CourseShopSync).
 */
final class CourseListLineMerger
{
    public const MERGED = 'merged';
    public const OTHER_UNIT = 'unit';
    public const OTHER_STATE = 'checked';
    private const ACTION_MERGE = 'courses.list.merge_lines';
    private const ACTION_SPLIT = 'courses.list.split_lines';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly BankEncryptionService $encryption,
        private readonly CourseAuditLogger $auditLogger,
        private readonly CourseShopGestureRepository $gestures,
    ) {
    }

    /**
     * Reunit les lignes du compte qui peuvent l'etre, et dit celles qui restent a deux. Enregistre.
     *
     * @param CourseProductGroup|CourseProduct|null $only seulement les lignes de ce type, ou de cet article sans type
     *
     * @return list<array{result: string, list: int, name: string, kept: int, other: int, quantity: string}> quantity: celle de la ligne gardee, apres
     */
    public function merge(User $user, CourseProductGroup|CourseProduct|null $only = null): array
    {
        return $this->alone(fn (): array => $this->joinAll($user, $only));
    }

    /** @return list<array{result: string, list: int, name: string, kept: int, other: int, quantity: string}> */
    private function joinAll(User $user, CourseProductGroup|CourseProduct|null $only): array
    {
        $this->entityManager->flush();
        $query = $this->entityManager->createQuery(sprintf(
            'SELECT i FROM %s i JOIN i.shoppingList l WHERE l.user = :user AND l.archivedAt IS NULL AND %s ORDER BY i.id',
            CourseShoppingListItem::class,
            match (true) {
                $only instanceof CourseProductGroup => 'i.group = :only',
                $only instanceof CourseProduct => 'i.product = :only AND i.group IS NULL',
                default => '(i.group IS NOT NULL OR i.product IS NOT NULL)',
            }
        ))->setParameter('user', $user)->setHint(Query::HINT_REFRESH, true);
        if ($only !== null) {
            $query->setParameter('only', $only);
        }
        $groups = [];
        foreach ($query->getResult() as $item) {
            $brand = $item->getEncryptedBrand() !== null ? mb_strtolower((string) $this->encryption->decrypt($item->getEncryptedBrand())) : '';
            $groups[implode('|', [$item->getShoppingList()?->getId(), $item->getGroup()?->getId(), $item->getProduct()?->getId(), $brand])][] = $item;
        }
        $events = [];
        $merged = false;
        foreach ($groups as $items) {
            /** @var array<string, CourseShoppingListItem> $kept */
            $kept = [];
            foreach ($items as $item) {
                $state = $item->getUnit() . '|' . ($item->isChecked() ? 1 : 0);
                if (!isset($kept[$state])) {
                    $first = $kept !== [] ? reset($kept) : null;
                    $kept[$state] = $item;
                    if ($first !== null) {
                        $events[] = $this->event($first->getUnit() !== $item->getUnit() ? self::OTHER_UNIT : self::OTHER_STATE, $first, $item);
                    }
                    continue;
                }
                $events[] = $this->join($user, $kept[$state], $item);
                $merged = true;
            }
        }
        if ($merged) {
            $this->entityManager->flush();
        }

        return $events;
    }

    /**
     * Parmi ces lignes, celles qui ont disparu dans une reunion.
     *
     * @param list<int> $ids
     *
     * @return list<int>
     */
    public function gone(User $user, array $ids): array
    {
        return $ids === [] ? [] : array_values(array_intersect(array_column($this->traces($user, self::ACTION_MERGE), 'gone'), $ids));
    }

    /**
     * Avant de rendre des lignes a leur type d'avant: separe celles qu'une reunion avait jointes a une ligne qui, elle,
     * ne part pas (ou l'inverse). Une ligne retouchee depuis (quantite plus petite, autre unite, prise, retiree) reste
     * telle quelle.
     *
     * @param list<int> $ids lignes a rendre
     *
     * @return list<int> les memes, avec les nouveaux numeros des lignes refaites
     */
    public function release(User $user, array $ids, CourseProductGroup $from, CourseProductGroup $back): array
    {
        return $ids === [] ? [] : $this->alone(fn (): array => $this->separate($user, $ids, $from, $back));
    }

    /**
     * Lit et ecrit les lignes dans une seule transaction: un « + » recu en meme temps attend, au lieu d'etre efface par la
     * somme. L'appelant a deja la sienne: la sienne sert.
     *
     * @template T
     *
     * @param callable(): T $do
     *
     * @return T
     */
    private function alone(callable $do): mixed
    {
        $connection = $this->entityManager->getConnection();
        if ($connection->isTransactionActive()) {
            return $do();
        }
        WriteTransaction::begin($connection);
        try {
            $result = $do();
            $connection->commit();

            return $result;
        } catch (\Throwable $error) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $error;
        }
    }

    /**
     * @param list<int> $ids
     *
     * @return list<int>
     */
    private function separate(User $user, array $ids, CourseProductGroup $from, CourseProductGroup $back): array
    {
        $this->entityManager->flush();
        $splits = $this->traces($user, self::ACTION_SPLIT);
        foreach ($splits as $split) {
            if (in_array($split['gone'], $ids, true)) {
                $ids[] = $split['again'];
            }
        }
        $done = array_column($splits, 'trace');
        foreach (array_reverse($this->traces($user, self::ACTION_MERGE)) as $trace) {
            $leaves = in_array($trace['gone'], $ids, true);
            if (in_array($trace['trace'], $done, true) || $leaves === in_array($trace['kept'], $ids, true)) {
                continue;
            }
            $kept = $this->entityManager->find(CourseShoppingListItem::class, $trace['kept']);
            $list = $kept?->getShoppingList();
            if ($kept !== null && $list !== null) {
                $this->entityManager->refresh($kept);
                $this->entityManager->refresh($list);
            }
            if ($kept === null || $list === null || $list->isArchived() || $kept->getGroup() !== $from || $kept->getUnit() !== $trace['unit'] || $kept->isChecked() !== $trace['checked'] || $kept->getDesiredQuantity() <= $trace['quantity']) {
                continue;
            }
            $kept->setDesiredQuantity($kept->getDesiredQuantity() - $trace['quantity']);
            $again = (new CourseShoppingListItem())->setGroup($leaves ? $back : $from)
                ->setProduct($trace['product'] !== null ? $this->entityManager->find(CourseProduct::class, $trace['product']) : null)
                ->setEncryptedBrand($trace['brand'])->setDesiredQuantity($trace['quantity'])->setUnit($trace['unit'])->setChecked($trace['checked']);
            $list->addItem($again);
            $list->touch();
            $this->entityManager->persist($again);
            $this->note($user, $kept, CourseShopListEditor::OP_QUANTITY);
            $this->entityManager->flush();
            $this->auditLogger->record($user, self::ACTION_SPLIT, 'course_shopping_list_item', $kept->getPublicId(), ['trace' => $trace['trace'], 'gone' => $trace['gone'], 'again' => (int) $again->getId()]);
            if ($leaves) {
                $ids[] = (int) $again->getId();
            }
        }
        $this->entityManager->flush();

        return array_values(array_unique($ids));
    }

    /** @return array{result: string, list: int, name: string, kept: int, other: int, quantity: string} */
    private function join(User $user, CourseShoppingListItem $kept, CourseShoppingListItem $gone): array
    {
        $this->auditLogger->record($user, self::ACTION_MERGE, 'course_shopping_list_item', $kept->getPublicId(), [
            'trace' => $gone->getPublicId(),
            'kept' => (int) $kept->getId(),
            'gone' => (int) $gone->getId(),
            'quantity' => $gone->getDesiredQuantity(),
            'unit' => $gone->getUnit(),
            'checked' => $gone->isChecked(),
            'product' => $gone->getProduct()?->getId(),
            'brand' => $gone->getEncryptedBrand(),
        ]);
        $kept->setDesiredQuantity(min(CourseShopListEditor::MAX_QUANTITY, round($kept->getDesiredQuantity() + $gone->getDesiredQuantity(), 3)));
        $event = $this->event(self::MERGED, $kept, $gone);
        // Un geste plus ancien, encore en attente sur un appareil, ne doit ni ecraser la somme ni toucher la ligne
        // partie.
        $list = $kept->getShoppingList();
        if ($list !== null) {
            $this->gestures->followAdditions($list, $gone->getPublicId(), $kept->getPublicId());
        }
        $this->note($user, $kept, CourseShopListEditor::OP_ADD);
        $this->note($user, $gone, CourseShopListEditor::OP_REMOVE);
        $kept->getShoppingList()?->touch();
        $kept->getShoppingList()?->removeItem($gone);
        $this->entityManager->remove($gone);

        return $event;
    }

    private function note(User $user, CourseShoppingListItem $item, string $op): void
    {
        $list = $item->getShoppingList();
        if ($list !== null) {
            $this->entityManager->persist((new CourseShopGesture())->setUser($user)->setShoppingList($list)->setItemPublicId($item->getPublicId())->setOp($op)
                ->setMadeAtMs(CourseShopListEditor::nowMs())->setGestureId('srv-' . bin2hex(random_bytes(16))));
        }
    }

    /** @return array{result: string, list: int, name: string, kept: int, other: int, quantity: string} */
    private function event(string $result, CourseShoppingListItem $kept, CourseShoppingListItem $other): array
    {
        $name = $kept->getGroup()?->getEncryptedName() ?? $kept->getProduct()?->getEncryptedName();

        return [
            'result' => $result,
            'list' => (int) $kept->getShoppingList()?->getId(),
            'name' => $name !== null ? (string) $this->encryption->decrypt($name) : '',
            'kept' => (int) $kept->getId(),
            'other' => (int) $other->getId(),
            'quantity' => CourseUnits::quantity($kept->getDesiredQuantity(), $kept->getUnit()),
        ];
    }

    /** @return list<array<string, mixed>> ce qui a ete note, du plus ancien au plus recent */
    private function traces(User $user, string $action): array
    {
        return array_column($this->entityManager->createQuery(sprintf('SELECT a.context FROM %s a WHERE a.user = :user AND a.action = :action ORDER BY a.id', CourseAuditLog::class))
            ->setParameter('user', $user)->setParameter('action', $action)->getArrayResult(), 'context');
    }
}
