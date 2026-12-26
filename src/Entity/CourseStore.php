<?php

namespace App\Entity;

use App\Repository\CourseStoreRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: CourseStoreRepository::class)]
#[ORM\Index(columns: ['user_id', 'archived_at'], name: 'IDX_COURSE_STORE_USER_ARCHIVE')]
class CourseStore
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

    #[ORM\Column(length: 2048)]
    private string $encryptedName = '';

    #[ORM\Column(name: 'encrypted_chain', type: 'encrypted_text', length: 2048, nullable: true)]
    private ?string $chain = null;

    #[ORM\Column(length: 2048, nullable: true)]
    private ?string $encryptedAddress = null;

    /** Pays du magasin (FR, DE...): sert a comparer les prix de part et d'autre de la frontiere. */
    #[ORM\Column(length: 2, options: ['default' => 'FR'])]
    private string $country = 'FR';

    /** Identifiant OpenStreetMap du magasin ("node/123456"), quand il vient de la recherche des magasins du secteur. */
    #[ORM\Column(name: 'encrypted_osm_ref', type: 'encrypted_text', length: 255, nullable: true)]
    private ?string $osmRef = null;

    /** Position du magasin: « latitude,longitude », six decimales chacune. */
    #[ORM\Column(name: 'encrypted_position', type: 'encrypted_text', length: 255, nullable: true)]
    private ?string $position = null;

    /** Magasin d'habitude: seuls ceux-la entrent dans les calculs de la liste de courses. */
    #[ORM\Column(options: ['default' => true])]
    private bool $usual = true;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $archivedAt = null;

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

    public function getEncryptedName(): string
    {
        return $this->encryptedName;
    }

    public function setEncryptedName(string $encryptedName): static
    {
        $this->encryptedName = $encryptedName;

        return $this;
    }

    public function getChain(): ?string
    {
        return $this->chain;
    }

    public function setChain(?string $chain): static
    {
        $chain = trim((string) $chain);
        $this->chain = $chain !== '' ? $chain : null;

        return $this;
    }

    public function getEncryptedAddress(): ?string
    {
        return $this->encryptedAddress;
    }

    public function setEncryptedAddress(?string $encryptedAddress): static
    {
        $this->encryptedAddress = $encryptedAddress;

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

    public function getCreatedAt(): \DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getCountry(): string
    {
        return $this->country;
    }

    public function setCountry(?string $country): static
    {
        $country = strtoupper(trim((string) $country));
        $this->country = preg_match('/^[A-Z]{2}$/', $country) === 1 ? $country : 'FR';

        return $this;
    }

    public function getOsmRef(): ?string
    {
        return $this->osmRef;
    }

    public function setOsmRef(?string $osmRef): static
    {
        $this->osmRef = $osmRef !== null && preg_match('/^(node|way|relation)\/\d+$/', $osmRef) === 1 ? $osmRef : null;

        return $this;
    }

    public function getLatitude(): ?float
    {
        return $this->position !== null ? (float) explode(',', $this->position)[0] : null;
    }

    public function getLongitude(): ?float
    {
        return $this->position !== null ? (float) (explode(',', $this->position)[1] ?? 0) : null;
    }

    public function setPosition(?float $latitude, ?float $longitude): static
    {
        $valid = $latitude !== null && $longitude !== null && abs($latitude) <= 90 && abs($longitude) <= 180;
        $this->position = $valid ? number_format($latitude, 6, '.', '') . ',' . number_format($longitude, 6, '.', '') : null;

        return $this;
    }

    public function isUsual(): bool
    {
        return $this->usual;
    }

    public function setUsual(bool $usual): static
    {
        $this->usual = $usual;

        return $this;
    }
}
