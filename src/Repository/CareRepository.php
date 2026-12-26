<?php

namespace App\Repository;

use App\Entity\Care;
use App\Entity\Nanny;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Care> */
class CareRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Care::class);
    }

    public function findOneForUserByPublicId(User $user, string $publicId): ?Care
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.user = :user')
            ->andWhere('c.publicId = :publicId')
            ->andWhere('c.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->setParameter('publicId', $publicId)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** @return Care[] */
    public function findForUserAndNanny(User $user, Nanny $nanny): array
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.user = :user')
            ->andWhere('c.nanny = :nanny')
            ->andWhere('c.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->setParameter('nanny', $nanny)
            ->orderBy('c.date', 'ASC')
            ->addOrderBy('c.startTime', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /** @return Care[] */
    public function findForPayment(User $user, ?Nanny $nanny, string $month, ?string $nannySnapshotKey = null): array
    {
        $qb = $this->createQueryBuilder('c')
            ->andWhere('c.user = :user')
            ->andWhere('c.month = :month')
            ->andWhere('c.archivedAt IS NULL')
            ->andWhere('(c.status = :realized OR (c.status = :cancelled AND c.remuneratedOverride = true))')
            ->setParameter('user', $user)
            ->setParameter('month', $month)
            ->setParameter('realized', Care::STATUS_REALIZED)
            ->setParameter('cancelled', Care::STATUS_CANCELLED)
            ->orderBy('c.date', 'ASC')
            ->addOrderBy('c.startTime', 'ASC');

        if ($nanny !== null) {
            $qb->andWhere('c.nanny = :nanny')->setParameter('nanny', $nanny);
        } elseif ($nannySnapshotKey !== null) {
            $qb->andWhere('c.nannySnapshotKey = :nannySnapshotKey')
                ->setParameter('nannySnapshotKey', $nannySnapshotKey);
        } else {
            $qb->andWhere('c.nanny IS NULL');
        }

        return $qb->getQuery()->getResult();
    }

    public function findNextCare(User $user): ?Care
    {
        $now = new \DateTimeImmutable();

        return $this->createQueryBuilder('c')
            ->andWhere('c.user = :user')
            ->andWhere('(c.date > :date OR (c.date = :date AND c.startTime >= :time))')
            ->andWhere('c.archivedAt IS NULL')
            ->andWhere('c.status = :planned')
            ->setParameter('user', $user)
            ->setParameter('date', $now->format('Y-m-d'))
            ->setParameter('time', $now->format('H:i:s'))
            ->setParameter('planned', Care::STATUS_PLANNED)
            ->orderBy('c.date', 'ASC')
            ->addOrderBy('c.startTime', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function hasFutureOrUnpaidCare(User $user, Nanny $nanny): bool
    {
        $today = new \DateTimeImmutable('today');

        $count = $this->createQueryBuilder('c')
            ->select('COUNT(c.id)')
            ->leftJoin('App\Entity\MonthlyPayment', 'mp', 'WITH', 'mp.user = c.user AND mp.nanny = c.nanny AND mp.month = c.month')
            ->andWhere('c.user = :user')
            ->andWhere('c.nanny = :nanny')
            // Bloquent le detachement: une garde a venir non annulee, ou une garde facturable d'un mois pas encore
            // paye. Une garde annulee non remuneree, ou restee "prevue" dans le passe, ne doit rien et ne bloque rien.
            ->andWhere('((c.date >= :today AND c.status != :cancelled) OR ((c.status = :realized OR (c.status = :cancelled AND c.remuneratedOverride = true)) AND (mp.id IS NULL OR mp.isPaid = false)))')
            ->andWhere('c.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->setParameter('nanny', $nanny)
            ->setParameter('today', $today->format('Y-m-d'))
            ->setParameter('realized', Care::STATUS_REALIZED)
            ->setParameter('cancelled', Care::STATUS_CANCELLED)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $count > 0;
    }

    public function hasCareInPaidMonth(User $user, Nanny $nanny, \DateTimeInterface $effectiveFrom): bool
    {
        return $this->hasPaidCareInRange($user, $nanny, $effectiveFrom);
    }

    public function hasPaidCareInRange(User $user, Nanny $nanny, \DateTimeInterface $from, ?\DateTimeInterface $to = null): bool
    {
        $qb = $this->createQueryBuilder('c')
            ->select('COUNT(c.id)')
            ->innerJoin('App\Entity\MonthlyPayment', 'mp', 'WITH', 'mp.user = c.user AND mp.nanny = c.nanny AND mp.month = c.month')
            ->andWhere('c.user = :user')
            ->andWhere('c.nanny = :nanny')
            ->andWhere('c.date >= :fromDate')
            ->andWhere('c.archivedAt IS NULL')
            ->andWhere('mp.isPaid = true')
            ->setParameter('user', $user)
            ->setParameter('nanny', $nanny)
            ->setParameter('fromDate', $from->format('Y-m-d'));

        if ($to !== null) {
            $qb->andWhere('c.date < :toDate')->setParameter('toDate', $to->format('Y-m-d'));
        }

        $count = $qb->getQuery()->getSingleScalarResult();

        return (int) $count > 0;
    }

    /** @return string[] */
    public function findUnpaidMonthsInRange(User $user, Nanny $nanny, \DateTimeInterface $from, ?\DateTimeInterface $to = null): array
    {
        $qb = $this->createQueryBuilder('c')
            ->select('DISTINCT c.month')
            ->leftJoin('App\Entity\MonthlyPayment', 'mp', 'WITH', 'mp.user = c.user AND mp.nanny = c.nanny AND mp.month = c.month')
            ->andWhere('c.user = :user')
            ->andWhere('c.nanny = :nanny')
            ->andWhere('c.date >= :fromDate')
            ->andWhere('c.archivedAt IS NULL')
            ->andWhere('(mp.id IS NULL OR mp.isPaid = false)')
            ->setParameter('user', $user)
            ->setParameter('nanny', $nanny)
            ->setParameter('fromDate', $from->format('Y-m-d'))
            ->orderBy('c.month', 'ASC');

        if ($to !== null) {
            $qb->andWhere('c.date < :toDate')->setParameter('toDate', $to->format('Y-m-d'));
        }

        return array_map(static fn(array $row): string => $row['month'], $qb->getQuery()->getArrayResult());
    }

    /** Detecte un conflit d'horaire sur une nounou partagee sans renvoyer les donnees d'une autre famille. */
    public function overlapsNannySchedule(Nanny $nanny, \DateTimeImmutable $start, \DateTimeImmutable $end, ?Care $ignoredCare = null): bool
    {
        if ($end <= $start) {
            $end = $end->modify('+1 day');
        }

        $cares = $this->createQueryBuilder('c')
            ->andWhere('c.nanny = :nanny')
            ->andWhere('c.date BETWEEN :fromDate AND :toDate')
            ->andWhere('c.archivedAt IS NULL')
            ->andWhere('c.status != :cancelled')
            ->setParameter('nanny', $nanny)
            ->setParameter('fromDate', $start->modify('-1 day')->format('Y-m-d'))
            ->setParameter('toDate', $end->format('Y-m-d'))
            ->setParameter('cancelled', Care::STATUS_CANCELLED)
            ->getQuery()
            ->getResult();

        foreach ($cares as $care) {
            if ($ignoredCare !== null && $care->getId() === $ignoredCare->getId()) {
                continue;
            }
            if ($care->getStartDateTime() < $end && $care->getEndDateTime() > $start) {
                return true;
            }
        }

        return false;
    }

    /**
     * Gardes de la nounou (non annulees, toutes familles confondues) qui en chevauchent une autre.
     * Une seule requete pour tout le planning, au lieu d'une par garde.
     *
     * @return array<int, true> identifiant de garde => true
     */
    public function conflictingCareIds(Nanny $nanny): array
    {
        $rows = $this->createQueryBuilder('c')
            ->select('c.id, c.date, c.startTime, c.endTime')
            ->andWhere('c.nanny = :nanny')
            ->andWhere('c.archivedAt IS NULL')
            ->andWhere('c.status != :cancelled')
            ->setParameter('nanny', $nanny)
            ->setParameter('cancelled', Care::STATUS_CANCELLED)
            ->getQuery()
            ->getArrayResult();
        $intervals = [];
        foreach ($rows as $row) {
            $start = new \DateTimeImmutable($row['date']->format('Y-m-d') . ' ' . $row['startTime']->format('H:i:s'));
            $end = new \DateTimeImmutable($row['date']->format('Y-m-d') . ' ' . $row['endTime']->format('H:i:s'));
            if ($end <= $start) {
                $end = $end->modify('+1 day');
            }
            $intervals[] = [(int) $row['id'], $start->getTimestamp(), $end->getTimestamp()];
        }
        usort($intervals, static fn (array $a, array $b): int => $a[1] <=> $b[1]);
        $conflicts = [];
        $count = count($intervals);
        for ($i = 0; $i < $count; ++$i) {
            for ($j = $i + 1; $j < $count && $intervals[$j][1] < $intervals[$i][2]; ++$j) {
                $conflicts[$intervals[$i][0]] = true;
                $conflicts[$intervals[$j][0]] = true;
            }
        }

        return $conflicts;
    }

    /**
     * Horaires les plus utilises sur les six derniers mois (debuts et fins confondus), dans l'ordre de la journee.
     *
     * @return list<string> horaires HH:MM
     */
    public function frequentTimes(User $user, ?Nanny $nanny = null, int $limit = 8): array
    {
        $parameters = ['user' => $user->getId(), 'since' => (new \DateTimeImmutable('-6 months'))->format('Y-m-d')];
        $filter = '';
        if ($nanny !== null) {
            $filter = ' AND nanny_id = :nanny';
            $parameters['nanny'] = $nanny->getId();
        }
        $where = 'FROM care WHERE user_id = :user AND archived_at IS NULL AND date >= :since' . $filter;
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT substr(t, 1, 5) AS time, COUNT(*) AS uses FROM (SELECT start_time AS t ' . $where . ' UNION ALL SELECT end_time AS t ' . $where . ') GROUP BY substr(t, 1, 5) ORDER BY uses DESC, time ASC LIMIT ' . max(1, min(20, $limit)),
            $parameters,
        );
        $times = array_map(static fn (array $row): string => (string) $row['time'], $rows);
        sort($times);

        return $times;
    }

    /** @return Care[] */
    public function findEndedPlannedUnlocked(User $user, ?Nanny $nanny = null): array
    {
        $now = new \DateTimeImmutable();
        $qb = $this->createQueryBuilder('c')
            ->andWhere('c.user = :user')
            ->andWhere('c.archivedAt IS NULL')
            ->andWhere('c.status = :planned')
            ->andWhere('c.statusLocked = false')
            ->andWhere('(c.date < :date OR (c.date = :date AND c.endTime <= :time))')
            ->setParameter('user', $user)
            ->setParameter('planned', Care::STATUS_PLANNED)
            ->setParameter('date', $now->format('Y-m-d'))
            ->setParameter('time', $now->format('H:i:s'));

        if ($nanny !== null) {
            $qb->andWhere('c.nanny = :nanny')->setParameter('nanny', $nanny);
        }

        return $qb->getQuery()->getResult();
    }

    /** @return Care[] */
    public function findArchivedForUser(User $user, int $limit = 200): array
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.user = :user')
            ->andWhere('c.archivedAt IS NOT NULL')
            ->setParameter('user', $user)
            ->orderBy('c.archivedAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()->getResult();
    }

    /** @return Care[] */
    public function findBetween(User $user, Nanny $nanny, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.user = :user')->andWhere('c.nanny = :nanny')->andWhere('c.archivedAt IS NULL')
            ->andWhere('c.date BETWEEN :from AND :to')->setParameter('user', $user)->setParameter('nanny', $nanny)
            ->setParameter('from', $from->format('Y-m-d'))->setParameter('to', $to->format('Y-m-d'))
            ->orderBy('c.date', 'ASC')->addOrderBy('c.startTime', 'ASC')->getQuery()->getResult();
    }

    /** @return Care[] */
    public function findBillableForReport(User $user, \DateTimeInterface $from, \DateTimeInterface $to, ?Nanny $nanny = null): array
    {
        $qb = $this->createQueryBuilder('c')->andWhere('c.user = :user')->andWhere('c.archivedAt IS NULL')
            ->andWhere('c.date BETWEEN :from AND :to')->andWhere('(c.status = :realized OR (c.status = :cancelled AND c.remuneratedOverride = true))')
            ->setParameter('user', $user)->setParameter('from', $from->format('Y-m-d'))->setParameter('to', $to->format('Y-m-d'))
            ->setParameter('realized', Care::STATUS_REALIZED)->setParameter('cancelled', Care::STATUS_CANCELLED)->orderBy('c.date', 'ASC')->addOrderBy('c.startTime', 'ASC');
        if ($nanny !== null) {
            $qb->andWhere('c.nanny = :nanny')->setParameter('nanny', $nanny);
        }
        return $qb->getQuery()->getResult();
    }
}
