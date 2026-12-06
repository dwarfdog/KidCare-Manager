<?php

namespace App\Entity;

use App\Repository\CourseAiChangeRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Un changement que Claude a propose ou fait sur le catalogue (renommer, reunir deux fiches, ranger...),
 * avec l'etat d'avant: il peut etre accepte, refuse, ou annule apres coup. Les changements d'une meme
 * demande partagent leur lot ($batchId). L'avant et l'apres sont du JSON chiffre (ils portent des noms
 * de produits).
 */
#[ORM\Entity(repositoryClass: CourseAiChangeRepository::class)]
#[ORM\Index(columns: ['user_id', 'batch_id'], name: 'IDX_COURSE_AI_CHANGE_USER_BATCH')]
#[ORM\Index(columns: ['user_id', 'status'], name: 'IDX_COURSE_AI_CHANGE_USER_STATUS')]
class CourseAiChange
{
    public const STATUS_PROPOSED = 'proposed';
    public const STATUS_APPLIED = 'applied';
    public const STATUS_REFUSED = 'refused';
    public const STATUS_UNDONE = 'undone';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 26, unique: true)]
    private string $publicId;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $user = null;

    /** Fiche concernee; null si elle a disparu depuis. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?CourseProduct $product = null;

    #[ORM\Column(length: 26)]
    private string $batchId = '';

    #[ORM\Column(length: 16)]
    private string $kind = '';

    #[ORM\Column(length: 10)]
    private string $status = self::STATUS_PROPOSED;

    #[ORM\Column(type: Types::TEXT)]
    private string $encryptedBefore = '';

    #[ORM\Column(type: Types::TEXT)]
    private string $encryptedAfter = '';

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

    public function setUser(User $user): static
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

    public function getBatchId(): string
    {
        return $this->batchId;
    }

    public function setBatchId(string $batchId): static
    {
        $this->batchId = $batchId;

        return $this;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function setKind(string $kind): static
    {
        $this->kind = $kind;

        return $this;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): static
    {
        $this->status = $status;
        $this->decidedAt = $status === self::STATUS_PROPOSED ? null : new \DateTime();

        return $this;
    }

    public function getEncryptedBefore(): string
    {
        return $this->encryptedBefore;
    }

    public function setEncryptedBefore(string $encryptedBefore): static
    {
        $this->encryptedBefore = $encryptedBefore;

        return $this;
    }

    public function getEncryptedAfter(): string
    {
        return $this->encryptedAfter;
    }

    public function setEncryptedAfter(string $encryptedAfter): static
    {
        $this->encryptedAfter = $encryptedAfter;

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
