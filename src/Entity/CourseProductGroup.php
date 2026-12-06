<?php

namespace App\Entity;

use App\Repository\CourseProductGroupRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Nom usuel d'un produit, tel qu'on le dit ("Lait demi-écrémé 1 L"): il regroupe les produits
 * equivalents de toutes les marques et de toutes les enseignes, et c'est lui qu'on compare d'un magasin
 * a l'autre. Chaque produit du catalogue (App\Entity\CourseProduct) reste un article, avec sa marque
 * et ses libelles de ticket.
 */
#[ORM\Entity(repositoryClass: CourseProductGroupRepository::class)]
#[ORM\Index(columns: ['user_id', 'archived_at'], name: 'IDX_COURSE_PRODUCT_GROUP_USER_ARCHIVE')]
class CourseProductGroup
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

    public const COMPARE_KG = 'kg';
    public const COMPARE_L = 'l';
    public const COMPARE_UNIT = 'unit';
    public const COMPARE_PIECE = 'piece';
    public const COMPARE_UNITS = [self::COMPARE_KG, self::COMPARE_L, self::COMPARE_UNIT, self::COMPARE_PIECE];

    /**
     * Unite dans laquelle les prix de ce nom usuel se comparent: au kilo, au litre, a l'unite comptee
     * (voir $compareLabel) ou a la piece. Null tant qu'elle n'a pas ete choisie.
     */
    #[ORM\Column(length: 8, nullable: true)]
    private ?string $compareUnit = null;

    /** Nom de l'unite comptee, au singulier: "œuf", "couche", "lavage", "rouleau". */
    #[ORM\Column(length: 40, nullable: true)]
    private ?string $compareLabel = null;

    /** Vrai quand l'utilisateur a choisi lui-meme l'unite de comparaison: la machine ne la change plus. */
    #[ORM\Column(options: ['default' => false])]
    private bool $compareByUser = false;

    /** Photo envoyee par l'utilisateur pour ce nom usuel (identifiant public d'une App\Entity\CoursePicture). */
    #[ORM\Column(length: 26, nullable: true)]
    private ?string $pictureRef = null;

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

    public function getArchivedAt(): ?\DateTimeInterface
    {
        return $this->archivedAt;
    }

    public function archive(): static
    {
        $this->archivedAt = new \DateTime();

        return $this;
    }

    /** Remet en service un nom usuel archive (annulation d'une reunion faite par Claude). */
    public function restore(): static
    {
        $this->archivedAt = null;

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

    public function getCompareUnit(): ?string
    {
        return $this->compareUnit;
    }

    public function getCompareLabel(): ?string
    {
        return $this->compareLabel;
    }

    public function setCompare(?string $unit, ?string $label = null): static
    {
        $this->compareUnit = in_array($unit, self::COMPARE_UNITS, true) ? $unit : null;
        $label = $label !== null ? mb_substr(trim($label), 0, 40) : '';
        $this->compareLabel = $this->compareUnit === self::COMPARE_UNIT && $label !== '' ? $label : null;

        return $this;
    }

    public function isCompareByUser(): bool
    {
        return $this->compareByUser;
    }

    public function setCompareByUser(bool $compareByUser): static
    {
        $this->compareByUser = $compareByUser;

        return $this;
    }

    public function getPictureRef(): ?string
    {
        return $this->pictureRef;
    }

    public function setPictureRef(?string $pictureRef): static
    {
        $this->pictureRef = $pictureRef;

        return $this;
    }
}
