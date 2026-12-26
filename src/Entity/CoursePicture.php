<?php

namespace App\Entity;

use App\Repository\CoursePictureRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Image gardee dans la base (donc dans les sauvegardes): photo d'un produit ou d'un nom usuel envoyee
 * par l'utilisateur, ou logo d'une enseigne. Toujours reduite avant d'etre enregistree. Les fiches la
 * designent par son identifiant public (colonne pictureRef), sans jointure: une liste de produits ne
 * charge ainsi jamais le contenu des images.
 */
#[ORM\Entity(repositoryClass: CoursePictureRepository::class)]
class CoursePicture
{
    public const SOURCE_UPLOAD = 'upload';
    public const SOURCE_WIKIMEDIA = 'wikimedia';
    /** Forme d'un identifiant public, exigee par l'adresse d'une image. */
    public const REFERENCE = '[0-9A-HJKMNP-TV-Z]{26}';

    /** Vrai quand cette reference peut designer une image: une autre valeur n'a pas d'adresse. */
    public static function isReference(?string $ref): bool
    {
        return $ref !== null && preg_match('/^' . self::REFERENCE . '$/D', $ref) === 1;
    }

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 26, unique: true)]
    private string $publicId;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $user = null;

    #[ORM\Column(length: 40)]
    private string $mime = 'image/jpeg';

    /** Contenu de l'image (chiffre dans la base, comme les autres textes). */
    #[ORM\Column(name: 'encrypted_data', type: 'encrypted_name', nullable: true)]
    private string $data = '';

    #[ORM\Column]
    private int $width = 0;

    #[ORM\Column]
    private int $height = 0;

    #[ORM\Column(length: 20)]
    private string $source = self::SOURCE_UPLOAD;

    #[ORM\Column(name: 'encrypted_source_url', type: 'encrypted_text', length: 2048, nullable: true)]
    private ?string $sourceUrl = null;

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

    public function getMime(): string
    {
        return $this->mime;
    }

    public function setMime(string $mime): static
    {
        $this->mime = $mime;

        return $this;
    }

    public function getBinary(): string
    {
        return $this->data;
    }

    public function setBinary(string $binary): static
    {
        $this->data = $binary;

        return $this;
    }

    public function getWidth(): int
    {
        return $this->width;
    }

    public function getHeight(): int
    {
        return $this->height;
    }

    public function setSize(int $width, int $height): static
    {
        $this->width = $width;
        $this->height = $height;

        return $this;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function setSource(string $source): static
    {
        $this->source = $source;

        return $this;
    }

    public function getSourceUrl(): ?string
    {
        return $this->sourceUrl;
    }

    public function setSourceUrl(?string $sourceUrl): static
    {
        $this->sourceUrl = $sourceUrl !== null ? mb_substr($sourceUrl, 0, 500) : null;

        return $this;
    }

    public function getCreatedAt(): \DateTimeInterface
    {
        return $this->createdAt;
    }
}
