<?php

namespace App\Repository;

use App\Entity\CourseProduct;
use App\Entity\CourseProductMergeSuggestion;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CourseProductMergeSuggestion> */
class CourseProductMergeSuggestionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CourseProductMergeSuggestion::class);
    }

    public function findOneForUserByPublicId(User $user, string $publicId): ?CourseProductMergeSuggestion
    {
        return $this->findOneBy(['user' => $user, 'publicId' => $publicId]);
    }

    /** @return CourseProductMergeSuggestion[] propositions en attente dont les deux fiches existent encore */
    public function findPendingForUser(User $user): array
    {
        return $this->createQueryBuilder('s')
            ->innerJoin('s.product', 'p')->addSelect('p')
            ->innerJoin('s.target', 't')->addSelect('t')
            // Les noms usuels des deux fiches sont affiches: ils viennent avec elles.
            ->leftJoin('p.group', 'pg')->addSelect('pg')
            ->leftJoin('t.group', 'tg')->addSelect('tg')
            ->andWhere('s.user = :user')
            ->andWhere('s.status = :status')
            ->andWhere('p.archivedAt IS NULL')
            ->andWhere('t.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->setParameter('status', CourseProductMergeSuggestion::STATUS_PENDING)
            ->orderBy('s.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function countPendingForUser(User $user): int
    {
        return count($this->findPendingForUser($user));
    }

    /** Vrai si ces deux fiches ont deja fait l'objet d'une proposition, quelle qu'en soit l'issue. */
    public function existsForPair(User $user, CourseProduct $a, CourseProduct $b): bool
    {
        return (int) $this->createQueryBuilder('s')
            ->select('COUNT(s.id)')
            ->andWhere('s.user = :user')
            ->andWhere('(s.product = :a AND s.target = :b) OR (s.product = :b AND s.target = :a)')
            ->setParameter('user', $user)->setParameter('a', $a)->setParameter('b', $b)
            ->getQuery()->getSingleScalarResult() > 0;
    }
}
