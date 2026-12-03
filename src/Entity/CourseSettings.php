<?php

namespace App\Entity;

use App\Repository\CourseSettingsRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Reglages de la partie Courses d'un utilisateur: lecture par Claude (modele, lecture automatique,
 * plafond mensuel), communes autour desquelles chercher des magasins, age au-dela duquel un prix
 * releve est signale comme ancien.
 */
#[ORM\Entity(repositoryClass: CourseSettingsRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_COURSE_SETTINGS_USER', columns: ['user_id'])]
class CourseSettings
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

    public const DEFAULT_AI_MODEL = 'claude-opus-5-5';

    /** Modeles proposes dans les reglages, du plus capable au moins cher. */
    public const AI_MODELS = [
        'claude-opus-5-5' => 'Claude Opus 5.5',
        'claude-sonnet-5-5' => 'Claude Sonnet 5.5',
        'claude-haiku-5-5' => 'Claude Haiku 5.5',
    ];

    /** Relire avec Claude, sans demander, un ticket dont les lignes ne tombent pas juste avec le total. */
    #[ORM\Column(options: ['default' => true])]
    private bool $aiAutoEnabled = true;

    #[ORM\Column(length: 40, options: ['default' => self::DEFAULT_AI_MODEL])]
    private string $aiModel = self::DEFAULT_AI_MODEL;

    /** Nombre de lectures automatiques par Claude autorisees par mois civil. */
    #[ORM\Column(options: ['default' => 50])]
    private int $aiMonthlyCap = 50;

    /**
     * Communes autour desquelles chercher des magasins.
     *
     * @var list<array{label:string, lat:float, lon:float}>
     */
    #[ORM\Column(type: Types::JSON, options: ['default' => '[]'])]
    private array $searchPlaces = [];

    #[ORM\Column(options: ['default' => 10])]
    private int $searchRadiusKm = 10;

    /** Au-dela de ce nombre de jours, un prix releve est signale comme ancien. */
    #[ORM\Column(options: ['default' => 180])]
    private int $priceMaxAgeDays = 180;

    /**
     * Confirmer sans relecture un ticket sûr: ses lignes tombent juste avec le total lu et chaque
     * paiement par carte retrouve une seule operation de la Banque.
     */
    #[ORM\Column(options: ['default' => true])]
    private bool $autoConfirmSure = true;

    /** Rechercher avec Claude, sans demander, chaque produit cree par un ticket (nom usuel, categorie, marque, photo). */
    #[ORM\Column(options: ['default' => false])]
    private bool $productResearchAuto = false;

    /** Modele utilise pour la recherche des produits. */
    #[ORM\Column(length: 40, options: ['default' => self::DEFAULT_AI_MODEL])]
    private string $productAiModel = self::DEFAULT_AI_MODEL;

    /** Nombre de produits recherches automatiquement par mois civil, au plus. 0: jamais sans le demander. */
    #[ORM\Column(options: ['default' => 0])]
    private int $productResearchMonthlyCap = 0;

    public function __construct()
    {
        $this->publicId = UlidGenerator::generate();
    }

    public function isProductResearchAuto(): bool
    {
        return $this->productResearchAuto;
    }

    public function setProductResearchAuto(bool $productResearchAuto): static
    {
        $this->productResearchAuto = $productResearchAuto;

        return $this;
    }

    public function getProductAiModel(): string
    {
        return $this->productAiModel;
    }

    public function setProductAiModel(string $productAiModel): static
    {
        $this->productAiModel = isset(self::AI_MODELS[$productAiModel]) ? $productAiModel : self::DEFAULT_AI_MODEL;

        return $this;
    }

    public function getProductResearchMonthlyCap(): int
    {
        return $this->productResearchMonthlyCap;
    }

    public function setProductResearchMonthlyCap(int $productResearchMonthlyCap): static
    {
        $this->productResearchMonthlyCap = max(0, min(100000, $productResearchMonthlyCap));

        return $this;
    }

    public function isAutoConfirmSure(): bool
    {
        return $this->autoConfirmSure;
    }

    public function setAutoConfirmSure(bool $autoConfirmSure): static
    {
        $this->autoConfirmSure = $autoConfirmSure;

        return $this;
    }

    public function isAiAutoEnabled(): bool
    {
        return $this->aiAutoEnabled;
    }

    public function setAiAutoEnabled(bool $aiAutoEnabled): static
    {
        $this->aiAutoEnabled = $aiAutoEnabled;

        return $this;
    }

    public function getAiModel(): string
    {
        return $this->aiModel;
    }

    public function setAiModel(string $aiModel): static
    {
        $this->aiModel = isset(self::AI_MODELS[$aiModel]) ? $aiModel : self::DEFAULT_AI_MODEL;

        return $this;
    }

    public function getAiMonthlyCap(): int
    {
        return $this->aiMonthlyCap;
    }

    public function setAiMonthlyCap(int $aiMonthlyCap): static
    {
        $this->aiMonthlyCap = max(0, min(100000, $aiMonthlyCap));

        return $this;
    }

    /** @return list<array{label:string, lat:float, lon:float}> */
    public function getSearchPlaces(): array
    {
        return $this->searchPlaces;
    }

    /** @param list<array{label:string, lat:float, lon:float}> $searchPlaces */
    public function setSearchPlaces(array $searchPlaces): static
    {
        $this->searchPlaces = array_values($searchPlaces);

        return $this;
    }

    public function getSearchRadiusKm(): int
    {
        return $this->searchRadiusKm;
    }

    public function setSearchRadiusKm(int $searchRadiusKm): static
    {
        $this->searchRadiusKm = max(1, min(50, $searchRadiusKm));

        return $this;
    }

    public function getPriceMaxAgeDays(): int
    {
        return $this->priceMaxAgeDays;
    }

    public function setPriceMaxAgeDays(int $priceMaxAgeDays): static
    {
        $this->priceMaxAgeDays = max(7, min(3650, $priceMaxAgeDays));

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
