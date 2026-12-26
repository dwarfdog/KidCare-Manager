<?php

namespace App\Repository;

use App\Entity\CourseCategory;
use App\Entity\CourseReceipt;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CourseReceipt> */
class CourseReceiptRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CourseReceipt::class);
    }

    public function findOneForUserByPublicId(User $user, string $publicId): ?CourseReceipt
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.user = :user')
            ->andWhere('r.publicId = :publicId')
            ->setParameter('user', $user)
            ->setParameter('publicId', $publicId)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** Nombre de tickets de findPendingReviewForUser() (compteur du menu, rubrique Tickets). */
    public function countPendingReviewForUser(User $user): int
    {
        return (int) $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->andWhere('r.user = :user')
            ->andWhere('r.status IN (:statuses)')
            ->andWhere('r.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->setParameter('statuses', [CourseReceipt::STATUS_PROCESSING, CourseReceipt::STATUS_PENDING_REVIEW, CourseReceipt::STATUS_FAILED])
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** @return CourseReceipt[] */
    public function findPendingReviewForUser(User $user): array
    {
        return $this->createQueryBuilder('r')
            ->addSelect('s')
            ->leftJoin('r.store', 's')
            ->andWhere('r.user = :user')
            ->andWhere('r.status IN (:statuses)')
            ->andWhere('r.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->setParameter('statuses', [CourseReceipt::STATUS_PROCESSING, CourseReceipt::STATUS_PENDING_REVIEW, CourseReceipt::STATUS_FAILED])
            ->orderBy('r.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /** @return CourseReceipt[] */
    public function findConfirmedForUser(User $user, int $limit = 100, int $offset = 0): array
    {
        return $this->createQueryBuilder('r')
            ->addSelect('s')
            ->leftJoin('r.store', 's')
            ->andWhere('r.user = :user')
            ->andWhere('r.status = :status')
            ->andWhere('r.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->setParameter('status', CourseReceipt::STATUS_CONFIRMED)
            ->orderBy('r.purchaseDate', 'DESC')
            ->addOrderBy('r.id', 'DESC')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Lit en une requete les paiements de plusieurs tickets (la liste des tickets dit lesquels sont « hors
     * Banque »), au lieu d'une requete par ticket.
     *
     * @param CourseReceipt[] $receipts
     */
    public function loadPayments(array $receipts): void
    {
        if ($receipts === []) {
            return;
        }
        $this->createQueryBuilder('r')
            ->addSelect('pay')
            ->leftJoin('r.payments', 'pay')
            ->andWhere('r IN (:receipts)')
            ->setParameter('receipts', $receipts)
            ->getQuery()
            ->getResult();
    }

    /** @return CourseReceipt[] tickets confirmes, non archives, dont une ligne au moins est de cette famille */
    public function findConfirmedForFamily(User $user, CourseCategory $family): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.user = :user')
            ->andWhere('r.status = :status')
            ->andWhere('r.archivedAt IS NULL')
            ->andWhere('r.id IN (SELECT IDENTITY(l.receipt) FROM App\Entity\CourseReceiptLine l WHERE l.category = :family)')
            ->setParameter('user', $user)
            ->setParameter('status', CourseReceipt::STATUS_CONFIRMED)
            ->setParameter('family', $family)
            ->orderBy('r.purchaseDate', 'DESC')
            ->addOrderBy('r.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Relit dans la base des tickets, leurs lignes, leurs paiements, les operations de la Banque de ces paiements avec
     * leur ventilation, et les autres tickets que ces operations paient. A appeler sous le verrou des ecritures de
     * tickets du compte: ce qui a ete charge avant l'attente du verrou peut avoir change.
     *
     * Une modification de ces objets pas encore enregistree est perdue.
     *
     * @param list<int> $ids
     */
    public function reloadWithOperations(array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $manager = $this->getEntityManager();
        $shared = $manager->createQuery('SELECT DISTINCT IDENTITY(p.receipt) AS id FROM App\Entity\CourseReceiptPayment p WHERE p.bankTransaction IN (SELECT IDENTITY(q.bankTransaction) FROM App\Entity\CourseReceiptPayment q WHERE q.receipt IN (:ids))')
            ->setParameter('ids', $ids)->getSingleColumnResult();
        $ids = array_values(array_unique([...$ids, ...array_map(intval(...), $shared)]));
        $this->createQueryBuilder('r')
            ->addSelect('l', 'p', 't')
            ->leftJoin('r.lines', 'l')
            ->leftJoin('r.payments', 'p')
            ->leftJoin('p.bankTransaction', 't')
            ->andWhere('r.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->addOrderBy('l.id', 'ASC')
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
        $manager->createQuery('SELECT s FROM App\Entity\BankTransactionSplit s WHERE s.transaction IN (SELECT IDENTITY(p.bankTransaction) FROM App\Entity\CourseReceiptPayment p WHERE p.receipt IN (:ids))')
            ->setParameter('ids', $ids)
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }

    /** Nombre de tickets confirmes et non archives. */
    public function countConfirmedForUser(User $user): int
    {
        return (int) $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->andWhere('r.user = :user')
            ->andWhere('r.status = :status')
            ->andWhere('r.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->setParameter('status', CourseReceipt::STATUS_CONFIRMED)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** @return CourseReceipt[] */
    public function findConfirmedForUserPeriod(User $user, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.user = :user')
            ->andWhere('r.status = :status')
            ->andWhere('r.archivedAt IS NULL')
            ->andWhere('r.purchaseDate BETWEEN :from AND :to')
            ->setParameter('user', $user)
            ->setParameter('status', CourseReceipt::STATUS_CONFIRMED)
            // La colonne est une date sans heure: la comparaison porte sur des dates, sinon le premier jour serait
            // exclu.
            ->setParameter('from', $from->format('Y-m-d'))
            ->setParameter('to', $to->format('Y-m-d'))
            ->orderBy('r.purchaseDate', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * « Budget courses »: ce que les lignes de chaque ticket confirme de la periode paient par famille. Les memes
     * tickets que findConfirmedForUserPeriod(); « family » null: lignes sans famille, ou ticket sans ligne.
     *
     * @return list<array{receipt: int, total: float, family: ?string, paid: float}>
     */
    public function familyTotalsForUserPeriod(User $user, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $rows = $this->createQueryBuilder('r')
            ->select('r.id AS receipt', 'r.totalAmount AS total', 'c.publicId AS family', 'SUM(l.lineTotal - l.discountAmount) AS paid')
            ->leftJoin('r.lines', 'l')
            ->leftJoin('l.category', 'c')
            ->andWhere('r.user = :user')
            ->andWhere('r.status = :status')
            ->andWhere('r.archivedAt IS NULL')
            ->andWhere('r.purchaseDate BETWEEN :from AND :to')
            ->setParameter('user', $user)
            ->setParameter('status', CourseReceipt::STATUS_CONFIRMED)
            ->setParameter('from', $from->format('Y-m-d'))
            ->setParameter('to', $to->format('Y-m-d'))
            ->groupBy('r.id', 'r.totalAmount', 'c.publicId')
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): array => ['receipt' => (int) $row['receipt'], 'total' => (float) $row['total'], 'family' => $row['family'], 'paid' => (float) $row['paid']], $rows);
    }

    /** Date d'achat du plus ancien ticket confirme. */
    public function firstConfirmedDate(User $user): ?\DateTimeImmutable
    {
        $first = $this->createQueryBuilder('r')
            ->select('MIN(r.purchaseDate)')
            ->andWhere('r.user = :user')
            ->andWhere('r.status = :status')
            ->andWhere('r.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->setParameter('status', CourseReceipt::STATUS_CONFIRMED)
            ->getQuery()
            ->getSingleScalarResult();

        return $first !== null ? new \DateTimeImmutable(substr((string) $first, 0, 10)) : null;
    }

    /**
     * Tickets qui ressemblent a celui-ci: meme total, date a trois jours pres (la facture d'une commande
     * Drive est datee du jour de la commande, le ticket du jour du retrait) et, quand elle est connue des
     * deux cotes, meme enseigne. Sans doute le meme achat importe deux fois (ticket papier et numerique).
     *
     * @param bool $confirmedOnly ne regarder que les tickets deja confirmes
     * @return CourseReceipt[]
     */
    public function findPossibleDuplicates(User $user, CourseReceipt $receipt, bool $confirmedOnly = false): array
    {
        $date = $receipt->getPurchaseDate();
        if ($date === null || $receipt->getTotalAmount() <= 0) {
            return [];
        }
        $day = \DateTimeImmutable::createFromInterface($date);
        $builder = $this->createQueryBuilder('r')
            ->andWhere('r.user = :user')
            ->andWhere('r.archivedAt IS NULL')
            ->andWhere('r.status IN (:statuses)')
            ->andWhere('r.purchaseDate BETWEEN :from AND :to')
            ->andWhere('r.totalAmount = :total')
            ->setParameter('user', $user)
            ->setParameter('statuses', $confirmedOnly ? [CourseReceipt::STATUS_CONFIRMED] : [CourseReceipt::STATUS_CONFIRMED, CourseReceipt::STATUS_PENDING_REVIEW])
            ->setParameter('from', $day->modify('-3 days')->format('Y-m-d'))
            ->setParameter('to', $day->modify('+3 days')->format('Y-m-d'))
            ->setParameter('total', number_format($receipt->getTotalAmount(), 2, '.', ''))
            ->orderBy('r.purchaseDate', 'DESC');
        $chain = self::chainOf($receipt);

        return array_values(array_filter(
            $builder->getQuery()->getResult(),
            static function (CourseReceipt $other) use ($receipt, $chain): bool {
                $otherChain = self::chainOf($other);

                // "Auchan" et "Auchan Drive" designent la meme enseigne selon qui a lu le ticket.
                return $other !== $receipt && ($chain === '' || $otherChain === '' || str_contains($chain, $otherChain) || str_contains($otherChain, $chain));
            },
        ));
    }

    /**
     * Tickets a relire qui peuvent avoir ete regles avec celui-ci en une seule operation: meme enseigne,
     * un jour d'ecart au plus (deux commandes retirees ensemble, datees du jour de la commande).
     *
     * @return CourseReceipt[]
     */
    public function findSharingPartners(User $user, CourseReceipt $receipt, ?\DateTimeInterface $date = null): array
    {
        $date ??= $receipt->getPurchaseDate();
        $chain = self::chainOf($receipt);
        if ($date === null || $chain === '') {
            return [];
        }
        $day = \DateTimeImmutable::createFromInterface($date);
        $builder = $this->createQueryBuilder('r')
            ->andWhere('r.user = :user')
            ->andWhere('r.archivedAt IS NULL')
            ->andWhere('r.status = :status')
            ->andWhere('r.purchaseDate BETWEEN :from AND :to')
            ->setParameter('user', $user)
            ->setParameter('status', CourseReceipt::STATUS_PENDING_REVIEW)
            ->setParameter('from', $day->modify('-1 day')->format('Y-m-d'))
            ->setParameter('to', $day->modify('+1 day')->format('Y-m-d'))
            ->orderBy('r.id', 'ASC');

        return array_values(array_filter(
            $builder->getQuery()->getResult(),
            static function (CourseReceipt $other) use ($receipt, $chain): bool {
                $otherChain = self::chainOf($other);

                return $other !== $receipt && $otherChain !== '' && (str_contains($chain, $otherChain) || str_contains($otherChain, $chain));
            },
        ));
    }

    /** Enseigne d'un ticket, sans accent ni majuscule ni espace ("Auchan Drive" et "AUCHANDRIVE" se valent). */
    private static function chainOf(CourseReceipt $receipt): string
    {
        $chain = (string) ($receipt->getStore()?->getChain() ?? $receipt->getStoreChainGuess());

        return preg_replace('/[^a-z0-9]/', '', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $chain) ?: $chain)) ?? '';
    }

    /** @return CourseReceipt[] */
    public function findArchivedForUser(User $user): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.user = :user')
            ->andWhere('r.archivedAt IS NOT NULL')
            ->setParameter('user', $user)
            ->orderBy('r.archivedAt', 'DESC')
            ->getQuery()
            ->getResult();
    }
}
