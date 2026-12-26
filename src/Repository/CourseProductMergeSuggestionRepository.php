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

    /** @return CourseProductMergeSuggestion[] toutes les propositions en attente, fiches archivees comprises (revue d'office) */
    public function findAllPendingForUser(User $user): array
    {
        return $this->createQueryBuilder('s')
            ->innerJoin('s.product', 'p')->addSelect('p')
            ->innerJoin('s.target', 't')->addSelect('t')
            ->andWhere('s.user = :user')
            ->andWhere('s.status = :status')
            ->setParameter('user', $user)
            ->setParameter('status', CourseProductMergeSuggestion::STATUS_PENDING)
            ->orderBy('s.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Les paires qui ont recu une de ces reponses.
     *
     * @param list<string> $statuses
     *
     * @return list<array{0: int, 1: int}> identifiants des deux articles de chaque paire
     */
    public function pairsAnswered(User $user, array $statuses): array
    {
        $rows = $this->createQueryBuilder('s')
            ->select('IDENTITY(s.product) AS a', 'IDENTITY(s.target) AS b')
            ->andWhere('s.user = :user')
            ->andWhere('s.status IN (:statuses)')
            ->setParameter('user', $user)
            ->setParameter('statuses', $statuses)
            ->orderBy('s.id', 'ASC')
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): array => [(int) $row['a'], (int) $row['b']], $rows);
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
