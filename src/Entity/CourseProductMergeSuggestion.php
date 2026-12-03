<?php

namespace App\Entity;

use App\Repository\CourseProductMergeSuggestionRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Proposition de reunir deux fiches du catalogue qui semblent etre le meme article, quand ce n'est
 * pas assez sûr pour le faire d'office. L'utilisateur l'accepte ou la refuse.
 */
#[ORM\Entity(repositoryClass: CourseProductMergeSuggestionRepository::class)]
#[ORM\Index(columns: ['user_id', 'status'], name: 'IDX_COURSE_MERGE_SUGGESTION_USER_STATUS')]
class CourseProductMergeSuggestion
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_ACCEPTED = 'accepted';
    public const STATUS_REFUSED = 'refused';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 26, unique: true)]
    private string $publicId;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $user = null;

    /** La fiche qui serait reprise par l'autre. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?CourseProduct $product = null;

    /** La fiche qui serait gardee. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?CourseProduct $target = null;

    /** Pourquoi les deux fiches se ressemblent, en clair pour l'utilisateur. */
    #[ORM\Column(length: 2048)]
    private string $encryptedReason = '';

    #[ORM\Column(length: 10)]
    private string $status = self::STATUS_PENDING;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $decidedAt = null;

    public function __construct()
    {
        $this->publicId = UlidGenerator::generate();
        $this->createdAt = new \DateTime();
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

    public function getProduct(): ?CourseProduct
    {
        return $this->product;
    }

    public function setProduct(?CourseProduct $product): static
    {
        $this->product = $product;

        return $this;
    }

    public function getTarget(): ?CourseProduct
    {
        return $this->target;
    }

    public function setTarget(?CourseProduct $target): static
    {
        $this->target = $target;

        return $this;
    }

    public function getEncryptedReason(): string
    {
        return $this->encryptedReason;
    }

    public function setEncryptedReason(string $encryptedReason): static
    {
        $this->encryptedReason = $encryptedReason;

        return $this;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function decide(bool $accepted): static
    {
        $this->status = $accepted ? self::STATUS_ACCEPTED : self::STATUS_REFUSED;
        $this->decidedAt = new \DateTime();

        return $this;
    }

    public function getCreatedAt(): \DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getDecidedAt(): ?\DateTimeInterface
    {
        return $this->decidedAt;
    }
}
