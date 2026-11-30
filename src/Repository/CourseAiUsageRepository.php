<?php

namespace App\Repository;

use App\Entity\CourseAiUsage;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CourseAiUsage> */
class CourseAiUsageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CourseAiUsage::class);
    }

    /**
     * Appels du mois civil: nombre, dont automatiques, jetons et cout estime.
     *
     * @return array{calls:int, auto:int, inputTokens:int, outputTokens:int, cost:float}
     */
    public function monthSummary(User $user, \DateTimeInterface $day): array
    {
        $from = \DateTimeImmutable::createFromInterface($day)->modify('first day of this month')->setTime(0, 0);
        $to = $from->modify('first day of next month');
        $rows = $this->createQueryBuilder('u')
            ->andWhere('u.user = :user')
            ->andWhere('u.createdAt >= :from')
            ->andWhere('u.createdAt < :to')
            ->setParameter('user', $user)
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->getQuery()
            ->getResult();

        $summary = ['calls' => 0, 'auto' => 0, 'inputTokens' => 0, 'outputTokens' => 0, 'cost' => 0.0];
        foreach ($rows as $usage) {
            ++$summary['calls'];
            if ($usage->getTrigger() === CourseAiUsage::TRIGGER_AUTO) {
                ++$summary['auto'];
            }
            $summary['inputTokens'] += $usage->getInputTokens();
            $summary['outputTokens'] += $usage->getOutputTokens();
            $summary['cost'] += $usage->getEstimatedCost();
        }
        $summary['cost'] = round($summary['cost'], 4);

        return $summary;
    }
}
