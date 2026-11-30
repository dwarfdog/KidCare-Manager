<?php

namespace App\Entity;

use App\Repository\BankCategoryRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: BankCategoryRepository::class)]
#[ORM\Index(columns: ['user_id', 'type', 'archived_at'], name: 'IDX_BANK_CATEGORY_USER_TYPE_ARCHIVE')]
class BankCategory
{
    public const TYPE_INCOME = 'income';
    public const TYPE_EXPENSE = 'expense';
    public const TYPE_TRANSFER = 'transfer';
    public const TYPE_NEUTRAL = 'neutral';

    public const FAMILY_NEED = 'need';
    public const FAMILY_WANT = 'want';
    public const FAMILY_SAVING = 'saving';

    public const FAMILIES = [
        self::FAMILY_NEED => 'Besoins',
        self::FAMILY_WANT => 'Envies',
        self::FAMILY_SAVING => 'Épargne',
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 26, unique: true)]
    private string $publicId;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $user = null;

    #[ORM\Column(length: 120)]
    private string $name = '';

    #[ORM\Column(length: 24)]
    private string $type = self::TYPE_EXPENSE;

    #[ORM\Column(length: 24)]
    private string $color = '#0f766e';

    #[ORM\Column(length: 60)]
    private string $icon = 'tag';

    #[ORM\Column(options: ['default' => false])]
    private bool $isDefault = false;

    /** Famille de la repartition besoins / envies / epargne; null tant que la categorie n'est pas classee. */
    #[ORM\Column(length: 16, nullable: true)]
    private ?string $budgetFamily = null;

    /** Nature par defaut d'une entree rangee dans cette categorie (cf. BankTransaction::NATURES). */
    #[ORM\Column(length: 16, nullable: true)]
    private ?string $incomeNature = null;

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

    public function setName(string $name): static
    {
        $this->name = trim($name);

        return $this;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function setType(string $type): static
    {
        $this->type = $type;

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

    public function setIcon(string $icon): static
    {
        $this->icon = $icon;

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

    public function getBudgetFamily(): ?string
    {
        return $this->budgetFamily;
    }

    public function setBudgetFamily(?string $budgetFamily): static
    {
        $this->budgetFamily = $budgetFamily !== null && isset(self::FAMILIES[$budgetFamily]) ? $budgetFamily : null;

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

    public function getIncomeNature(): ?string
    {
        return $this->incomeNature;
    }

    public function setIncomeNature(?string $nature): static
    {
        $this->incomeNature = $nature !== null && isset(BankTransaction::NATURES[$nature]) ? $nature : null;

        return $this;
    }

    /** Nature retenue pour une entree de cette categorie quand rien n'est precise. */
    public function resolveIncomeNature(): string
    {
        if ($this->incomeNature !== null) {
            return $this->incomeNature;
        }

        return $this->type === self::TYPE_EXPENSE ? BankTransaction::NATURE_REFUND : BankTransaction::NATURE_INCOME;
    }
}
