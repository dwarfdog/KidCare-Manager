<?php

namespace App\Entity;

use App\Repository\BankAnticipatedChargeRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Charge anticipee: depense attendue chaque periode de paie (ou une fois par an, dans la periode d'un mois choisi)
 * mais sans date fixe, et qui peut ne pas avoir lieu (coiffeur...).
 *
 * Chaque periode, une operation prevue reserve son montant dans le reste a vivre; elle ne passe jamais en reelle
 * toute seule. Rattacher la depense reelle la remplace; sans depense a la fin de la periode, elle est supprimee.
 */
#[ORM\Entity(repositoryClass: BankAnticipatedChargeRepository::class)]
#[ORM\Index(columns: ['user_id', 'is_active'], name: 'IDX_BANK_ANTICIPATED_USER_ACTIVE')]
class BankAnticipatedCharge
{
    public const FREQUENCY_MONTHLY = 'monthly';
    public const FREQUENCY_YEARLY = 'yearly';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 26, unique: true)]
    private string $publicId;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $user = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?BankAccount $account = null;

    /** Obligatoire a la saisie; null seulement si la categorie a ete supprimee depuis. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?BankCategory $category = null;

    #[ORM\Column(length: 2048)]
    private string $encryptedLabel = '';

    /** Montant positif: une charge anticipee est toujours une depense. */
    #[ORM\Column(type: Types::DECIMAL, precision: 12, scale: 2)]
    private string $amount = '0.00';

    #[ORM\Column(length: 24)]
    private string $frequency = self::FREQUENCY_MONTHLY;

    /** Annuelle: mois de la periode de paie concernee (celle qui se termine ce mois-la), de 1 a 12. */
    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $month = null;

    #[ORM\Column(type: Types::DATE_MUTABLE)]
    private \DateTimeInterface $startDate;

    #[ORM\Column(type: Types::DATE_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $endDate = null;

    /** Personne du foyer concernee; null = d'apres le compte. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?BankHouseholdMember $member = null;

    #[ORM\Column(options: ['default' => true])]
    private bool $isActive = true;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $stoppedAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $updatedAt;

    public function __construct()
    {
        $this->publicId = UlidGenerator::generate();
        $this->startDate = new \DateTime('today');
        $this->createdAt = new \DateTime();
        $this->updatedAt = new \DateTime();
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

    public function getAccount(): ?BankAccount
    {
        return $this->account;
    }

    public function setAccount(?BankAccount $account): static
    {
        $this->account = $account;
        $this->touch();

        return $this;
    }

    public function getCategory(): ?BankCategory
    {
        return $this->category;
    }

    public function setCategory(?BankCategory $category): static
    {
        $this->category = $category;
        $this->touch();

        return $this;
    }

    public function getEncryptedLabel(): string
    {
        return $this->encryptedLabel;
    }

    public function setEncryptedLabel(string $encryptedLabel): static
    {
        $this->encryptedLabel = $encryptedLabel;
        $this->touch();

        return $this;
    }

    public function getAmount(): float
    {
        return (float) $this->amount;
    }

    public function setAmount(float|string $amount): static
    {
        $this->amount = number_format(abs((float) $amount), 2, '.', '');
        $this->touch();

        return $this;
    }

    public function getFrequency(): string
    {
        return $this->frequency;
    }

    public function isYearly(): bool
    {
        return $this->frequency === self::FREQUENCY_YEARLY;
    }

    public function setFrequency(string $frequency): static
    {
        $this->frequency = $frequency === self::FREQUENCY_YEARLY ? self::FREQUENCY_YEARLY : self::FREQUENCY_MONTHLY;
        $this->touch();

        return $this;
    }

    public function getMonth(): ?int
    {
        return $this->month;
    }

    public function setMonth(?int $month): static
    {
        $this->month = $month !== null && $month >= 1 && $month <= 12 ? $month : null;
        $this->touch();

        return $this;
    }

    public function getStartDate(): \DateTimeInterface
    {
        return $this->startDate;
    }

    public function setStartDate(\DateTimeInterface $startDate): static
    {
        $this->startDate = $startDate;
        $this->touch();

        return $this;
    }

    public function getEndDate(): ?\DateTimeInterface
    {
        return $this->endDate;
    }

    public function setEndDate(?\DateTimeInterface $endDate): static
    {
        $this->endDate = $endDate;
        $this->touch();

        return $this;
    }

    public function getMember(): ?BankHouseholdMember
    {
        return $this->member;
    }

    public function setMember(?BankHouseholdMember $member): static
    {
        $this->member = $member;
        $this->touch();

        return $this;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function stop(): static
    {
        $this->isActive = false;
        $this->stoppedAt = new \DateTime();
        $this->touch();

        return $this;
    }

    public function getStoppedAt(): ?\DateTimeInterface
    {
        return $this->stoppedAt;
    }

    public function getCreatedAt(): \DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeInterface
    {
        return $this->updatedAt;
    }

    private function touch(): void
    {
        $this->updatedAt = new \DateTime();
    }
}
