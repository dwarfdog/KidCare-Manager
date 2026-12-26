<?php

namespace App\Repository;

use App\Entity\CourseAiUsage;
use App\Entity\User;
use App\Service\Course\Ai\CourseAiPricing;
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
     * Ce que le cache d'Anthropic a donne ce mois civil, toutes fonctions confondues: seulement les demandes dont les
     * jetons relus et ecrits ont ete comptes.
     *
     * @return array{calls:int, sent:int, read:int, written:int, saving:float} saving: dollars gagnes, negatif s'il a coute
     */
    public function cacheMonthSummary(User $user, \DateTimeInterface $day): array
    {
        $from = \DateTimeImmutable::createFromInterface($day)->modify('first day of this month')->setTime(0, 0);
        $rows = $this->createQueryBuilder('u')
            ->andWhere('u.user = :user')
            ->andWhere('u.createdAt >= :from')
            ->andWhere('u.createdAt < :to')
            ->andWhere('u.cacheReadTokens IS NOT NULL')
            ->setParameter('user', $user)
            ->setParameter('from', $from)
            ->setParameter('to', $from->modify('first day of next month'))
            ->getQuery()
            ->getResult();

        $summary = ['calls' => 0, 'sent' => 0, 'read' => 0, 'written' => 0, 'saving' => 0.0];
        foreach ($rows as $usage) {
            ++$summary['calls'];
            $summary['sent'] += $usage->getInputTokens();
            $summary['read'] += (int) $usage->getCacheReadTokens();
            $summary['written'] += (int) $usage->getCacheWriteTokens();
            $summary['saving'] += CourseAiPricing::cacheSaving($usage->getModel(), $usage->getInputTokens(), (int) $usage->getCacheReadTokens(), (int) $usage->getCacheWriteTokens(), $usage->isByBatch(), (float) $usage->getEstimatedCost(), $usage->getOutputTokens(), (int) $usage->getWebSearches());
        }
        $summary['saving'] = round($summary['saving'], 4);

        return $summary;
    }

    /**
     * Demandes du mois civil restees sans reponse: leur cout maximal est compte, leur cout reel est inconnu.
     *
     * @return list<CourseAiUsage> de la plus recente a la plus ancienne
     */
    public function unansweredOfMonth(User $user, \DateTimeInterface $day): array
    {
        $from = \DateTimeImmutable::createFromInterface($day)->modify('first day of this month')->setTime(0, 0);

        return $this->createQueryBuilder('u')
            ->andWhere('u.user = :user')
            ->andWhere('u.createdAt >= :from')
            ->andWhere('u.createdAt < :to')
            ->andWhere('u.status = :status')
            ->setParameter('user', $user)
            ->setParameter('from', $from)
            ->setParameter('to', $from->modify('first day of next month'))
            ->setParameter('status', CourseAiUsage::STATUS_UNANSWERED)
            ->orderBy('u.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Recherches de produits du mois civil. « batch »: celles envoyees par lot, a moitie prix, comprises dans le total;
     * « waiting » compte parmi elles celles dont la reponse n'est pas encore revenue (leur cout maximal est compte).
     *
     * @return array{calls:int, products:int, autoProducts:int, webSearches:int, inputTokens:int, outputTokens:int, cost:float, batchCalls:int, batchCost:float, batchWaiting:int}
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

        $summary = ['calls' => 0, 'products' => 0, 'autoProducts' => 0, 'webSearches' => 0, 'inputTokens' => 0, 'outputTokens' => 0, 'cost' => 0.0, 'batchCalls' => 0, 'batchCost' => 0.0, 'batchWaiting' => 0];
        foreach ($rows as $usage) {
            ++$summary['calls'];
            if ($usage->isByBatch()) {
                ++$summary['batchCalls'];
                $summary['batchCost'] += $usage->getEstimatedCost();
                $summary['batchWaiting'] += $usage->getStatus() === CourseAiUsage::STATUS_RESERVED ? 1 : 0;
            }
            $summary['products'] += $usage->getProducts();
            if ($usage->getTrigger() === CourseAiUsage::TRIGGER_AUTO) {
                $summary['autoProducts'] += $usage->getProducts();
            }
            $summary['webSearches'] += $usage->getWebSearches();
            $summary['inputTokens'] += $usage->getInputTokens();
            $summary['outputTokens'] += $usage->getOutputTokens();
            $summary['cost'] += $usage->getEstimatedCost();
        }
        $summary['batchCost'] = round($summary['batchCost'], 4);
        $summary['cost'] = round($summary['cost'], 4);

        return $summary;
    }
}
