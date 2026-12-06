<?php

namespace App\Twig;

use App\Entity\BankAnticipatedCharge;
use App\Entity\User;
use App\Service\BankAnticipatedChargeReader;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** Libelle d'une charge anticipee et dates d'une periode de paie, pour les listes d'operations. */
final class BankAnticipatedExtension extends AbstractExtension
{
    public function __construct(
        private readonly BankAnticipatedChargeReader $reader,
        private readonly Security $security,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('anticipated_label', $this->label(...)),
            new TwigFunction('anticipated_period', $this->period(...)),
        ];
    }

    public function label(?BankAnticipatedCharge $charge): string
    {
        return $charge !== null ? $this->reader->label($charge) : '';
    }

    /** @return array{key: string, start: \DateTimeImmutable, end: \DateTimeImmutable}|null */
    public function period(?string $key): ?array
    {
        $user = $this->security->getUser();
        if (!$user instanceof User || $key === null || preg_match('/^\d{4}-\d{2}$/', $key) !== 1) {
            return null;
        }

        return $this->reader->period($user, $key);
    }
}
