<?php

namespace App\Repository;

use App\Entity\CourseAttachment;
use App\Entity\CourseReceipt;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CourseAttachment> */
class CourseAttachmentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CourseAttachment::class);
    }

    public function findOneForUserByPublicId(User $user, string $publicId): ?CourseAttachment
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.user = :user')
            ->andWhere('a.publicId = :publicId')
            ->setParameter('user', $user)
            ->setParameter('publicId', $publicId)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Fichier deja envoye par cet utilisateur (meme empreinte), sur un ticket qui n'est pas archive.
     * Le plus ancien est rendu: c'est le premier envoi.
     */
    public function findSentBefore(User $user, string $originalHash): ?CourseAttachment
    {
        if ($originalHash === '') {
            return null;
        }

        return $this->createQueryBuilder('a')
            ->join('a.receipt', 'r')
            ->andWhere('a.user = :user')
            ->andWhere('a.originalHash = :hash')
            ->andWhere('a.archivedAt IS NULL')
            ->andWhere('r.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->setParameter('hash', $originalHash)
            ->orderBy('a.createdAt', 'ASC')
            ->addOrderBy('a.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** @return CourseAttachment[] */
    public function findActiveForReceipt(CourseReceipt $receipt): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.receipt = :receipt')
            ->andWhere('a.archivedAt IS NULL')
            ->setParameter('receipt', $receipt)
            ->orderBy('a.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }
}
