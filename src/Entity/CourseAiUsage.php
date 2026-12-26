<?php

namespace App\Entity;

use App\Repository\CourseAiUsageRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Un appel a Claude, pour relire un ticket ou pour rechercher des produits: sert au compteur du mois,
 * au cout estime et au budget du compte. Aucun contenu de ticket ni de produit n'est garde ici.
 */
#[ORM\Entity(repositoryClass: CourseAiUsageRepository::class)]
#[ORM\Index(columns: ['user_id', 'created_at'], name: 'IDX_COURSE_AI_USAGE_USER_DATE')]
class CourseAiUsage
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

    public const TRIGGER_AUTO = 'auto';
    public const TRIGGER_MANUAL = 'manual';

    public const STATUS_OK = 'ok';
    public const STATUS_REFUSED = 'refused';
    public const STATUS_ERROR = 'error';
    /** Somme reservee avant l'appel (CourseAiBudget): remplacee par le cout reel des que la reponse arrive. */
    public const STATUS_RESERVED = 'reserved';
    /** Claude n'a pas repondu a temps: l'appel a pu etre facture, la somme reservee reste comptee. */
    public const STATUS_UNANSWERED = 'no_reply';

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?CourseReceipt $receipt = null;

    #[ORM\Column(length: 40)]
    private string $model = '';

    #[ORM\Column(name: 'trigger_kind', length: 8)]
    private string $trigger = self::TRIGGER_AUTO;

    #[ORM\Column(length: 8)]
    private string $status = self::STATUS_OK;

    #[ORM\Column(options: ['default' => 0])]
    private int $inputTokens = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $outputTokens = 0;

    /**
     * Parmi les jetons envoyes, ceux relus dans le cache d'Anthropic et ceux qui y ont ete ecrits. Vides: non comptes
     * (demande anterieure a ces compteurs, ou restee sans reponse).
     */
    #[ORM\Column(nullable: true)]
    private ?int $cacheReadTokens = null;

    #[ORM\Column(nullable: true)]
    private ?int $cacheWriteTokens = null;

    /** Cout estime en dollars, d'apres les jetons comptes et le tarif public du modele. */
    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 4, options: ['default' => '0.0000'])]
    private string $estimatedCost = '0.0000';

    public const PURPOSE_READING = 'reading';
    public const PURPOSE_PRODUCTS = 'products';
    /** Rangement du catalogue: sous-categories, unites de comparaison, contenances, noms harmonises. */
    public const PURPOSE_TIDY = 'tidy';
    /** Prix du jour cherches sur le web pour une liste de courses. */
    public const PURPOSE_PRICES = 'prices';
    /** Lignes de ticket non reconnues: type de produit, marque, precision et contenu proposes d'apres le libelle. */
    public const PURPOSE_LINES = 'lines';

    /** Etiquette de rayon ou la lecture locale n'a trouve aucun prix, relue par Claude a la demande. */
    public const PURPOSE_LABEL = 'label';

    /** Ce pour quoi Claude a ete appele: lecture d'un ticket, ou recherche de produits. */
    #[ORM\Column(length: 10, options: ['default' => self::PURPOSE_READING])]
    private string $purpose = self::PURPOSE_READING;

    /** Recherches sur le web faites pendant l'appel (facturees a part des jetons). */
    #[ORM\Column(options: ['default' => 0])]
    private int $webSearches = 0;

    /** Nombre de produits recherches par l'appel. */
    #[ORM\Column(options: ['default' => 0])]
    private int $products = 0;

    /** Vrai quand la lecture de Claude a remplace la lecture locale. */
    #[ORM\Column(options: ['default' => false])]
    private bool $adopted = false;

    /** Demande envoyee par lot (Message Batches): resultat differe, facturee moitie prix. */
    #[ORM\Column(options: ['default' => false])]
    private bool $byBatch = false;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $createdAt;

    public function __construct()
    {
        $this->publicId = UlidGenerator::generate();
        $this->createdAt = new \DateTime();
    }

    public function getReceipt(): ?CourseReceipt
    {
        return $this->receipt;
    }

    public function setReceipt(?CourseReceipt $receipt): static
    {
        $this->receipt = $receipt;

        return $this;
    }

    public function getModel(): string
    {
        return $this->model;
    }

    public function setModel(string $model): static
    {
        $this->model = $model;

        return $this;
    }

    public function getTrigger(): string
    {
        return $this->trigger;
    }

    public function setTrigger(string $trigger): static
    {
        $this->trigger = $trigger;

        return $this;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getInputTokens(): int
    {
        return $this->inputTokens;
    }

    public function setInputTokens(int $inputTokens): static
    {
        $this->inputTokens = $inputTokens;

        return $this;
    }

    public function getOutputTokens(): int
    {
        return $this->outputTokens;
    }

    public function setOutputTokens(int $outputTokens): static
    {
        $this->outputTokens = $outputTokens;

        return $this;
    }

    public function getCacheReadTokens(): ?int
    {
        return $this->cacheReadTokens;
    }

    public function getCacheWriteTokens(): ?int
    {
        return $this->cacheWriteTokens;
    }

    public function setCacheTokens(int $read, int $write): static
    {
        $this->cacheReadTokens = $read;
        $this->cacheWriteTokens = $write;

        return $this;
    }

    public function getEstimatedCost(): float
    {
        return (float) $this->estimatedCost;
    }

    public function setEstimatedCost(float|string $estimatedCost): static
    {
        $this->estimatedCost = number_format((float) $estimatedCost, 4, '.', '');

        return $this;
    }

    public function getPurpose(): string
    {
        return $this->purpose;
    }

    public function setPurpose(string $purpose): static
    {
        $this->purpose = $purpose;

        return $this;
    }

    public function getWebSearches(): int
    {
        return $this->webSearches;
    }

    public function setWebSearches(int $webSearches): static
    {
        $this->webSearches = $webSearches;

        return $this;
    }

    public function getProducts(): int
    {
        return $this->products;
    }

    public function setProducts(int $products): static
    {
        $this->products = $products;

        return $this;
    }

    public function isAdopted(): bool
    {
        return $this->adopted;
    }

    public function setAdopted(bool $adopted): static
    {
        $this->adopted = $adopted;

        return $this;
    }

    public function isByBatch(): bool
    {
        return $this->byBatch;
    }

    public function getCreatedAt(): \DateTimeInterface
    {
        return $this->createdAt;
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
