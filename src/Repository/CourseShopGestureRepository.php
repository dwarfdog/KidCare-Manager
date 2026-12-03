<?php

namespace App\Repository;

use App\Entity\CourseShopGesture;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CourseShopGesture> */
class CourseShopGestureRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CourseShopGesture::class);
    }
}
