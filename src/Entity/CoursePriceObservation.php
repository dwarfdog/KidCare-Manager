<?php

namespace App\Entity;

use App\Repository\CoursePriceObservationRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Un prix observe: une ligne par prix, quelle que soit sa source. C'est le seul releve des prix du module Courses: le
 * catalogue, la liste de courses, les courbes et la fiche d'un produit le lisent tous par
 * App\Service\Course\CoursePriceBook, donc affichent le meme prix.
 *
 * Sources:
 *  - « ticket »: une ligne d'un ticket confirme. Ecrite et tenue a jour toute seule a chaque changement
 *    du ticket (App\EventListener\CoursePriceObservationListener), jamais a la main;
 *  - « offer »: une offre saisie (App\Entity\CourseOffer), tenue a jour de la meme facon;
 *  - « shelf »: un prix vu en rayon et saisi par l'utilisateur (App\Service\Course\CourseShelfPrices), sans achat;
 *  - « public »: un prix releve par d'autres (Open Prices), garde en copie locale;
 *  - « web »: un prix du jour trouve sur le site d'une enseigne et accepte par l'utilisateur; « web_wait », en
 *    attente de sa reponse, « web_no », refuse, et « web_none », cherche sans etre trouve, ne comptent jamais
 *    (App\Service\Course\CourseDayPriceResult).
 *
 * La ligne garde ce qui a ete observe (prix, unite, date, magasin, libelle, contenance quand la source la donne). Le
 * prix au kilo ou au litre n'est pas garde: il se calcule a la lecture, avec la contenance de l'observation ou, a
 * defaut, celle de la fiche produit. Corriger la contenance d'une fiche corrige donc aussitot tous ses prix, sans rien
 * recalculer en base.
 */
#[ORM\Entity(repositoryClass: CoursePriceObservationRepository::class)]
#[ORM\Index(columns: ['user_id', 'source'], name: 'IDX_COURSE_PRICE_OBS_USER_SOURCE')]
#[ORM\Index(columns: ['user_id', 'product_id'], name: 'IDX_COURSE_PRICE_OBS_USER_PRODUCT')]
#[ORM\Index(columns: ['user_id', 'origin', 'origin_ref'], name: 'IDX_COURSE_PRICE_OBS_ORIGIN')]
class CoursePriceObservation
{
    public const SOURCE_TICKET = 'ticket';
    public const SOURCE_OFFER = 'offer';
    public const SOURCE_PUBLIC = 'public';
    public const SOURCE_WEB = 'web';
    public const SOURCE_WEB_WAITING = 'web_wait';
    public const SOURCE_WEB_REFUSED = 'web_no';
    public const SOURCE_WEB_NONE = 'web_none';
    /** Prix vu en rayon, saisi par l'utilisateur: compte comme le prix d'un ticket, sans etre un achat. */
    public const SOURCE_SHELF = 'shelf';

    public const ORIGIN_OPEN_PRICES = 'open_prices';
    public const ORIGIN_DAY_PRICES = 'day_prices';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $user = null;

    /** L'article dont c'est le prix. Vide seulement pour un prix du web qui porte sur un nom usuel. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?CourseProduct $product = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'product_group_id', nullable: true, onDelete: 'CASCADE')]
    private ?CourseProductGroup $group = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?CourseStore $store = null;

    #[ORM\Column(length: 12)]
    private string $source = self::SOURCE_TICKET;

    /** Ticket et ligne d'ou vient un prix « ticket ». */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?CourseReceipt $receipt = null;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?CourseReceiptLine $receiptLine = null;

    /** Offre d'ou vient un prix « offer ». */
    #[ORM\OneToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?CourseOffer $offer = null;

    /** Service d'ou vient un prix « public », et son identifiant la-bas (pour ne pas le copier deux fois). */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $origin = null;

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $originRef = null;

    #[ORM\Column(type: Types::DATE_MUTABLE)]
    private \DateTimeInterface $observedOn;

    /** Dernier jour ou le prix vaut encore (fin d'une offre saisie). */
    #[ORM\Column(type: Types::DATE_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $validUntil = null;

    /** Unite dans laquelle l'article est vendu: piece, kg, l... */
    #[ORM\Column(length: 12)]
    private string $unit = CourseProduct::UNIT_PIECE;

    /** Prix normal pour une unite de vente (avant remise). */
    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 4)]
    private string $unitPrice = '0.0000';

    /** Prix reellement paye pour une unite de vente (ticket: remise deduite). */
    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 4, nullable: true)]
    private ?string $paidUnitPrice = null;

    /** Prix remise (ticket: une remise sur la ligne; web et public: prix donne comme une promotion). */
    #[ORM\Column(options: ['default' => false])]
    private bool $discounted = false;

    /** Ticket: quantite achetee, montant de la ligne et montant paye. */
    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 3, nullable: true)]
    private ?string $quantity = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 12, scale: 2, nullable: true)]
    private ?string $totalAmount = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 12, scale: 2, nullable: true)]
    private ?string $paidAmount = null;

    /** Contenance donnee par la source elle-meme (page du web). Celle d'un ticket se lit dans son libelle. */
    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 3, nullable: true)]
    private ?string $contentQuantity = null;

    #[ORM\Column(length: 12, nullable: true)]
    private ?string $contentUnit = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 3, nullable: true)]
    private ?string $unitCount = null;

    /**
     * Libelle du ticket, chiffre comme sur la ligne du ticket; pour un prix du web, la remarque de Claude sur ce prix
     * (chiffree aussi).
     */
    #[ORM\Column(length: 2048, nullable: true)]
    private ?string $encryptedLabel = null;

    /** Nom de l'article tel que la source publique le donne (page du web). */
    #[ORM\Column(name: 'encrypted_source_label', type: 'encrypted_text', length: 2048, nullable: true)]
    private ?string $sourceLabel = null;

    /** Lieu du releve public, quand ce n'est pas un de ses magasins. */
    #[ORM\Column(name: 'encrypted_place_name', type: 'encrypted_text', length: 2048, nullable: true)]
    private ?string $placeName = null;

    #[ORM\Column(name: 'encrypted_source_url', type: 'encrypted_text', length: 2048, nullable: true)]
    private ?string $sourceUrl = null;

    #[ORM\Column(length: 8, nullable: true)]
    private ?string $confidence = null;

    #[ORM\Column(length: 3, options: ['default' => 'EUR'])]
    private string $currency = 'EUR';

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $recordedAt;

    public function __construct()
    {
        $this->observedOn = new \DateTime('today');
        $this->recordedAt = new \DateTime();
    }

    public function getId(): ?int
    {
        return $this->id;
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

    public function getProduct(): ?CourseProduct
    {
        return $this->product;
    }

    public function setProduct(?CourseProduct $product): static
    {
        $this->product = $product;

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

    public function getOrigin(): ?string
    {
        return $this->origin;
    }

    public function getOriginRef(): ?string
    {
        return $this->originRef;
    }

    public function setOrigin(?string $origin, ?string $originRef): static
    {
        $this->origin = $origin;
        $this->originRef = $originRef;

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

    public function getValidUntil(): ?\DateTimeInterface
    {
        return $this->validUntil;
    }

    public function setValidUntil(?\DateTimeInterface $validUntil): static
    {
        $this->validUntil = $validUntil;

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

    public function getUnitPrice(): float
    {
        return (float) $this->unitPrice;
    }

    public function setUnitPrice(float|string $unitPrice): static
    {
        $this->unitPrice = number_format((float) $unitPrice, 4, '.', '');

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

    /** @return array{quantity: float, unit: string}|null */
    public function getContent(): ?array
    {
        return $this->contentQuantity !== null && $this->contentUnit !== null && (float) $this->contentQuantity > 0
            ? ['quantity' => (float) $this->contentQuantity, 'unit' => $this->contentUnit]
            : null;
    }

    public function setContent(?float $quantity, ?string $unit): static
    {
        $known = $quantity !== null && $quantity > 0 && $unit !== null && $unit !== '';
        $this->contentQuantity = $known ? number_format($quantity, 3, '.', '') : null;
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

    public function getSourceLabel(): ?string
    {
        return $this->sourceLabel;
    }

    public function setSourceLabel(?string $sourceLabel): static
    {
        $this->sourceLabel = $sourceLabel !== null ? mb_substr($sourceLabel, 0, 255) : null;

        return $this;
    }

    /**
     * Remarque de Claude sur un prix du web (chiffree); un prix de ticket y garde son libelle, ecrit par
     * CoursePriceObservationWriter.
     */
    public function getEncryptedNote(): ?string
    {
        return $this->origin === self::ORIGIN_DAY_PRICES ? $this->encryptedLabel : null;
    }

    public function setEncryptedNote(string $encryptedNote): static
    {
        $this->encryptedLabel = $encryptedNote;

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

    public function getSourceUrl(): ?string
    {
        return $this->sourceUrl;
    }

    public function setSourceUrl(?string $sourceUrl): static
    {
        $this->sourceUrl = $sourceUrl !== null ? mb_substr($sourceUrl, 0, 500) : null;

        return $this;
    }

    public function getConfidence(): ?string
    {
        return $this->confidence;
    }

    public function setConfidence(?string $confidence): static
    {
        $this->confidence = $confidence;

        return $this;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function setCurrency(string $currency): static
    {
        $this->currency = $currency;

        return $this;
    }

    public function getRecordedAt(): \DateTimeInterface
    {
        return $this->recordedAt;
    }

    /** Un prix note sans reseau et recu plus tard: l'heure ou il a ete vu, pas celle de son arrivee. */
    public function setRecordedAt(\DateTimeInterface $recordedAt): static
    {
        $this->recordedAt = \DateTime::createFromInterface($recordedAt);

        return $this;
    }

    /** Le meme prix vient d'etre relu a la source. */
    public function touch(): static
    {
        $this->recordedAt = new \DateTime();

        return $this;
    }
}
