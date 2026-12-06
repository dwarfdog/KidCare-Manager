<?php

namespace App\Entity;

use App\Repository\BankHouseholdMemberRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Personne du foyer a qui l'on peut attribuer un compte, une recurrence, un pret ou une operation.
 * L'absence de personne signifie toujours "le foyer".
 */
#[ORM\Entity(repositoryClass: BankHouseholdMemberRepository::class)]
#[ORM\Index(columns: ['user_id', 'archived_at'], name: 'IDX_BANK_MEMBER_USER_ARCHIVE')]
class BankHouseholdMember
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 26, unique: true)]
    private string $publicId;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $user = null;

    #[ORM\Column(length: 80)]
    private string $name = '';

    #[ORM\Column(length: 24)]
    private string $color = '#0f766e';

    /** Part des charges communes attendue de cette personne, en pourcentage; null = parts egales. */
    #[ORM\Column(type: Types::DECIMAL, precision: 5, scale: 2, nullable: true)]
    private ?string $sharePercent = null;

    /** Enfant garde: propose pour l'attribution d'une garde dans la partie Nounou. */
    #[ORM\Column(options: ['default' => false])]
    private bool $isCaredChild = false;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $archivedAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $createdAt;

    public function __construct()
    {
        $this->publicId = UlidGenerator::generate();
        $this->createdAt = new \DateTime();
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = mb_substr(trim($name), 0, 80);

        return $this;
    }

    public function getColor(): string
    {
        return $this->color;
    }

    public function setColor(string $color): static
    {
        $this->color = preg_match('/^#[0-9a-fA-F]{6}$/', $color) === 1 ? strtolower($color) : '#0f766e';

        return $this;
    }

    public function getSharePercent(): ?float
    {
        return $this->sharePercent !== null ? (float) $this->sharePercent : null;
    }

    public function setSharePercent(?float $percent): static
    {
        $this->sharePercent = $percent !== null ? number_format(max(0.0, min(100.0, $percent)), 2, '.', '') : null;

        return $this;
    }

    public function isArchived(): bool
    {
        return $this->archivedAt !== null;
    }

    public function archive(): static
    {
        $this->archivedAt = new \DateTime();

        return $this;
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

    public function isCaredChild(): bool
    {
        return $this->isCaredChild;
    }

    public function setIsCaredChild(bool $isCaredChild): static
    {
        $this->isCaredChild = $isCaredChild;

        return $this;
    }
}
