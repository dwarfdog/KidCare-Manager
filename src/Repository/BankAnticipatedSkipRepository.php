<?php

namespace App\Repository;

use App\Entity\BankAnticipatedCharge;
use App\Entity\BankAnticipatedSkip;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<BankAnticipatedSkip> */
class BankAnticipatedSkipRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BankAnticipatedSkip::class);
    }

    public function findOneFor(BankAnticipatedCharge $charge, string $period): ?BankAnticipatedSkip
    {
        return $this->findOneBy(['charge' => $charge, 'period' => $period]);
    }

    /**
     * Periodes ecartees, par charge.
     *
     * @return array<int, array<string, true>> identifiant de charge => (periode => true)
     */
    public function periodsByCharge(User $user): array
    {
        $rows = $this->createQueryBuilder('s')
            ->select('IDENTITY(s.charge) AS charge', 's.period AS period')
            ->join('s.charge', 'c')
            ->andWhere('c.user = :user')
            ->setParameter('user', $user)
            ->getQuery()
            ->getArrayResult();
        $periods = [];
        foreach ($rows as $row) {
            $periods[(int) $row['charge']][(string) $row['period']] = true;
        }

        return $periods;
    }
}
