<?php

namespace App\Security;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Backup\BackupCodeManagerInterface;

/** Codes de secours a la connexion: un code reconnu remplace le code a six chiffres, et ne sert qu'une fois. */
final class SecondStepBackupCodes implements BackupCodeManagerInterface
{
    public function __construct(
        private readonly SecondStep $secondStep,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function isBackupCode(object $user, string $code): bool
    {
        return $user instanceof User && $this->secondStep->isBackupCode($user, $code);
    }

    public function invalidateBackupCode(object $user, string $code): void
    {
        if ($user instanceof User) {
            $this->secondStep->useBackupCode($user, $code);
            $this->entityManager->flush();
        }
    }
}
