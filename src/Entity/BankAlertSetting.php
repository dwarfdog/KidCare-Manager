<?php

namespace App\Entity;

use App\Repository\BankAlertSettingRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Reglage de l'alerte "operation a verifier".
 *
 * Le reglage global vaut pour toutes les recurrences et tous les prets. Un reglage individuel
 * (une recurrence ou un pret) remplace le reglage global pour sa cible.
 */
#[ORM\Entity(repositoryClass: BankAlertSettingRepository::class)]
#[ORM\Index(columns: ['user_id', 'target_type', 'target_public_id'], name: 'IDX_ALERT_TARGET')]
class BankAlertSetting
{
    public const TYPE_UNVERIFIED = 'unverified';

    public const TARGET_GLOBAL = 'global';
    public const TARGET_RECURRING = 'recurring';
    public const TARGET_LOAN = 'loan';

    public const TARGETS = [self::TARGET_GLOBAL, self::TARGET_RECURRING, self::TARGET_LOAN];

    public const DEFAULT_DELAY_DAYS = 3;
    public const MAX_DELAY_DAYS = 60;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 26, unique: true)]
    private string $publicId;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $user = null;

    #[ORM\Column(length: 32)]
    private string $type = self::TYPE_UNVERIFIED;

    #[ORM\Column(length: 20)]
    private string $targetType = self::TARGET_GLOBAL;

    #[ORM\Column(length: 26, nullable: true)]
    private ?string $targetPublicId = null;

    /** Nombre de jours laisses a l'utilisateur pour verifier avant d'etre alerte. */
    #[ORM\Column(type: Types::DECIMAL, precision: 12, scale: 2, nullable: true)]
    private ?string $threshold = null;

    #[ORM\Column(options: ['default' => true])]
    private bool $active = true;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $createdAt;

    public function __construct()
    {
        $this->publicId = UlidGenerator::generate();
        $this->createdAt = new \DateTime();
        $this->setDelayDays(self::DEFAULT_DELAY_DAYS);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPublicId(): string
    {
        return $this->publicId;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): static
    {
        $this->user = $user;

        return $this;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getTargetType(): string
    {
        return $this->targetType;
    }

    public function getTargetPublicId(): ?string
    {
        return $this->targetPublicId;
    }

    /** Une cible individuelle exige un identifiant; la portee globale n'en a jamais. */
    public function setTarget(string $targetType, ?string $targetPublicId): static
    {
        if (!in_array($targetType, self::TARGETS, true)) {
            throw new \InvalidArgumentException('Portée d\'alerte inconnue.');
        }
        if ($targetType === self::TARGET_GLOBAL) {
            $targetPublicId = null;
        } elseif ($targetPublicId === null || $targetPublicId === '') {
            throw new \InvalidArgumentException('Une alerte individuelle doit viser une récurrence ou un prêt.');
        }

        $this->targetType = $targetType;
        $this->targetPublicId = $targetPublicId;

        return $this;
    }

    public function isGlobal(): bool
    {
        return $this->targetType === self::TARGET_GLOBAL;
    }

    public function getDelayDays(): int
    {
        return $this->threshold !== null ? (int) round((float) $this->threshold) : self::DEFAULT_DELAY_DAYS;
    }

    public function setDelayDays(int $days): static
    {
        $this->threshold = number_format(max(0, min(self::MAX_DELAY_DAYS, $days)), 2, '.', '');

        return $this;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function setActive(bool $active): static
    {
        $this->active = $active;

        return $this;
    }

    public function getCreatedAt(): \DateTimeInterface
    {
        return $this->createdAt;
    }
}
