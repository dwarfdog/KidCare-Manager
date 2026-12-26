<?php

namespace App\Repository;

use App\Entity\CourseTidyRun;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CourseTidyRun> */
class CourseTidyRunRepository extends ServiceEntityRepository
{
    private const OPEN = [CourseTidyRun::STATUS_WAITING, CourseTidyRun::STATUS_CANCELLING];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CourseTidyRun::class);
    }

    /** Le rangement par lot en cours du compte: jamais plus d'un a la fois. */
    public function findOpen(User $user): ?CourseTidyRun
    {
        return $this->findOneBy(['user' => $user, 'status' => self::OPEN], ['id' => 'DESC']);
    }

    /** @return list<CourseTidyRun> */
    public function findAllOpen(): array
    {
        return $this->findBy(['status' => self::OPEN], ['id' => 'ASC']);
    }

    /** @return list<CourseTidyRun> du plus recent au plus ancien */
    public function findLatest(User $user, int $limit): array
    {
        return $this->findBy(['user' => $user], ['id' => 'DESC'], $limit);
    }
}
