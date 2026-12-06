<?php

namespace App\Repository;

use App\Entity\CourseReceiptFormat;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CourseReceiptFormat> */
class CourseReceiptFormatRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CourseReceiptFormat::class);
    }

    /** @return CourseReceiptFormat[] */
    public function findActiveForUser(User $user): array
    {
        return $this->createQueryBuilder('f')
            ->andWhere('f.user = :user')
            ->andWhere('f.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->orderBy('f.name', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function findOneForUserByPublicId(User $user, string $publicId): ?CourseReceiptFormat
    {
        return $this->findOneBy(['user' => $user, 'publicId' => $publicId, 'archivedAt' => null]);
    }
}
