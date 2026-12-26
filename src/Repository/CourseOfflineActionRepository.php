<?php

namespace App\Repository;

use App\Entity\CourseOfflineAction;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CourseOfflineAction> */
class CourseOfflineActionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CourseOfflineAction::class);
    }

    /**
     * Les actions deja recues parmi ces identifiants.
     *
     * @param list<string> $actionIds
     * @return array<string, CourseOfflineAction> par identifiant d'action
     */
    public function knownAmong(User $user, array $actionIds): array
    {
        $known = [];
        foreach (array_chunk(array_values(array_unique($actionIds)), 200) as $chunk) {
            foreach ($this->findBy(['user' => $user, 'actionId' => $chunk]) as $action) {
                $known[$action->getActionId()] = $action;
            }
        }

        return $known;
    }
}
