<?php

namespace App\Repository;

use App\Entity\CourseExternalPrice;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CourseExternalPrice> */
class CourseExternalPriceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CourseExternalPrice::class);
    }

    /** @return CourseExternalPrice[] prix publics d'un produit, les plus recents d'abord */
    public function findForProduct(User $user, \App\Entity\CourseProduct $product): array
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.user = :user')
            ->andWhere('p.product = :product')
            ->setParameter('user', $user)
            ->setParameter('product', $product)
            ->orderBy('p.observedOn', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function findOneBySource(User $user, string $source, string $sourceId): ?CourseExternalPrice
    {
        return $this->findOneBy(['user' => $user, 'source' => $source, 'sourceId' => $sourceId]);
    }
}
