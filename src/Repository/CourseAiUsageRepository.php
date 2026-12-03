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
     * Lectures de tickets du mois civil: nombre, dont automatiques, jetons et cout estime.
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
            ->andWhere('u.purpose = :purpose')
            ->setParameter('user', $user)
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->setParameter('purpose', CourseAiUsage::PURPOSE_READING)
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
    /**
     * Recherches de produits du mois civil.
     *
     * @return array{calls:int, products:int, autoProducts:int, webSearches:int, inputTokens:int, outputTokens:int, cost:float}
     */
    public function productMonthSummary(User $user, \DateTimeInterface $day, string $purpose = CourseAiUsage::PURPOSE_PRODUCTS): array
    {
        $from = \DateTimeImmutable::createFromInterface($day)->modify('first day of this month')->setTime(0, 0);
        $rows = $this->createQueryBuilder('u')
            ->andWhere('u.user = :user')
            ->andWhere('u.createdAt >= :from')
            ->andWhere('u.createdAt < :to')
            ->andWhere('u.purpose = :purpose')
            ->setParameter('user', $user)
            ->setParameter('from', $from)
            ->setParameter('to', $from->modify('first day of next month'))
            ->setParameter('purpose', $purpose)
            ->getQuery()
            ->getResult();

        $summary = ['calls' => 0, 'products' => 0, 'autoProducts' => 0, 'webSearches' => 0, 'inputTokens' => 0, 'outputTokens' => 0, 'cost' => 0.0];
        foreach ($rows as $usage) {
            ++$summary['calls'];
            $summary['products'] += $usage->getProducts();
            if ($usage->getTrigger() === CourseAiUsage::TRIGGER_AUTO) {
                $summary['autoProducts'] += $usage->getProducts();
            }
            $summary['webSearches'] += $usage->getWebSearches();
            $summary['inputTokens'] += $usage->getInputTokens();
            $summary['outputTokens'] += $usage->getOutputTokens();
            $summary['cost'] += $usage->getEstimatedCost();
        }
        $summary['cost'] = round($summary['cost'], 4);

        return $summary;
    }
}
