<?php

namespace App\Entity;

use App\Repository\CourseOfferRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Offre vue en magasin ou dans un prospectus, saisie a la main: un produit, un magasin, un prix et
 * les dates de validite. Pendant sa validite, la liste de courses la prend en compte.
 */
#[ORM\Entity(repositoryClass: CourseOfferRepository::class)]
#[ORM\Index(columns: ['user_id', 'ends_on'], name: 'IDX_COURSE_OFFER_USER_END')]
#[ORM\Index(columns: ['product_id'], name: 'IDX_COURSE_OFFER_PRODUCT')]
class CourseOffer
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
    private ?CourseProduct $product = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?CourseStore $store = null;

    /** Prix de l'offre pour une unite ($unit). */
    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 4)]
    private string $unitPrice = '0.0000';

    #[ORM\Column(length: 12)]
    private string $unit = CourseProduct::UNIT_PIECE;

    /**
     * Contenu du paquet en promotion quand il differe de celui de l'article (« Pour ce prix seulement »); null: celui
     * de l'article.
     */
    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 3, nullable: true)]
    private ?string $contentQuantity = null;

    #[ORM\Column(length: 12, nullable: true)]
    private ?string $contentUnit = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 3, nullable: true)]
    private ?string $unitCount = null;

    #[ORM\Column(type: Types::DATE_MUTABLE)]
    private \DateTimeInterface $startsOn;

    #[ORM\Column(type: Types::DATE_MUTABLE)]
    private \DateTimeInterface $endsOn;

    #[ORM\Column(name: 'encrypted_note', type: 'encrypted_text', length: 2048, nullable: true)]
    private ?string $note = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $archivedAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $createdAt;

    public function __construct()
    {
        $this->publicId = UlidGenerator::generate();
        $this->startsOn = new \DateTime('today');
        $this->endsOn = new \DateTime('today');
        $this->createdAt = new \DateTime();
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

    public function getStore(): ?CourseStore
    {
        return $this->store;
    }

    public function setStore(?CourseStore $store): static
    {
        $this->store = $store;

        return $this;
    }

    public function getUnitPrice(): float
    {
        return (float) $this->unitPrice;
    }

    public function setUnitPrice(float|string $unitPrice): static
    {
        $this->unitPrice = number_format((float) $unitPrice, 4, '.', '');

        return $this;
    }

    public function getUnit(): string
    {
        return $this->unit;
    }

    public function setUnit(string $unit): static
    {
        $this->unit = in_array($unit, CourseProduct::UNITS, true) ? $unit : CourseProduct::UNIT_PIECE;

        return $this;
    }

    public function getStartsOn(): \DateTimeInterface
    {
        return $this->startsOn;
    }

    public function setStartsOn(\DateTimeInterface $startsOn): static
    {
        $this->startsOn = $startsOn;

        return $this;
    }

    public function getEndsOn(): \DateTimeInterface
    {
        return $this->endsOn;
    }

    public function setEndsOn(\DateTimeInterface $endsOn): static
    {
        $this->endsOn = $endsOn;

        return $this;
    }

    /** @return array{quantity: float, unit: string}|null contenu propre a cette offre, ou null: celui de l'article */
    public function getContent(): ?array
    {
        return $this->contentQuantity !== null && $this->contentUnit !== null && (float) $this->contentQuantity > 0
            ? ['quantity' => (float) $this->contentQuantity, 'unit' => $this->contentUnit]
            : null;
    }

    public function getUnitCount(): ?float
    {
        return $this->unitCount !== null ? (float) $this->unitCount : null;
    }

    /** Nombre d'unites propre a cette offre, sans contenu connu; avec un contenu, il se donne par setContent(). */
    public function setUnitCount(?float $count): static
    {
        $this->unitCount = $count !== null && $count > 0 ? number_format($count, 3, '.', '') : null;

        return $this;
    }

    public function setContent(?float $quantity, ?string $unit, ?float $count): static
    {
        $known = $quantity !== null && $quantity > 0 && $unit !== null && $unit !== '';
        $this->contentQuantity = $known ? number_format($quantity, 3, '.', '') : null;
        $this->contentUnit = $known ? $unit : null;
        $this->unitCount = $known && $count !== null && $count > 0 ? number_format($count, 3, '.', '') : null;

        return $this;
    }

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function setNote(?string $note): static
    {
        $this->note = $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 255) : null;

        return $this;
    }

    public function isActiveOn(\DateTimeInterface $day): bool
    {
        $date = $day->format('Y-m-d');

        return $this->archivedAt === null && $this->startsOn->format('Y-m-d') <= $date && $date <= $this->endsOn->format('Y-m-d');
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
