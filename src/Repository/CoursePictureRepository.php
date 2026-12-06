<?php

namespace App\Repository;

use App\Entity\CoursePicture;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CoursePicture>
 */
class CoursePictureRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CoursePicture::class);
    }

    public function findOneForUserByPublicId(User $user, string $publicId): ?CoursePicture
    {
        return $this->findOneBy(['user' => $user, 'publicId' => $publicId]);
    }
}
