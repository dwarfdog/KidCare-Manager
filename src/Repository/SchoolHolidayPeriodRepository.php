<?php

namespace App\Repository;

use App\Entity\SchoolHolidayPeriod;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<SchoolHolidayPeriod> */
class SchoolHolidayPeriodRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SchoolHolidayPeriod::class);
    }

    /** @return SchoolHolidayPeriod[] periodes de la zone qui touchent l'intervalle */
    public function findBetween(string $zone, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        return $this->createQueryBuilder('h')
            ->andWhere('h.zone = :zone')
            ->andWhere('h.endsOn >= :from')
            ->andWhere('h.startsOn <= :to')
            ->setParameter('zone', $zone)
            ->setParameter('from', $from->format('Y-m-d'))
            ->setParameter('to', $to->format('Y-m-d'))
            ->orderBy('h.startsOn', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function lastFetch(string $zone): ?\DateTimeImmutable
    {
        $value = $this->createQueryBuilder('h')
            ->select('MAX(h.fetchedAt)')
            ->andWhere('h.zone = :zone')
            ->setParameter('zone', $zone)
            ->getQuery()
            ->getSingleScalarResult();

        return $value !== null ? new \DateTimeImmutable((string) $value) : null;
    }

    public function latestEnd(string $zone): ?\DateTimeImmutable
    {
        $value = $this->createQueryBuilder('h')
            ->select('MAX(h.endsOn)')
            ->andWhere('h.zone = :zone')
            ->setParameter('zone', $zone)
            ->getQuery()
            ->getSingleScalarResult();

        return $value !== null ? new \DateTimeImmutable((string) $value) : null;
    }

    public function deleteZone(string $zone): void
    {
        $this->createQueryBuilder('h')->delete()->andWhere('h.zone = :zone')->setParameter('zone', $zone)->getQuery()->execute();
    }
}
