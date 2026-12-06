<?php

namespace App\Repository;

use App\Entity\Nanny;
use App\Entity\NannyRate;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Contracts\Service\ResetInterface;

/** @extends ServiceEntityRepository<NannyRate> */
class NannyRateRepository extends ServiceEntityRepository implements ResetInterface
{
    /**
     * Tarifs deja lus, par compte et par nounou (ou par cle d'une nounou retiree): chaque tarif en vigueur avec la
     * date d'effet lue dans la base, du plus recent au plus ancien. Un rapport ou un tableau de bord demande le
     * tarif de chaque garde: sans cette memoire, il faudrait une requete par garde. Le resultat est celui
     * d'une requete directe (meme filtre, meme ordre, dates de la base). La memoire est
     * oubliee des qu'un tarif est ecrit (App\EventListener\NannyRateMemoryListener), quand le gestionnaire
     * d'entites est vide, et entre deux travaux d'un processus long (reset()).
     *
     * @var array<string, list<array{0: string, 1: NannyRate}>>
     */
    private array $applicable = [];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, NannyRate::class);
    }

    public function findApplicableRate(User $user, Nanny $nanny, \DateTimeInterface $date): ?NannyRate
    {
        if ($user->getId() === null || $nanny->getId() === null) {
            return $this->queryApplicableRate($user, $nanny, $date);
        }

        $key = 'nanny:' . $user->getId() . ':' . $nanny->getId() . ':' . $nanny->getPublicId();
        $this->applicable[$key] ??= self::withDates($this->createQueryBuilder('r')
            ->andWhere('r.user = :user')
            ->andWhere('(r.nanny = :nanny OR r.nannySnapshotKey = :nannySnapshotKey)')
            ->andWhere('r.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->setParameter('nanny', $nanny)
            ->setParameter('nannySnapshotKey', $nanny->getPublicId())
            ->orderBy('r.effectiveFrom', 'DESC')
            ->getQuery()
            ->getResult());

        return self::onOrBefore($this->applicable[$key], $date);
    }

    /** Les tarifs gardes en memoire ne valent plus: ils seront relus a la prochaine demande. */
    public function forgetApplicableRates(): void
    {
        $this->applicable = [];
    }

    public function reset(): void
    {
        $this->forgetApplicableRates();
    }

    /**
     * @param list<NannyRate> $rates
     *
     * @return list<array{0: string, 1: NannyRate}>
     */
    private static function withDates(array $rates): array
    {
        return array_map(static fn (NannyRate $rate): array => [$rate->getEffectiveFrom()->format('Y-m-d'), $rate], $rates);
    }

    /** @param list<array{0: string, 1: NannyRate}> $rates du plus recent au plus ancien */
    private static function onOrBefore(array $rates, \DateTimeInterface $date): ?NannyRate
    {
        $day = $date->format('Y-m-d');
        foreach ($rates as [$effectiveFrom, $rate]) {
            if ($effectiveFrom <= $day) {
                return $rate;
            }
        }

        return null;
    }

    private function queryApplicableRate(User $user, Nanny $nanny, \DateTimeInterface $date): ?NannyRate
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.user = :user')
            ->andWhere('(r.nanny = :nanny OR r.nannySnapshotKey = :nannySnapshotKey)')
            ->andWhere('r.effectiveFrom <= :date')
            ->andWhere('r.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->setParameter('nanny', $nanny)
            ->setParameter('nannySnapshotKey', $nanny->getPublicId())
            ->setParameter('date', $date->format('Y-m-d'))
            ->orderBy('r.effectiveFrom', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findOneForUserByPublicId(User $user, string $publicId): ?NannyRate
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.user = :user')
            ->andWhere('r.publicId = :publicId')
            ->andWhere('r.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->setParameter('publicId', $publicId)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findApplicableRateForSnapshot(User $user, string $nannySnapshotKey, \DateTimeInterface $date): ?NannyRate
    {
        if ($user->getId() === null) {
            return $this->createQueryBuilder('r')
                ->andWhere('r.user = :user')
                ->andWhere('r.nannySnapshotKey = :nannySnapshotKey')
                ->andWhere('r.effectiveFrom <= :date')
                ->andWhere('r.archivedAt IS NULL')
                ->setParameter('user', $user)
                ->setParameter('nannySnapshotKey', $nannySnapshotKey)
                ->setParameter('date', $date->format('Y-m-d'))
                ->orderBy('r.effectiveFrom', 'DESC')
                ->setMaxResults(1)
                ->getQuery()
                ->getOneOrNullResult();
        }

        $key = 'snapshot:' . $user->getId() . ':' . $nannySnapshotKey;
        $this->applicable[$key] ??= self::withDates($this->createQueryBuilder('r')
            ->andWhere('r.user = :user')
            ->andWhere('r.nannySnapshotKey = :nannySnapshotKey')
            ->andWhere('r.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->setParameter('nannySnapshotKey', $nannySnapshotKey)
            ->orderBy('r.effectiveFrom', 'DESC')
            ->getQuery()
            ->getResult());

        return self::onOrBefore($this->applicable[$key], $date);
    }

    /** @return NannyRate[] */
    public function findForUserAndNanny(User $user, Nanny $nanny): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.user = :user')
            ->andWhere('(r.nanny = :nanny OR r.nannySnapshotKey = :nannySnapshotKey)')
            ->andWhere('r.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->setParameter('nanny', $nanny)
            ->setParameter('nannySnapshotKey', $nanny->getPublicId())
            ->orderBy('r.effectiveFrom', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function existsForEffectiveDate(User $user, Nanny $nanny, \DateTimeInterface $effectiveFrom, ?NannyRate $excludedRate = null): bool
    {
        $qb = $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->andWhere('r.user = :user')
            ->andWhere('(r.nanny = :nanny OR r.nannySnapshotKey = :nannySnapshotKey)')
            ->andWhere('r.effectiveFrom = :effectiveFrom')
            ->andWhere('r.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->setParameter('nanny', $nanny)
            ->setParameter('nannySnapshotKey', $nanny->getPublicId())
            ->setParameter('effectiveFrom', $effectiveFrom->format('Y-m-d'));

        if ($excludedRate?->getId() !== null) {
            $qb->andWhere('r.id != :excludedId')->setParameter('excludedId', $excludedRate->getId());
        }

        return (int) $qb->getQuery()->getSingleScalarResult() > 0;
    }

    public function findNextRate(User $user, Nanny $nanny, \DateTimeInterface $from, ?NannyRate $excludedRate = null): ?NannyRate
    {
        $qb = $this->createQueryBuilder('r')
            ->andWhere('r.user = :user')
            ->andWhere('(r.nanny = :nanny OR r.nannySnapshotKey = :nannySnapshotKey)')
            ->andWhere('r.effectiveFrom > :fromDate')
            ->andWhere('r.archivedAt IS NULL')
            ->setParameter('user', $user)
            ->setParameter('nanny', $nanny)
            ->setParameter('nannySnapshotKey', $nanny->getPublicId())
            ->setParameter('fromDate', $from->format('Y-m-d'))
            ->orderBy('r.effectiveFrom', 'ASC')
            ->setMaxResults(1);

        if ($excludedRate?->getId() !== null) {
            $qb->andWhere('r.id != :excludedId')->setParameter('excludedId', $excludedRate->getId());
        }

        return $qb->getQuery()->getOneOrNullResult();
    }

    /** @return NannyRate[] */
    public function findArchivedForUser(User $user): array
    {
        return $this->createQueryBuilder('r')->andWhere('r.user = :user')->andWhere('r.archivedAt IS NOT NULL')->setParameter('user', $user)->orderBy('r.archivedAt', 'DESC')->getQuery()->getResult();
    }
}
