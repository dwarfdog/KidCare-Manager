<?php

namespace App\Repository;

use App\Entity\BankAttachment;
use App\Entity\BankTransaction;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<BankAttachment> */
class BankAttachmentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BankAttachment::class);
    }

    public function findOneForUserByPublicId(User $user, string $publicId): ?BankAttachment
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.user = :user')
            ->andWhere('a.publicId = :publicId')
            ->setParameter('user', $user)
            ->setParameter('publicId', $publicId)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** @return BankAttachment[] */
    public function findActiveForTransaction(BankTransaction $transaction): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.transaction = :transaction')
            ->andWhere('a.archivedAt IS NULL')
            ->setParameter('transaction', $transaction)
            ->orderBy('a.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /** @return BankAttachment[] */
    public function findArchivedForUser(User $user): array
    {
        return $this->createQueryBuilder('a')->andWhere('a.user=:user')->andWhere('a.archivedAt IS NOT NULL')->setParameter('user', $user)->orderBy('a.archivedAt', 'DESC')->getQuery()->getResult();
    }

    /** Nombre de pieces jointes d'une operation, archivees comprises: toutes la designent encore. */
    public function countAllForTransaction(BankTransaction $transaction): int
    {
        return $transaction->getId() === null ? 0 : $this->count(['transaction' => $transaction]);
    }

    /**
     * Pieces jointes actives de plusieurs operations, sans leur contenu.
     *
     * @param list<BankTransaction> $transactions
     *
     * @return array<string, list<array{publicId: string, encryptedName: string}>> par identifiant public d'operation
     */
    public function namesByTransaction(User $user, array $transactions): array
    {
        if ($transactions === []) {
            return [];
        }
        $rows = $this->createQueryBuilder('a')
            ->select('t.publicId AS transactionId', 'a.publicId AS publicId', 'a.encryptedOriginalName AS encryptedName')
            ->join('a.transaction', 't')
            ->andWhere('a.user = :user')->andWhere('a.archivedAt IS NULL')->andWhere('t IN (:transactions)')
            ->setParameter('user', $user)->setParameter('transactions', $transactions)
            ->orderBy('a.id', 'ASC')
            ->getQuery()->getArrayResult();
        $names = [];
        foreach ($rows as $row) {
            $names[(string) $row['transactionId']][] = ['publicId' => (string) $row['publicId'], 'encryptedName' => (string) $row['encryptedName']];
        }

        return $names;
    }

    /** @return array<int, int> identifiant d'operation => nombre de pieces jointes actives */
    public function countsByTransaction(User $user): array
    {
        $rows = $this->createQueryBuilder('a')
            ->select('IDENTITY(a.transaction) AS transaction_id', 'COUNT(a.id) AS total')
            ->andWhere('a.user = :user')->andWhere('a.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->groupBy('a.transaction')
            ->getQuery()->getArrayResult();
        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['transaction_id']] = (int) $row['total'];
        }

        return $counts;
    }
}
