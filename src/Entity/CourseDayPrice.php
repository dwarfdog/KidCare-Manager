<?php

namespace App\Entity;

use App\Repository\CourseDayPriceRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Prix du jour d'un produit dans un magasin, trouve sur le web a la demande (recherche de Claude sur le
 * site ou le catalogue de l'enseigne). Ce n'est pas un prix lu sur un ticket: il est toujours affiche
 * avec sa source et sa date. Il porte sur un nom usuel (l'article trouve peut etre d'une autre marque
 * que celles deja achetees) ou sur un article precis.
 */
#[ORM\Entity(repositoryClass: CourseDayPriceRepository::class)]
#[ORM\Index(columns: ['user_id', 'product_group_id'], name: 'IDX_COURSE_DAY_PRICE_USER_GROUP')]
#[ORM\Index(columns: ['user_id', 'product_id'], name: 'IDX_COURSE_DAY_PRICE_USER_PRODUCT')]
class CourseDayPrice
{
    public const SOURCE_WEB = 'web';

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
    #[ORM\JoinColumn(name: 'product_group_id', nullable: true, onDelete: 'CASCADE')]
    private ?CourseProductGroup $group = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?CourseProduct $product = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?CourseStore $store = null;

    #[ORM\Column(length: 120)]
    private string $chain = '';

    #[ORM\Column(length: 20)]
    private string $source = self::SOURCE_WEB;

    /** Nom de l'article tel que la source le donne. */
    #[ORM\Column(length: 255)]
    private string $label = '';

    /** Prix de l'article (le paquet, ou le kilo pour un produit vendu au poids). */
    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 4)]
    private string $price = '0.0000';

    /** Unite du prix: piece, kg ou l. */
    #[ORM\Column(length: 12)]
    private string $unit = CourseProduct::UNIT_PIECE;

    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 3, nullable: true)]
    private ?string $contentQuantity = null;

    #[ORM\Column(length: 12, nullable: true)]
    private ?string $contentUnit = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 3, nullable: true)]
    private ?string $unitCount = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $discounted = false;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $sourceUrl = null;

    #[ORM\Column(length: 8)]
    private string $confidence = 'medium';

    #[ORM\Column(type: Types::DATE_MUTABLE)]
    private \DateTimeInterface $observedOn;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $fetchedAt;

    public function __construct()
    {
        $this->publicId = UlidGenerator::generate();
        $this->observedOn = new \DateTime('today');
        $this->fetchedAt = new \DateTime();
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

    public function getGroup(): ?CourseProductGroup
    {
        return $this->group;
    }

    public function setGroup(?CourseProductGroup $group): static
    {
        $this->group = $group;

        return $this;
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

    public function getChain(): string
    {
        return $this->chain;
    }

    public function setChain(string $chain): static
    {
        $this->chain = mb_substr(trim($chain), 0, 120);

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

    public function getLabel(): string
    {
        return $this->label;
    }

    public function setLabel(string $label): static
    {
        $this->label = mb_substr(trim($label), 0, 255);

        return $this;
    }

    public function getPrice(): float
    {
        return (float) $this->price;
    }

    public function setPrice(float|string $price): static
    {
        $this->price = number_format((float) $price, 4, '.', '');

        return $this;
    }

    public function getUnit(): string
    {
        return $this->unit;
    }

    public function setUnit(string $unit): static
    {
        $this->unit = $unit;

        return $this;
    }

    /** @return array{quantity: float, unit: string}|null */
    public function getContent(): ?array
    {
        return $this->contentQuantity !== null && $this->contentUnit !== null && (float) $this->contentQuantity > 0
            ? ['quantity' => (float) $this->contentQuantity, 'unit' => $this->contentUnit]
            : null;
    }

    public function setContent(?float $quantity, ?string $unit): static
    {
        $known = $quantity !== null && $quantity > 0 && $unit !== null && in_array($unit, CourseProduct::UNITS, true);
        $this->contentQuantity = $known ? number_format((float) $quantity, 3, '.', '') : null;
        $this->contentUnit = $known ? $unit : null;

        return $this;
    }

    public function getUnitCount(): ?float
    {
        return $this->unitCount !== null ? (float) $this->unitCount : null;
    }

    public function setUnitCount(?float $unitCount): static
    {
        $this->unitCount = $unitCount !== null && $unitCount > 0 ? number_format($unitCount, 3, '.', '') : null;

        return $this;
    }

    public function isDiscounted(): bool
    {
        return $this->discounted;
    }

    public function setDiscounted(bool $discounted): static
    {
        $this->discounted = $discounted;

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

    public function getConfidence(): string
    {
        return $this->confidence;
    }

    public function setConfidence(string $confidence): static
    {
        $this->confidence = $confidence;

        return $this;
    }

    public function getObservedOn(): \DateTimeInterface
    {
        return $this->observedOn;
    }

    public function setObservedOn(\DateTimeInterface $observedOn): static
    {
        $this->observedOn = $observedOn;

        return $this;
    }

    public function getFetchedAt(): \DateTimeInterface
    {
        return $this->fetchedAt;
    }
}
