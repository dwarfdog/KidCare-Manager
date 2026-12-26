<?php

namespace App\Repository;

use App\Entity\CareSlotPreset;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use App\Entity\Nanny;
use App\Entity\User;

/** @extends ServiceEntityRepository<CareSlotPreset> */
class CareSlotPresetRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CareSlotPreset::class);
    }

    /**
     * Vignettes actives, rangees par heure de debut puis de fin; avec une nounou, les siennes et celles communes a
     * toutes.
     *
     * @return CareSlotPreset[]
     */
    public function findActive(User $user, ?Nanny $nanny = null): array
    {
        $qb = $this->createQueryBuilder('p')
            ->andWhere('p.user = :user')
            ->andWhere('p.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->orderBy('p.startTime', 'ASC')
            ->addOrderBy('p.endTime', 'ASC');
        if ($nanny !== null) {
            $qb->andWhere('p.nanny IS NULL OR p.nanny = :nanny')->setParameter('nanny', $nanny);
        }

        return $qb->getQuery()->getResult();
    }

    public function findOneForUser(User $user, string $publicId): ?CareSlotPreset
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.user = :user')
            ->andWhere('p.publicId = :publicId')
            ->andWhere('p.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->setParameter('publicId', $publicId)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
