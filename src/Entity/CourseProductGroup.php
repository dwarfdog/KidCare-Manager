<?php

namespace App\Entity;

use App\Repository\CourseProductGroupRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Type de produit, large, sous son nom courant (« Mimolette », « Œufs », « Yaourts aux fruits »): il regroupe les
 * articles equivalents de toutes les marques et de toutes les enseignes, et sert de base a la comparaison entre
 * magasins. Il porte l'unite de comparaison de ses articles; sa famille et sa sous-categorie sont celles de ses
 * articles (les memes pour tous). Chaque produit du catalogue (App\Entity\CourseProduct) reste un article, avec sa
 * marque, sa precision et ses libelles de ticket. « Nom usuel » designe le meme niveau dans le code.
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
    /** Reglage « a la piece »: accepte en entree et converti en « à l'unité » sans nom d'unite, jamais enregistre. */
    public const COMPARE_PIECE = 'piece';
    public const COMPARE_UNITS = [self::COMPARE_KG, self::COMPARE_L, self::COMPARE_UNIT];

    /**
     * Unite dans laquelle les prix de ce type se comparent: au kilo, au litre, ou a l'unite (le prix divise
     * par le nombre d'unites du paquet; voir $compareLabel). Null tant qu'elle n'a pas ete choisie.
     */
    #[ORM\Column(length: 8, nullable: true)]
    private ?string $compareUnit = null;

    /** Nom de l'unite, au singulier: « œuf », « couche », « lavage », « rouleau ». Null: « pièce ». */
    #[ORM\Column(name: 'encrypted_compare_label', type: 'encrypted_text', length: 2048, nullable: true)]
    private ?string $compareLabel = null;

    /** Vrai pour une unite de comparaison choisie manuellement: les traitements automatiques ne la changent pas. */
    #[ORM\Column(options: ['default' => false])]
    private bool $compareByUser = false;

    /**
     * Vrai pour un nom saisi manuellement: le rangement automatique par Claude ne renomme pas ce type et n'en retire
     * aucun article.
     */
    #[ORM\Column(options: ['default' => false])]
    private bool $nameByUser = false;

    /** Photo envoyee par l'utilisateur pour ce type (identifiant public d'une App\Entity\CoursePicture). */
    #[ORM\Column(length: 26, nullable: true)]
    private ?string $pictureRef = null;

    /** « Ne plus proposer » dans « À racheter bientôt »: date de l'exclusion. Null: ce type y est propose. */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $rebuyHiddenAt = null;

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

    public function getRebuyHiddenAt(): ?\DateTimeInterface
    {
        return $this->rebuyHiddenAt;
    }

    public function setRebuyHiddenAt(?\DateTimeInterface $rebuyHiddenAt): static
    {
        $this->rebuyHiddenAt = $rebuyHiddenAt;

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

    /** Remet en service un type archive (annulation d'une reunion faite par Claude, article retabli). */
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
        if ($unit === self::COMPARE_PIECE) {
            // « A la piece » equivaut a « à l'unité » sans nom d'unite.
            [$unit, $label] = [self::COMPARE_UNIT, null];
        }
        $this->compareUnit = in_array($unit, self::COMPARE_UNITS, true) ? $unit : null;
        $label = $label !== null ? mb_substr(trim($label), 0, 40) : '';
        $this->compareLabel = $this->compareUnit === self::COMPARE_UNIT && $label !== '' && !in_array(mb_strtolower($label), ['pièce', 'piece', 'pièces', 'pieces'], true) ? $label : null;

        return $this;
    }

    public function isNameByUser(): bool
    {
        return $this->nameByUser;
    }

    public function setNameByUser(bool $nameByUser): static
    {
        $this->nameByUser = $nameByUser;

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
