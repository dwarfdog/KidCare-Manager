<?php

namespace App\Entity;

use App\Repository\CourseProductRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: CourseProductRepository::class)]
#[ORM\Index(columns: ['user_id', 'archived_at'], name: 'IDX_COURSE_PRODUCT_USER_ARCHIVE')]
#[ORM\Index(columns: ['user_id', 'category_id'], name: 'IDX_COURSE_PRODUCT_USER_CATEGORY')]
class CourseProduct
{
    /** Origine d'un code-barres: pose ou confirme par l'utilisateur, ou trouve par la recherche de Claude. */
    public const BARCODE_SOURCE_USER = 'user';
    public const BARCODE_SOURCE_AI = 'ai';

    public const UNIT_PIECE = 'piece';
    public const UNIT_KG = 'kg';
    public const UNIT_G = 'g';
    public const UNIT_L = 'l';
    public const UNIT_ML = 'ml';

    public const UNITS = [self::UNIT_PIECE, self::UNIT_KG, self::UNIT_G, self::UNIT_L, self::UNIT_ML];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 26, unique: true)]
    private string $publicId;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $user = null;

    #[ORM\Column(length: 2048)]
    private string $encryptedName = '';

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?CourseCategory $category = null;

    #[ORM\Column(length: 12)]
    private string $defaultUnit = self::UNIT_PIECE;

    /** Contenance d'une piece (250 pour un paquet de 250 g), dans l'unite $contentUnit. */
    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 3, nullable: true)]
    private ?string $packageQuantity = null;

    /** Unite de la contenance (g, kg, ml, l, piece pour un lot de n pieces). */
    #[ORM\Column(length: 12, nullable: true)]
    private ?string $contentUnit = null;

    /**
     * Unite de comparaison des prix de cet article tant qu'il n'a pas de nom usuel (piece, kg ou l; null =
     * automatique). Des qu'il rejoint un nom usuel, elle passe a ce nom (voir setGroup()).
     */
    #[ORM\Column(length: 10, nullable: true)]
    private ?string $compareUnit = null;

    /** Code-barres (EAN) du produit, lu sur un ticket ou saisi. */
    #[ORM\Column(length: 14, nullable: true)]
    private ?string $barcode = null;

    /** Qui a pose le code-barres: BARCODE_SOURCE_USER, BARCODE_SOURCE_AI, ou null quand on ne sait pas. */
    #[ORM\Column(length: 8, nullable: true)]
    private ?string $barcodeSource = null;

    /** Nom du produit en allemand (saisi, ou lu dans Open Food Facts). */
    #[ORM\Column(length: 2048, nullable: true)]
    private ?string $encryptedGermanName = null;

    /** Derniere interrogation d'Open Food Facts pour ce code-barres. */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $offCheckedAt = null;

    /** Nom usuel sous lequel ce produit est regroupe avec ses equivalents; null tant qu'il n'a pas ete recherche. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'product_group_id', nullable: true, onDelete: 'SET NULL')]
    private ?CourseProductGroup $group = null;

    /** Marque du produit, trouvee par la recherche ou saisie. */
    #[ORM\Column(length: 1024, nullable: true)]
    private ?string $encryptedBrand = null;

    /** Adresse de la photo du produit chez Open Food Facts (affichee a distance, jamais copiee). */
    #[ORM\Column(length: 500, nullable: true)]
    private ?string $imageUrl = null;

    /** Vrai quand la categorie a ete choisie par l'utilisateur lui-meme: la recherche ne la remplace pas. */
    #[ORM\Column(options: ['default' => false])]
    private bool $categoryByUser = false;

    /** Derniere recherche du produit par Claude; null tant qu'elle n'a pas eu lieu. */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $researchedAt = null;

    /** D'ou vient ce que la recherche a trouve: open_food_facts, web ou knowledge (connaissances du modele). */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $researchSource = null;

    /** Assurance de la recherche: high, medium ou low. */
    #[ORM\Column(length: 8, nullable: true)]
    private ?string $researchConfidence = null;

    /** Page qui a servi a identifier le produit, quand il y en a une. */
    #[ORM\Column(length: 500, nullable: true)]
    private ?string $researchUrl = null;

    /** Sous-categorie dans la famille du produit: elle range le catalogue, sans effet sur la Banque. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?CourseSubcategory $subcategory = null;

    /** Nombre d'unites comptees dans un paquet (6 oeufs, 30 lavages, 44 couches), quand le produit se compare a l'unite. */
    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 3, nullable: true)]
    private ?string $unitCount = null;

    /** Photo envoyee par l'utilisateur (identifiant public d'une App\Entity\CoursePicture): elle passe devant $imageUrl. */
    #[ORM\Column(length: 26, nullable: true)]
    private ?string $pictureRef = null;

    /**
     * Contenance et nombre d'unites proposes par Claude sans certitude: ils ne servent a aucun calcul tant
     * que l'utilisateur ne les a pas confirmes (page "Articles a completer", ou ils sont pre-remplis).
     */
    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 3, nullable: true)]
    private ?string $proposedQuantity = null;

    #[ORM\Column(length: 12, nullable: true)]
    private ?string $proposedUnit = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 3, nullable: true)]
    private ?string $proposedCount = null;

    /** Origine de la contenance quand elle ne vient pas d'un ticket: "claude" (deduite) ou "user" (saisie). */
    #[ORM\Column(length: 10, nullable: true)]
    private ?string $contentSource = null;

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

    public function getEncryptedName(): string
    {
        return $this->encryptedName;
    }

    public function setEncryptedName(string $encryptedName): static
    {
        $this->encryptedName = $encryptedName;

        return $this;
    }

    public function getCategory(): ?CourseCategory
    {
        return $this->category;
    }

    /** Vrai tant que le produit n'est pas classe: sans famille, ou dans la famille « Autres ». */
    public function isUnclassified(): bool
    {
        return $this->category === null || $this->category->isCatchAll();
    }

    public function setCategory(?CourseCategory $category): static
    {
        $this->category = $category;

        return $this;
    }

    public function getDefaultUnit(): string
    {
        return $this->defaultUnit;
    }

    public function setDefaultUnit(string $defaultUnit): static
    {
        $this->defaultUnit = in_array($defaultUnit, self::UNITS, true) ? $defaultUnit : self::UNIT_PIECE;

        return $this;
    }

    public function getPackageQuantity(): ?float
    {
        return $this->packageQuantity !== null ? (float) $this->packageQuantity : null;
    }

    public function setPackageQuantity(float|string|null $packageQuantity): static
    {
        $this->packageQuantity = $packageQuantity !== null && $packageQuantity !== ''
            ? number_format((float) $packageQuantity, 3, '.', '')
            : null;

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

    public function getContentUnit(): ?string
    {
        return $this->contentUnit;
    }

    public function setContentUnit(?string $contentUnit): static
    {
        $this->contentUnit = $contentUnit !== null && in_array($contentUnit, self::UNITS, true) ? $contentUnit : null;

        return $this;
    }

    public function getBarcode(): ?string
    {
        return $this->barcode;
    }

    public function setBarcode(?string $barcode): static
    {
        $barcode = $barcode !== null ? preg_replace('/\D/', '', $barcode) : null;
        // Un numero trop long n'est pas un code-barres: il n'est pas garde, plutot que coupe en un code faux.
        $this->barcode = $barcode !== null && strlen($barcode) >= 8 && strlen($barcode) <= 14 ? $barcode : null;

        return $this;
    }

    public function getEncryptedGermanName(): ?string
    {
        return $this->encryptedGermanName;
    }

    public function setEncryptedGermanName(?string $encryptedGermanName): static
    {
        $this->encryptedGermanName = $encryptedGermanName;

        return $this;
    }

    public function getOffCheckedAt(): ?\DateTimeInterface
    {
        return $this->offCheckedAt;
    }

    public function setOffCheckedAt(?\DateTimeInterface $offCheckedAt): static
    {
        $this->offCheckedAt = $offCheckedAt;

        return $this;
    }

    public function getGroup(): ?CourseProductGroup
    {
        return $this->group;
    }

    public function setGroup(?CourseProductGroup $group): static
    {
        $this->group = $group;
        // L'unite de comparaison gardee sur l'article passe a son nom usuel. Le choix de l'utilisateur passe
        // avant celui de Claude; si les deux sont de l'utilisateur, celui du nom usuel reste.
        if ($group !== null && $this->compareUnit !== null) {
            if (!$group->isCompareByUser()) {
                $group->setCompare($this->compareUnit, '')->setCompareByUser(true);
            }
            $this->compareUnit = null;
        }

        return $this;
    }

    public function getCompareUnit(): ?string
    {
        return $this->compareUnit;
    }

    public function setCompareUnit(?string $compareUnit): static
    {
        $this->compareUnit = in_array($compareUnit, [self::UNIT_PIECE, self::UNIT_KG, self::UNIT_L], true) ? $compareUnit : null;

        return $this;
    }

    public function getEncryptedBrand(): ?string
    {
        return $this->encryptedBrand;
    }

    public function setEncryptedBrand(?string $encryptedBrand): static
    {
        $this->encryptedBrand = $encryptedBrand;

        return $this;
    }

    public function getImageUrl(): ?string
    {
        return $this->imageUrl;
    }

    public function setImageUrl(?string $imageUrl): static
    {
        $this->imageUrl = $imageUrl !== null && $imageUrl !== '' ? mb_substr($imageUrl, 0, 500) : null;

        return $this;
    }

    public function isCategoryByUser(): bool
    {
        return $this->categoryByUser;
    }

    public function setCategoryByUser(bool $categoryByUser): static
    {
        $this->categoryByUser = $categoryByUser;

        return $this;
    }

    public function getResearchedAt(): ?\DateTimeInterface
    {
        return $this->researchedAt;
    }

    public function getResearchSource(): ?string
    {
        return $this->researchSource;
    }

    public function getResearchConfidence(): ?string
    {
        return $this->researchConfidence;
    }

    public function getResearchUrl(): ?string
    {
        return $this->researchUrl;
    }

    /** Note le resultat d'une recherche (ou son echec, avec une source vide). */
    public function markResearched(?string $source, ?string $confidence, ?string $url): static
    {
        $this->researchedAt = new \DateTime();
        $this->researchSource = $source;
        $this->researchConfidence = $confidence;
        $this->researchUrl = $url !== null && $url !== '' ? mb_substr($url, 0, 500) : null;

        return $this;
    }

    public function getSubcategory(): ?CourseSubcategory
    {
        return $this->subcategory;
    }

    public function setSubcategory(?CourseSubcategory $subcategory): static
    {
        $this->subcategory = $subcategory;

        return $this;
    }

    public function getUnitCount(): ?float
    {
        return $this->unitCount !== null ? (float) $this->unitCount : null;
    }

    public function setUnitCount(float|string|null $unitCount): static
    {
        $this->unitCount = $unitCount !== null && $unitCount !== '' && (float) $unitCount > 0 ? number_format((float) $unitCount, 3, '.', '') : null;

        return $this;
    }

    public function getPictureRef(): ?string
    {
        return $this->pictureRef;
    }

    public function setPictureRef(?string $pictureRef): static
    {
        $this->pictureRef = $pictureRef;

        return $this;
    }

    public function getContentSource(): ?string
    {
        return $this->contentSource;
    }

    public function setContentSource(?string $contentSource): static
    {
        $this->contentSource = $contentSource;

        return $this;
    }

    /** @return array{quantity: float, unit: string}|null */
    public function getProposedContent(): ?array
    {
        return $this->proposedQuantity !== null && $this->proposedUnit !== null && (float) $this->proposedQuantity > 0
            ? ['quantity' => (float) $this->proposedQuantity, 'unit' => $this->proposedUnit]
            : null;
    }

    public function getProposedCount(): ?float
    {
        return $this->proposedCount !== null ? (float) $this->proposedCount : null;
    }

    public function proposeContent(?float $quantity, ?string $unit): static
    {
        $known = $quantity !== null && $quantity > 0 && in_array($unit, [self::UNIT_G, self::UNIT_KG, self::UNIT_ML, self::UNIT_L], true);
        $this->proposedQuantity = $known ? number_format((float) $quantity, 3, '.', '') : null;
        $this->proposedUnit = $known ? $unit : null;

        return $this;
    }

    public function proposeCount(?float $count): static
    {
        $this->proposedCount = $count !== null && $count > 0 ? number_format($count, 3, '.', '') : null;

        return $this;
    }

    public function getBarcodeSource(): ?string
    {
        return $this->barcode !== null ? $this->barcodeSource : null;
    }

    public function setBarcodeSource(?string $barcodeSource): static
    {
        $this->barcodeSource = in_array($barcodeSource, [self::BARCODE_SOURCE_USER, self::BARCODE_SOURCE_AI], true) ? $barcodeSource : null;

        return $this;
    }
}
