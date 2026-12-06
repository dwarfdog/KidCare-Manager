<?php

namespace App\Repository;

use App\Entity\CourseStoreAisle;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CourseStoreAisle> */
class CourseStoreAisleRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CourseStoreAisle::class);
    }
}
