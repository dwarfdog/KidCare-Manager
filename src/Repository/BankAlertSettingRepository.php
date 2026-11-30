<?php

namespace App\Repository;

use App\Entity\BankAlertSetting;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<BankAlertSetting> */
final class BankAlertSettingRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BankAlertSetting::class);
    }

    /** @return BankAlertSetting[] reglages de l'alerte "a verifier", le global en premier */
    public function findAllForUser(User $user): array
    {
        return $this->findBy(['user' => $user, 'type' => BankAlertSetting::TYPE_UNVERIFIED], ['targetType' => 'ASC', 'id' => 'ASC']);
    }

    public function findGlobalForUser(User $user): ?BankAlertSetting
    {
        return $this->findOneBy(['user' => $user, 'type' => BankAlertSetting::TYPE_UNVERIFIED, 'targetType' => BankAlertSetting::TARGET_GLOBAL], ['id' => 'ASC']);
    }

    public function findOneForUser(User $user, string $publicId): ?BankAlertSetting
    {
        return $this->findOneBy(['user' => $user, 'publicId' => $publicId, 'type' => BankAlertSetting::TYPE_UNVERIFIED]);
    }

    public function findOneForTarget(User $user, string $targetType, string $targetPublicId): ?BankAlertSetting
    {
        return $this->findOneBy(['user' => $user, 'type' => BankAlertSetting::TYPE_UNVERIFIED, 'targetType' => $targetType, 'targetPublicId' => $targetPublicId]);
    }
}
