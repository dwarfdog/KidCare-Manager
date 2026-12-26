<?php

namespace App\Entity;

use App\Repository\CourseReceiptFormatRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Forme de ticket decrite par l'utilisateur depuis l'application (voir
 * App\Service\Course\Reader\ConfigurableReader): a quoi reconnaitre le ticket, ou commencent et
 * finissent les articles, quelles colonnes porte une ligne d'article. Un format de l'utilisateur
 * passe devant la lecture integree de la meme enseigne.
 */
#[ORM\Entity(repositoryClass: CourseReceiptFormatRepository::class)]
#[ORM\Index(columns: ['user_id', 'archived_at'], name: 'IDX_COURSE_FORMAT_USER_ARCHIVE')]
class CourseReceiptFormat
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

    /** Nom du format, en general l'enseigne ("Leclerc"). */
    #[ORM\Column(name: 'encrypted_name', type: 'encrypted_name', length: 2048, nullable: true)]
    private string $name = '';

    /** Texte present sur tous les tickets de cette forme ("E.LECLERC"), sans tenir compte de la casse. */
    #[ORM\Column(name: 'encrypted_detect_text', type: 'encrypted_name', length: 2048, nullable: true)]
    private string $detectText = '';

    #[ORM\Column(length: 2, options: ['default' => 'FR'])]
    private string $country = 'FR';

    /**
     * Description de la forme, voir ConfigurableReader::DEFAULTS.
     *
     * @var array<string, mixed>
     */
    #[ORM\Column(name: 'encrypted_config', type: 'encrypted_json', nullable: true)]
    private array $config = [];

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $archivedAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $updatedAt;

    public function __construct()
    {
        $this->publicId = UlidGenerator::generate();
        $this->createdAt = new \DateTime();
        $this->updatedAt = new \DateTime();
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = mb_substr(trim($name), 0, 120);

        return $this;
    }

    public function getDetectText(): string
    {
        return $this->detectText;
    }

    public function setDetectText(string $detectText): static
    {
        $this->detectText = mb_substr(trim($detectText), 0, 120);

        return $this;
    }

    public function getCountry(): string
    {
        return $this->country;
    }

    public function setCountry(string $country): static
    {
        $this->country = preg_match('/^[A-Za-z]{2}$/', $country) === 1 ? strtoupper($country) : 'FR';

        return $this;
    }

    /** @return array<string, mixed> */
    public function getConfig(): array
    {
        return $this->config;
    }

    /** @param array<string, mixed> $config */
    public function setConfig(array $config): static
    {
        $this->config = $config;
        $this->updatedAt = new \DateTime();

        return $this;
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

    public function getUpdatedAt(): \DateTimeInterface
    {
        return $this->updatedAt;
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
}
