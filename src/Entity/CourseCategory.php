<?php

namespace App\Entity;

use App\Repository\CourseCategoryRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: CourseCategoryRepository::class)]
#[ORM\Index(columns: ['user_id', 'archived_at'], name: 'IDX_COURSE_CATEGORY_USER_ARCHIVE')]
class CourseCategory
{
    /** Nom de la famille de repli, creee avec le compte (App\Service\Course\CourseCategorySeeder). */
    public const CATCH_ALL = 'Autres';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 26, unique: true)]
    private string $publicId;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $user = null;

    #[ORM\Column(name: 'encrypted_name', type: 'encrypted_name', length: 2048, nullable: true)]
    private string $name = '';

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private ?BankCategory $parentCategory = null;

    #[ORM\Column(length: 24)]
    private string $color = '#ea580c';

    #[ORM\Column(length: 60)]
    private string $icon = 'shopping-basket';

    #[ORM\Column(options: ['default' => false])]
    private bool $isDefault = false;

    /** Vrai: les types de cette famille ne sont jamais proposes dans « À racheter bientôt » (Reglages des courses). */
    #[ORM\Column(options: ['default' => false])]
    private bool $rebuyExcluded = false;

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

    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Vrai pour la famille « Autres », celle ou va ce qui n'est pas encore classe. La regle n'est ecrite
     * qu'ici: les ecrans, le classement d'un coup et la confirmation sans relecture la demandent tous.
     */
    public function isCatchAll(): bool
    {
        return mb_strtolower($this->name) === mb_strtolower(self::CATCH_ALL);
    }

    public function setName(string $name): static
    {
        $this->name = trim($name);

        return $this;
    }

    public function getParentCategory(): ?BankCategory
    {
        return $this->parentCategory;
    }

    public function setParentCategory(?BankCategory $parentCategory): static
    {
        $this->parentCategory = $parentCategory;

        return $this;
    }

    public function getColor(): string
    {
        return $this->color;
    }

    public function setColor(string $color): static
    {
        $this->color = $color;

        return $this;
    }

    public function getIcon(): string
    {
        return $this->icon;
    }

    /** Vide: l'icone de depart. */
    public function setIcon(?string $icon): static
    {
        $this->icon = trim((string) $icon) !== '' ? trim((string) $icon) : 'shopping-basket';

        return $this;
    }

    public function isDefault(): bool
    {
        return $this->isDefault;
    }

    public function setDefault(bool $isDefault): static
    {
        $this->isDefault = $isDefault;

        return $this;
    }

    public function isRebuyExcluded(): bool
    {
        return $this->rebuyExcluded;
    }

    public function setRebuyExcluded(bool $rebuyExcluded): static
    {
        $this->rebuyExcluded = $rebuyExcluded;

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
}
