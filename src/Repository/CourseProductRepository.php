<?php

namespace App\Repository;

use App\Entity\CourseProduct;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CourseProduct> */
class CourseProductRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CourseProduct::class);
    }

    public function findOneForUserByPublicId(User $user, string $publicId): ?CourseProduct
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.user = :user')
            ->andWhere('p.publicId = :publicId')
            ->setParameter('user', $user)
            ->setParameter('publicId', $publicId)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** @return CourseProduct[] */
    public function findActiveForUser(User $user): array
    {
        // Le nom usuel et la famille viennent avec le produit: une seule requete au lieu d'une par produit.
        return $this->createQueryBuilder('p')
            ->addSelect('g', 'c')
            ->leftJoin('p.group', 'g')
            ->leftJoin('p.category', 'c')
            ->andWhere('p.user = :user')
            ->andWhere('p.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->orderBy('p.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Les produits actifs qui portent ce code-barres, ou dont l'identifiant est donne; les plus recents d'abord.
     *
     * @param string $key empreinte du code (App\Service\Course\CourseTextKey::ofBarcode())
     * @param int[]  $ids
     *
     * @return CourseProduct[]
     */
    public function findActiveByBarcode(User $user, string $key, array $ids): array
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.user = :user')
            ->andWhere('p.archivedAt IS NULL')
            ->andWhere('p.textKey = :key OR p.id IN (:ids)')
            ->setParameter('user', $user)
            ->setParameter('key', $key)
            ->setParameter('ids', $ids)
            ->orderBy('p.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Tous les produits de l'utilisateur, archives compris, avec leur nom usuel et leur famille, en une requete.
     *
     * @return CourseProduct[]
     */
    public function findAllForUser(User $user): array
    {
        return $this->createQueryBuilder('p')
            ->addSelect('g', 'c')
            ->leftJoin('p.group', 'g')
            ->leftJoin('p.category', 'c')
            ->andWhere('p.user = :user')
            ->setParameter('user', $user)
            ->getQuery()
            ->getResult();
    }

    /** @return CourseProduct[] */
    public function findArchivedForUser(User $user): array
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.user = :user')
            ->andWhere('p.archivedAt IS NOT NULL')
            ->setParameter('user', $user)
            ->orderBy('p.archivedAt', 'DESC')
            ->getQuery()
            ->getResult();
    }
}
