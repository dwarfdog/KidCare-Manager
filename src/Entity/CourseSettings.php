<?php

namespace App\Entity;

use App\Repository\CourseSettingsRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Reglages de la partie Courses d'un utilisateur: lecture par Claude (modele, lecture automatique), budget Claude du
 * compte (palier choisi, palier paye, garde-fou de l'administrateur), communes autour desquelles chercher des magasins,
 * age au-dela duquel un prix releve est signale comme ancien.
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

    /** Modele d'un nouveau compte, pour la lecture des tickets et la recherche des articles. */
    public const DEFAULT_AI_MODEL = 'claude-opus-5-6';
    /**
     * Valeur par defaut des deux colonnes dans la base. Jamais servie (Doctrine ecrit toujours le modele): la changer
     * imposerait de reconstruire la table sans effet utile.
     */
    private const COLUMN_DEFAULT_MODEL = 'claude-opus-5-5';

    /** Paliers de budget proposes a un compte, en dollars par mois. */
    public const AI_PLANS = [5, 10, 15];
    public const DEFAULT_ADMIN_CAP = 100;

    /** Modeles proposes dans les reglages. */
    public const AI_MODELS = [
        'claude-opus-5-6' => 'Claude Opus 5.6',
        'claude-sonnet-5-6' => 'Claude Sonnet 5.6',
        'claude-opus-5-5' => 'Claude Opus 5.5',
        'claude-sonnet-5-5' => 'Claude Sonnet 5.5',
        'claude-haiku-5-5' => 'Claude Haiku 5.5',
        'claude-fable-5-2' => 'Claude Fable 5.2',
        'claude-fable-5-1' => 'Claude Fable 5.1',
    ];

    /** Relire avec Claude, sans demander, un ticket dont les lignes ne tombent pas juste avec le total. */
    #[ORM\Column(options: ['default' => true])]
    private bool $aiAutoEnabled = true;

    #[ORM\Column(length: 40, options: ['default' => self::COLUMN_DEFAULT_MODEL])]
    private string $aiModel = self::DEFAULT_AI_MODEL;

    /**
     * Communes autour desquelles chercher des magasins.
     *
     * @var list<array{label:string, lat:float, lon:float}>
     */
    #[ORM\Column(name: 'encrypted_search_places', type: 'encrypted_json', nullable: true)]
    private array $searchPlaces = [];

    #[ORM\Column(options: ['default' => 10])]
    private int $searchRadiusKm = 10;

    /** Au-dela de ce nombre de jours, un prix releve est signale comme ancien. */
    #[ORM\Column(options: ['default' => 180])]
    private int $priceMaxAgeDays = 180;

    /**
     * Confirmer sans relecture un ticket sur: ses lignes tombent juste avec le total lu et chaque paiement par carte
     * retrouve une seule operation de la Banque.
     */
    #[ORM\Column(options: ['default' => true])]
    private bool $autoConfirmSure = true;

    /**
     * Rechercher avec Claude, sans demander, chaque produit cree par un ticket (nom usuel, categorie, marque, photo).
     */
    #[ORM\Column(options: ['default' => false])]
    private bool $productResearchAuto = false;

    /** Modele utilise pour la recherche des produits. */
    #[ORM\Column(length: 40, options: ['default' => self::COLUMN_DEFAULT_MODEL])]
    private string $productAiModel = self::DEFAULT_AI_MODEL;

    /** Parcours de courses: nombre de magasins au plus (1 a 3). */
    #[ORM\Column(options: ['default' => 2])]
    private int $routeMaxStores = 2;

    /** Parcours de courses: gain, en centimes, a partir duquel un magasin de plus est conseille. */
    #[ORM\Column(options: ['default' => 300])]
    private int $routeMinGainCents = 300;

    /** Mode avance: montrer la recherche payante des prix du jour par Claude sur l'ecran de liste. */
    #[ORM\Column(options: ['default' => false])]
    private bool $dayPricesEnabled = false;

    /** Palier de budget choisi par l'utilisateur, en dollars par mois (voir AI_PLANS); null: aucun. */
    #[ORM\Column(nullable: true)]
    private ?int $aiPlanChosen = null;

    /** Palier marque paye par un administrateur: c'est lui qui donne le budget du mois. null: aucun. */
    #[ORM\Column(nullable: true)]
    private ?int $aiPlanPaid = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $aiPlanPaidAt = null;

    /** Garde-fou d'un compte administrateur, en dollars par mois: ce compte n'a pas de palier a payer. */
    #[ORM\Column(options: ['default' => self::DEFAULT_ADMIN_CAP])]
    private int $aiAdminCap = self::DEFAULT_ADMIN_CAP;

    /** Categorie de la Banque prise par defaut par les Courses (voir CourseBankFallback). null: non definie. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?BankCategory $fallbackBankCategory = null;

    public function __construct()
    {
        $this->publicId = UlidGenerator::generate();
    }

    public function getRouteMaxStores(): int
    {
        return $this->routeMaxStores;
    }

    public function setRouteMaxStores(int $routeMaxStores): static
    {
        $this->routeMaxStores = max(1, min(3, $routeMaxStores));

        return $this;
    }

    /** Gain minimal en euros. */
    public function getRouteMinGain(): float
    {
        return $this->routeMinGainCents / 100;
    }

    public function setRouteMinGain(float $euros): static
    {
        $this->routeMinGainCents = (int) round(max(0.0, min(999.0, $euros)) * 100);

        return $this;
    }

    public function isDayPricesEnabled(): bool
    {
        return $this->dayPricesEnabled;
    }

    public function setDayPricesEnabled(bool $dayPricesEnabled): static
    {
        $this->dayPricesEnabled = $dayPricesEnabled;

        return $this;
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

    public function getFallbackBankCategory(): ?BankCategory
    {
        return $this->fallbackBankCategory;
    }

    public function setFallbackBankCategory(?BankCategory $fallbackBankCategory): static
    {
        $this->fallbackBankCategory = $fallbackBankCategory;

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

    public function getAiPlanChosen(): ?int
    {
        return $this->aiPlanChosen;
    }

    /** Un montant hors des paliers proposes est ignore. */
    public function setAiPlanChosen(?int $aiPlanChosen): static
    {
        $this->aiPlanChosen = in_array($aiPlanChosen, self::AI_PLANS, true) ? $aiPlanChosen : null;

        return $this;
    }

    public function getAiPlanPaid(): ?int
    {
        return $this->aiPlanPaid;
    }

    public function getAiPlanPaidAt(): ?\DateTimeInterface
    {
        return $this->aiPlanPaidAt;
    }

    /**
     * Active un palier, ou le retire avec null. Le palier
     * reste actif tous les mois jusqu'a son retrait.
     */
    public function setAiPlanPaid(?int $aiPlanPaid): static
    {
        $this->aiPlanPaid = in_array($aiPlanPaid, self::AI_PLANS, true) ? $aiPlanPaid : null;
        $this->aiPlanPaidAt = $this->aiPlanPaid !== null ? new \DateTime() : null;

        return $this;
    }

    /** Vrai quand l'utilisateur a choisi un palier qui n'est pas (encore) celui marque paye. */
    public function isAiPlanAwaitingPayment(): bool
    {
        return $this->aiPlanChosen !== null && $this->aiPlanChosen !== $this->aiPlanPaid;
    }

    public function getAiAdminCap(): int
    {
        return $this->aiAdminCap;
    }

    public function setAiAdminCap(int $aiAdminCap): static
    {
        $this->aiAdminCap = max(0, min(100000, $aiAdminCap));

        return $this;
    }
}
