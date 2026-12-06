<?php

namespace App\Repository;

use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseStore;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Acces aux prix observes pour les ecrire (prix publics, prix du web). La lecture des prix pour les
 * ecrans passe par App\Service\Course\CoursePriceBook.
 *
 * @extends ServiceEntityRepository<CoursePriceObservation>
 */
class CoursePriceObservationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CoursePriceObservation::class);
    }

    /** @return CoursePriceObservation[] prix d'une source pour l'utilisateur, les plus recents d'abord */
    public function findBySource(User $user, string $source): array
    {
        return $this->createQueryBuilder('o')
            ->andWhere('o.user = :user')
            ->andWhere('o.source = :source')
            ->setParameter('user', $user)
            ->setParameter('source', $source)
            ->orderBy('o.observedOn', 'DESC')
            ->addOrderBy('o.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /** @return CoursePriceObservation[] prix publics d'un produit, les plus recents d'abord */
    public function findPublicForProduct(User $user, CourseProduct $product): array
    {
        return $this->createQueryBuilder('o')
            ->andWhere('o.user = :user')
            ->andWhere('o.product = :product')
            ->andWhere('o.source = :source')
            ->setParameter('user', $user)
            ->setParameter('product', $product)
            ->setParameter('source', CoursePriceObservation::SOURCE_PUBLIC)
            ->orderBy('o.observedOn', 'DESC')
            ->addOrderBy('o.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function findOneByOrigin(User $user, string $origin, string $originRef): ?CoursePriceObservation
    {
        return $this->findOneBy(['user' => $user, 'origin' => $origin, 'originRef' => $originRef]);
    }

    /** @return CoursePriceObservation[] prix du web deja releves pour cette fiche dans ce magasin */
    public function findWebFor(User $user, CourseStore $store, ?CourseProductGroup $group, ?CourseProduct $product): array
    {
        return $this->findBy(['user' => $user, 'store' => $store, 'group' => $group, 'product' => $product, 'source' => CoursePriceObservation::SOURCE_WEB]);
    }
}
