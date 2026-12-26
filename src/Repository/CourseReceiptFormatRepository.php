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
        $formats = $this->createQueryBuilder('f')
            ->andWhere('f.user = :user')
            ->andWhere('f.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->getQuery()
            ->getResult();
        // Le nom est chiffre: le tri se fait ici.
        usort($formats, static fn (CourseReceiptFormat $a, CourseReceiptFormat $b): int => \App\Service\Course\CourseOrder::compare($a->getName(), $b->getName()));

        return $formats;
    }

    public function findOneForUserByPublicId(User $user, string $publicId): ?CourseReceiptFormat
    {
        return $this->findOneBy(['user' => $user, 'publicId' => $publicId, 'archivedAt' => null]);
    }
}
