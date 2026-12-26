<?php

namespace App\Entity;

use App\Repository\CourseAttachmentRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: CourseAttachmentRepository::class)]
#[ORM\Index(columns: ['user_id', 'receipt_id'], name: 'IDX_COURSE_ATTACHMENT_USER_RECEIPT')]
#[ORM\Index(columns: ['user_id', 'original_hash'], name: 'idx_course_attachment_original_hash')]
class CourseAttachment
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

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?CourseReceipt $receipt = null;

    #[ORM\Column(length: 1024)]
    private string $encryptedOriginalName = '';

    #[ORM\Column(length: 120)]
    private string $mimeType = '';

    #[ORM\Column]
    private int $sizeBytes = 0;

    #[ORM\Column(length: 64)]
    private string $contentHash = '';

    /**
     * Empreinte du fichier tel qu'il a ete envoye, avant conversion ou allegement: sert a reconnaitre un
     * fichier envoye deux fois. Null pour une image dont seule la version
     * legere a ete gardee.
     */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $originalHash = null;

    /** Vrai quand le fichier est chiffre avec la cle de l'application (toujours). */
    #[ORM\Column(options: ['default' => false])]
    private bool $encrypted = false;

    /** Vrai quand l'image a ete envoyee « Sans retouche »: aucune version legere ne la remplace. */
    #[ORM\Column(options: ['default' => false])]
    private bool $keptAsSent = false;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $archivedAt = null;

    /** Perte du fichier acceptee (app:courses:ticket-files --accept-missing): son absence n'est pas une erreur. */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $missingAcceptedAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $createdAt;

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

    public function getReceipt(): ?CourseReceipt
    {
        return $this->receipt;
    }

    public function setReceipt(?CourseReceipt $receipt): static
    {
        $this->receipt = $receipt;

        return $this;
    }

    public function getEncryptedOriginalName(): string
    {
        return $this->encryptedOriginalName;
    }

    public function setEncryptedOriginalName(string $encryptedOriginalName): static
    {
        $this->encryptedOriginalName = $encryptedOriginalName;

        return $this;
    }

    public function getMimeType(): string
    {
        return $this->mimeType;
    }

    public function setMimeType(string $mimeType): static
    {
        $this->mimeType = $mimeType;

        return $this;
    }

    public function getSizeBytes(): int
    {
        return $this->sizeBytes;
    }

    public function setSizeBytes(int $sizeBytes): static
    {
        $this->sizeBytes = max(0, $sizeBytes);

        return $this;
    }

    public function getContentHash(): string
    {
        return $this->contentHash;
    }

    public function getOriginalHash(): ?string
    {
        return $this->originalHash;
    }

    public function setOriginalHash(?string $originalHash): static
    {
        $this->originalHash = $originalHash;

        return $this;
    }

    public function isKeptAsSent(): bool
    {
        return $this->keptAsSent;
    }

    public function setKeptAsSent(bool $keptAsSent): static
    {
        $this->keptAsSent = $keptAsSent;

        return $this;
    }

    public function getArchivedAt(): ?\DateTimeInterface
    {
        return $this->archivedAt;
    }

    public function archive(): static
    {
        $this->archivedAt = new \DateTime();

        return $this;
    }

    public function isArchived(): bool
    {
        return $this->archivedAt !== null;
    }

    public function getMissingAcceptedAt(): ?\DateTimeInterface
    {
        return $this->missingAcceptedAt;
    }

    public function setMissingAcceptedAt(?\DateTimeInterface $missingAcceptedAt): static
    {
        $this->missingAcceptedAt = $missingAcceptedAt;

        return $this;
    }

    public function getCreatedAt(): \DateTimeInterface
    {
        return $this->createdAt;
    }

    public function isEncrypted(): bool
    {
        return $this->encrypted;
    }

    public function setEncrypted(bool $encrypted): static
    {
        $this->encrypted = $encrypted;

        return $this;
    }

    /**
     * Taille et empreinte (SHA-256) du contenu en clair. Le contenu lui-meme, chiffre, est dans un fichier
     * hors de la base, que cette empreinte designe (voir CourseAttachmentStorage).
     */
    public function setMeasures(int $sizeBytes, string $contentHash): static
    {
        $this->sizeBytes = $sizeBytes;
        $this->contentHash = $contentHash;

        return $this;
    }
}
