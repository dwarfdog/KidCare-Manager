<?php

namespace App\Entity;

use App\Repository\CourseExternalPriceRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Prix public d'un produit, lu dans Open Prices (releves de contributeurs) pour le code-barres du
 * produit et un magasin connu par son identifiant OpenStreetMap. Copie locale, rafraichie a la demande:
 * ce n'est pas un prix releve sur un ticket de l'utilisateur, et il est toujours affiche comme tel.
 */
#[ORM\Entity(repositoryClass: CourseExternalPriceRepository::class)]
#[ORM\Index(columns: ['user_id', 'product_id'], name: 'IDX_COURSE_EXT_PRICE_USER_PRODUCT')]
#[ORM\UniqueConstraint(name: 'UNIQ_COURSE_EXT_PRICE_SOURCE', columns: ['user_id', 'source', 'source_id'])]
class CourseExternalPrice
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

    public const SOURCE_OPEN_PRICES = 'open_prices';

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?CourseProduct $product = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?CourseStore $store = null;

    #[ORM\Column(length: 20)]
    private string $source = self::SOURCE_OPEN_PRICES;

    /** Identifiant du releve chez la source, pour ne pas l'enregistrer deux fois. */
    #[ORM\Column(length: 40)]
    private string $sourceId = '';

    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 4)]
    private string $price = '0.0000';

    #[ORM\Column(length: 3, options: ['default' => 'EUR'])]
    private string $currency = 'EUR';

    /** Vrai quand le releve porte sur un prix en promotion. */
    #[ORM\Column(options: ['default' => false])]
    private bool $discounted = false;

    #[ORM\Column(type: Types::DATE_MUTABLE)]
    private \DateTimeInterface $observedOn;

    /** Nom du lieu chez la source, quand le magasin n'est pas un magasin de l'utilisateur. */
    #[ORM\Column(length: 160, nullable: true)]
    private ?string $placeName = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $fetchedAt;

    public function __construct()
    {
        $this->publicId = UlidGenerator::generate();
        $this->observedOn = new \DateTime('today');
        $this->fetchedAt = new \DateTime();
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

    public function getSource(): string
    {
        return $this->source;
    }

    public function setSource(string $source): static
    {
        $this->source = $source;

        return $this;
    }

    public function getSourceId(): string
    {
        return $this->sourceId;
    }

    public function setSourceId(string $sourceId): static
    {
        $this->sourceId = mb_substr($sourceId, 0, 40);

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

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function setCurrency(string $currency): static
    {
        $this->currency = strtoupper(substr($currency, 0, 3));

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

    public function getObservedOn(): \DateTimeInterface
    {
        return $this->observedOn;
    }

    public function setObservedOn(\DateTimeInterface $observedOn): static
    {
        $this->observedOn = $observedOn;

        return $this;
    }

    public function getPlaceName(): ?string
    {
        return $this->placeName;
    }

    public function setPlaceName(?string $placeName): static
    {
        $this->placeName = $placeName !== null ? mb_substr($placeName, 0, 160) : null;

        return $this;
    }

    public function getFetchedAt(): \DateTimeInterface
    {
        return $this->fetchedAt;
    }

    public function touch(): static
    {
        $this->fetchedAt = new \DateTime();

        return $this;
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
