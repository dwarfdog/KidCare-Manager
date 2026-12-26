<?php

namespace App\Repository;

use App\Entity\CourseSettings;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CourseSettings> */
class CourseSettingsRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CourseSettings::class);
    }

    /** @var array<int, CourseSettings> reglages crees pendant la requete et pas encore enregistres, par objet utilisateur */
    private array $created = [];

    /**
     * Reglages de l'utilisateur; crees avec leurs valeurs par defaut s'ils manquent (enregistres au prochain flush).
     */
    public function forUser(User $user): CourseSettings
    {
        $key = spl_object_id($user);
        if (isset($this->created[$key]) && $this->getEntityManager()->contains($this->created[$key])) {
            return $this->created[$key];
        }
        $settings = $this->findOneBy(['user' => $user]);
        if ($settings === null) {
            $settings = (new CourseSettings())->setUser($user);
            $this->getEntityManager()->persist($settings);
            $this->created[$key] = $settings;
        }

        return $settings;
    }
}
