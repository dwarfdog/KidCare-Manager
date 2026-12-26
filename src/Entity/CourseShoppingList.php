<?php

namespace App\Entity;

use App\Repository\CourseShoppingListRepository;
use App\Service\UlidGenerator;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: CourseShoppingListRepository::class)]
#[ORM\Index(columns: ['user_id', 'archived_at'], name: 'IDX_COURSE_SHOPPING_LIST_USER_ARCHIVE')]
class CourseShoppingList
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

    #[ORM\Column(name: 'encrypted_name', type: 'encrypted_name', length: 2048, nullable: true)]
    private string $name = '';

    /** Derniere demande d'actualisation des prix du jour pour cette liste, et sa fin. */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $pricesRequestedAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $pricesRefreshedAt = null;

    #[ORM\Column(name: 'encrypted_prices_note', type: 'encrypted_text', length: 2048, nullable: true)]
    private ?string $pricesNote = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $completedAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $archivedAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $createdAt;

    /** Compteur de version: avance a chaque changement de la liste ou d'une de ses lignes. */
    #[ORM\Column(options: ['default' => 0])]
    private int $version = 0;

    /** @var Collection<int, CourseShoppingListItem> */
    #[ORM\OneToMany(mappedBy: 'shoppingList', targetEntity: CourseShoppingListItem::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $items;

    public function __construct()
    {
        $this->publicId = UlidGenerator::generate();
        $this->createdAt = new \DateTime();
        $this->items = new ArrayCollection();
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

    public function getCompletedAt(): ?\DateTimeInterface
    {
        return $this->completedAt;
    }

    public function markCompleted(): static
    {
        $this->completedAt = new \DateTime();

        return $this;
    }

    public function reopen(): static
    {
        $this->completedAt = null;

        return $this;
    }

    public function isCompleted(): bool
    {
        return $this->completedAt !== null;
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

    /** @return Collection<int, CourseShoppingListItem> */
    public function getItems(): Collection
    {
        return $this->items;
    }

    public function addItem(CourseShoppingListItem $item): static
    {
        if (!$this->items->contains($item)) {
            $this->items->add($item);
            $item->setShoppingList($this);
        }

        return $this;
    }

    public function removeItem(CourseShoppingListItem $item): static
    {
        $this->items->removeElement($item);

        return $this;
    }

    public function getPricesRequestedAt(): ?\DateTimeInterface
    {
        return $this->pricesRequestedAt;
    }

    public function getPricesRefreshedAt(): ?\DateTimeInterface
    {
        return $this->pricesRefreshedAt;
    }

    public function getPricesNote(): ?string
    {
        return $this->pricesNote;
    }

    public function markPricesRequested(): static
    {
        $this->pricesRequestedAt = new \DateTime();
        $this->pricesNote = null;

        return $this;
    }

    public function markPricesRefreshed(?string $note): static
    {
        $this->pricesRefreshedAt = new \DateTime();
        $this->pricesNote = $note !== null ? mb_substr($note, 0, 255) : null;

        return $this;
    }

    /** Vrai tant qu'une actualisation demandee il y a moins de vingt minutes n'est pas terminee. */
    public function isRefreshingPrices(): bool
    {
        return $this->pricesRequestedAt !== null
            && ($this->pricesRefreshedAt === null || $this->pricesRefreshedAt < $this->pricesRequestedAt)
            && $this->pricesRequestedAt > new \DateTime('-20 minutes');
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    /** A appeler a chaque changement de la liste ou d'une de ses lignes. */
    public function touch(): static
    {
        ++$this->version;

        return $this;
    }
}
