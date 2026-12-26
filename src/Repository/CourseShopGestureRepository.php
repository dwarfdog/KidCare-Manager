<?php

namespace App\Repository;

use App\Entity\CourseShopGesture;
use App\Entity\CourseShoppingList;
use App\Service\Course\CourseShopListEditor;
use App\Service\Course\CourseShopSync;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CourseShopGesture> */
class CourseShopGestureRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CourseShopGesture::class);
    }

    /**
     * Jour (AAAA-MM-JJ) ou chaque ligne cochee de ces listes l'a ete, par identifiant de ligne: son dernier geste
     * « cocher », a l'horloge du serveur. Sans geste garde (plus de 30 jours, ou ligne reecrite): le jour ou la ligne a
     * ete creee.
     *
     * @param CourseShoppingList[] $lists
     *
     * @return array<string, string>
     */
    public function tickDays(array $lists): array
    {
        $days = [];
        foreach ($lists as $list) {
            foreach ($list->getItems() as $item) {
                if ($item->isChecked()) {
                    $days[$item->getPublicId()] = $item->getCreatedAt()->format('Y-m-d');
                }
            }
        }
        if ($days === []) {
            return [];
        }
        $rows = $this->createQueryBuilder('g')
            ->select('g.itemPublicId AS item, MAX(g.madeAtMs) AS at')
            ->andWhere('g.shoppingList IN (:lists)')
            ->andWhere('g.op = :op')
            ->setParameter('lists', $lists)
            ->setParameter('op', CourseShopListEditor::OP_CHECK)
            ->groupBy('g.itemPublicId')
            ->getQuery()
            ->getArrayResult();
        $zone = new \DateTimeZone(date_default_timezone_get());
        foreach ($rows as $row) {
            if (isset($days[(string) $row['item']])) {
                $days[(string) $row['item']] = (new \DateTimeImmutable('@' . intdiv((int) $row['at'], 1000)))->setTimezone($zone)->format('Y-m-d');
            }
        }

        return $days;
    }

    /** La ligne du reste d'une coche (CourseShopListEditor::keepShown()), la derniere faite pour cette ligne; null: aucune. */
    public function restOf(CourseShoppingList $list, string $itemPublicId): ?string
    {
        return $this->createQueryBuilder('g')
            ->andWhere('g.shoppingList = :list')
            ->andWhere('g.gestureId LIKE :part')
            ->setParameter('list', $list)
            ->setParameter('part', CourseShopListEditor::PART . $itemPublicId . '-%')
            ->orderBy('g.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()?->getItemPublicId();
    }

    /** Les ajouts faits sur une ligne partie dans une autre suivent: la part de chacun reste retrouvable. */
    public function followAdditions(CourseShoppingList $list, string $from, string $to): void
    {
        foreach ($this->findBy(['shoppingList' => $list, 'itemPublicId' => $from, 'op' => CourseShopListEditor::OP_ADD]) as $gesture) {
            $gesture->setItemPublicId($to);
        }
    }

    /**
     * L'heure du dernier geste de cette nature sur une ligne (CourseShopSync::nature()), en millisecondes; 0 sans
     * geste.
     */
    public function latestMs(CourseShoppingList $list, string $itemPublicId, string $nature): int
    {
        $latest = 0;
        foreach ($this->findBy(['shoppingList' => $list, 'itemPublicId' => $itemPublicId]) as $gesture) {
            $latest = CourseShopSync::nature($gesture->getOp()) === $nature ? max($latest, $gesture->getMadeAtMs()) : $latest;
        }

        return $latest;
    }
}
