<?php

namespace App\Entity;

use App\Repository\CourseProductRepository;
use App\Service\Course\CourseTextKey;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: CourseProductRepository::class)]
#[ORM\Index(columns: ['user_id', 'archived_at'], name: 'IDX_COURSE_PRODUCT_USER_ARCHIVE')]
#[ORM\Index(columns: ['user_id', 'category_id'], name: 'IDX_COURSE_PRODUCT_USER_CATEGORY')]
#[ORM\Index(columns: ['user_id', 'barcode_key'], name: 'IDX_COURSE_PRODUCT_USER_BARCODE')]
class CourseProduct
{
    /** Contenu propose d'apres un libelle de ticket (proposedSource). */
    public const PROPOSED_BY_TICKET = 'ticket';

    /** Origine d'un code-barres: saisi ou confirme a la main, ou trouve par la recherche de Claude. */
    public const BARCODE_SOURCE_USER = 'user';
    public const BARCODE_SOURCE_AI = 'ai';

    public const UNIT_PIECE = 'piece';
    public const UNIT_KG = 'kg';
    public const UNIT_G = 'g';
    public const UNIT_L = 'l';
    public const UNIT_ML = 'ml';

    public const UNITS = [self::UNIT_PIECE, self::UNIT_KG, self::UNIT_G, self::UNIT_L, self::UNIT_ML];

    /** Unites dans lesquelles se donne le contenu d'un paquet (le nombre d'unites se donne a part: $unitCount). */
    public const CONTENT_UNITS = [self::UNIT_G, self::UNIT_KG, self::UNIT_ML, self::UNIT_L];

    /**
     * Comparaison « à l'unité »: le prix divise par le nombre d'unites du paquet (voir
     * CourseProductGroup::COMPARE_UNIT).
     */
    public const COMPARE_UNIT = 'unit';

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

    /** Contenu net total du paquet (250 pour 250 g; 6,9 pour un pack de 6 × 1,15 l), dans l'unite $contentUnit. */
    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 3, nullable: true)]
    private ?string $packageQuantity = null;

    /** Unite du contenu: g, kg, ml ou l (CONTENT_UNITS). */
    #[ORM\Column(length: 12, nullable: true)]
    private ?string $contentUnit = null;

    /**
     * Unite de comparaison des prix de cet article tant qu'il n'a pas de type de produit (kg, l ou unit; null =
     * automatique). Des qu'il rejoint un type, elle passe a ce type (voir setGroup()).
     */
    #[ORM\Column(length: 10, nullable: true)]
    private ?string $compareUnit = null;

    /** Nom de l'unite comptee (« œuf ») d'un article sans type compare a l'unite; null = « pièce ». */
    #[ORM\Column(name: 'encrypted_compare_label', type: 'encrypted_text', length: 2048, nullable: true)]
    private ?string $compareLabel = null;

    /**
     * Vrai quand l'unite de comparaison gardee ici a ete choisie a la main; faux quand un traitement automatique
     * l'avait posee sur le type quitte.
     */
    #[ORM\Column(options: ['default' => true])]
    private bool $compareByUser = true;

    /** Ce qui distingue cet article dans son type (« râpé », « demi-sel », « extra-vieille, en bloc »), chiffre. */
    #[ORM\Column(length: 1024, nullable: true)]
    private ?string $encryptedPrecision = null;

    /**
     * Consigne rendue avec l'emballage, pour un article achete (le paquet entier); 0 = pas de consigne, null = pas
     * encore dit.
     */
    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 2, nullable: true)]
    private ?string $depositAmount = null;

    /** Vrai pour une consigne saisie manuellement (0 compris): l'article est exclu des propositions de consigne. */
    #[ORM\Column(options: ['default' => false])]
    private bool $depositByUser = false;

    /** Vrai pour une precision saisie manuellement: le rangement automatique par Claude ne la remplace pas. */
    #[ORM\Column(options: ['default' => false])]
    private bool $precisionByUser = false;

    /**
     * Vrai pour un type choisi ou retire manuellement: le rangement automatique par Claude ne deplace pas l'article.
     */
    #[ORM\Column(options: ['default' => false])]
    private bool $groupByUser = false;

    /** Code-barres (EAN) du produit, lu sur un ticket ou saisi. */
    #[ORM\Column(name: 'encrypted_barcode', type: 'encrypted_text', length: 255, nullable: true)]
    private ?string $barcode = null;

    /** Origine du code-barres: BARCODE_SOURCE_USER, BARCODE_SOURCE_AI, ou null quand elle est inconnue. */
    #[ORM\Column(length: 8, nullable: true)]
    private ?string $barcodeSource = null;

    /** Nom du produit en allemand (saisi, ou lu dans Open Food Facts). */
    #[ORM\Column(length: 2048, nullable: true)]
    private ?string $encryptedGermanName = null;

    /** Derniere interrogation d'Open Food Facts pour ce code-barres. */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $offCheckedAt = null;

    /**
     * Type de produit (« Mimolette », « Œufs ») sous lequel cet article est regroupe avec ses equivalents; null tant
     * qu'il n'en a pas.
     */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'product_group_id', nullable: true, onDelete: 'SET NULL')]
    private ?CourseProductGroup $group = null;

    /** Marque du produit, trouvee par la recherche ou saisie. */
    #[ORM\Column(length: 1024, nullable: true)]
    private ?string $encryptedBrand = null;

    /** Adresse de la photo du produit chez Open Food Facts (affichee a distance, jamais copiee). */
    #[ORM\Column(name: 'encrypted_image_url', type: 'encrypted_text', length: 2048, nullable: true)]
    private ?string $imageUrl = null;

    /** Vrai pour une categorie saisie manuellement: la recherche par Claude ne la remplace pas. */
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
    #[ORM\Column(name: 'encrypted_research_url', type: 'encrypted_text', length: 2048, nullable: true)]
    private ?string $researchUrl = null;

    /** Sous-categorie dans la famille du produit: elle range le catalogue, sans effet sur la Banque. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?CourseSubcategory $subcategory = null;

    /** Nombre d'unites dans le paquet (6 oeufs, 30 lavages, 44 couches, 6 bouteilles d'un pack). */
    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 3, nullable: true)]
    private ?string $unitCount = null;

    /**
     * Photo envoyee par l'utilisateur (identifiant public d'une App\Entity\CoursePicture): elle passe devant $imageUrl.
     */
    #[ORM\Column(length: 26, nullable: true)]
    private ?string $pictureRef = null;

    /**
     * Contenance et nombre d'unites proposes (par Claude sans certitude, ou lus dans un libelle de ticket): ils ne
     * servent a aucun calcul tant qu'ils n'ont pas ete repris a la saisie (ils sont montres a cote du champ, jamais
     * dedans).
     */
    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 3, nullable: true)]
    private ?string $proposedQuantity = null;

    #[ORM\Column(length: 12, nullable: true)]
    private ?string $proposedUnit = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 3, nullable: true)]
    private ?string $proposedCount = null;

    /** D'ou vient la proposition ci-dessus: PROPOSED_BY_TICKET (lue dans un libelle de ticket), ou null pour Claude. */
    #[ORM\Column(length: 10, nullable: true)]
    private ?string $proposedSource = null;

    /** Origine de la contenance quand elle ne vient pas d'un ticket: "claude" (deduite) ou "user" (saisie). */
    #[ORM\Column(length: 10, nullable: true)]
    private ?string $contentSource = null;

    /**
     * « Ce prix est juste » (liste « Prix à vérifier »): l'utilisateur a confirme le prix de cet article, loin de ceux
     * de son type. Un contenu ou un nombre d'unites change (contentChanged()), un autre type (setGroup()) ou un nouvel
     * achat a un prix tres different (CoursePriceOutliers::boughtSince()) rouvrent la verification.
     */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $priceCheckedAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $archivedAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $createdAt;

    /** Empreinte du code-barres (sans ses zeros de tete), pour le retrouver sans dechiffrer. */
    #[ORM\Column(name: 'barcode_key', length: 64, nullable: true)]
    private ?string $textKey = null;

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
        $before = $this->packageQuantity;
        $this->packageQuantity = $packageQuantity !== null && $packageQuantity !== ''
            ? number_format((float) $packageQuantity, 3, '.', '')
            : null;
        $this->contentChanged($before, $this->packageQuantity);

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

    /**
     * Unite du contenu: g, kg, ml ou l. L'unite « piece » (« lot de N ») n'est pas une unite de contenu: recue ici
     * juste apres setPackageQuantity(N) (lecture d'un libelle « X10 », ancienne fiche restauree, reponse de Claude),
     * elle devient le nombre d'unites du paquet quand il n'est pas connu, et le contenu reste vide.
     */
    public function setContentUnit(?string $contentUnit): static
    {
        if ($contentUnit === self::UNIT_PIECE) {
            if ($this->unitCount === null && $this->packageQuantity !== null && (float) $this->packageQuantity > 0) {
                $this->setUnitCount((float) $this->packageQuantity);
            }
            $this->packageQuantity = null;
            $this->contentUnit = null;
            $this->priceCheckedAt = null;

            return $this;
        }
        $contentUnit = $contentUnit !== null && in_array($contentUnit, self::CONTENT_UNITS, true) ? $contentUnit : null;
        if ($contentUnit !== $this->contentUnit) {
            $this->priceCheckedAt = null;
        }
        $this->contentUnit = $contentUnit;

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
        if ($group !== $this->group) {
            // Changement de type: le prix confirme est a verifier de nouveau.
            $this->priceCheckedAt = null;
        }
        $this->group = $group;
        // L'unite de comparaison gardee sur l'article passe a son type, avec son origine. Une unite choisie a la main
        // passe avant celle d'un traitement automatique; a origine egale, celle du type reste.
        if ($group !== null && $this->compareUnit !== null) {
            if (!$group->isCompareByUser() && ($this->compareByUser || $group->getCompareUnit() === null)) {
                $group->setCompare($this->compareUnit, $this->compareLabel)->setCompareByUser($this->compareByUser);
            }
            $this->compareUnit = null;
            $this->compareLabel = null;
        }

        return $this;
    }

    public function getCompareUnit(): ?string
    {
        return $this->compareUnit;
    }

    /** Unite kg, l ou unit; la valeur « piece » se lit « unit » (a l'unite, sans nom d'unite). */
    public function setCompareUnit(?string $compareUnit, ?string $compareLabel = null, bool $byUser = true): static
    {
        $this->compareByUser = $byUser;
        $compareUnit = $compareUnit === self::UNIT_PIECE ? self::COMPARE_UNIT : $compareUnit;
        $this->compareUnit = in_array($compareUnit, [self::UNIT_KG, self::UNIT_L, self::COMPARE_UNIT], true) ? $compareUnit : null;
        $label = $compareLabel !== null ? mb_substr(trim($compareLabel), 0, 40) : '';
        $this->compareLabel = $this->compareUnit === self::COMPARE_UNIT && $label !== '' && !in_array(mb_strtolower($label), ['pièce', 'piece', 'pièces', 'pieces'], true) ? $label : null;

        return $this;
    }

    public function isCompareByUser(): bool
    {
        return $this->compareByUser;
    }

    public function getCompareLabel(): ?string
    {
        return $this->compareUnit === self::COMPARE_UNIT ? $this->compareLabel : null;
    }

    public function isPrecisionByUser(): bool
    {
        return $this->precisionByUser;
    }

    public function setPrecisionByUser(bool $precisionByUser): static
    {
        $this->precisionByUser = $precisionByUser;

        return $this;
    }

    public function isGroupByUser(): bool
    {
        return $this->groupByUser;
    }

    public function setGroupByUser(bool $groupByUser): static
    {
        $this->groupByUser = $groupByUser;

        return $this;
    }

    public function getEncryptedPrecision(): ?string
    {
        return $this->encryptedPrecision;
    }

    public function setEncryptedPrecision(?string $encryptedPrecision): static
    {
        $this->encryptedPrecision = $encryptedPrecision !== null && $encryptedPrecision !== '' ? $encryptedPrecision : null;

        return $this;
    }

    /** Remet un article archive en service. */
    public function restore(): static
    {
        $this->archivedAt = null;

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
        $before = $this->unitCount;
        $this->unitCount = $unitCount !== null && $unitCount !== '' && (float) $unitCount > 0 ? number_format((float) $unitCount, 3, '.', '') : null;
        $this->contentChanged($before, $this->unitCount);

        return $this;
    }

    public function getDepositAmount(): ?float
    {
        return $this->depositAmount !== null ? (float) $this->depositAmount : null;
    }

    public function isDepositByUser(): bool
    {
        return $this->depositByUser;
    }

    /** Pose la consigne saisie; null la retire, et une proposition peut revenir. */
    public function setDeposit(?float $amount): static
    {
        $this->depositAmount = $amount !== null ? number_format(max(0.0, $amount), 2, '.', '') : null;
        $this->depositByUser = $amount !== null;

        return $this;
    }

    public function getPriceCheckedAt(): ?\DateTimeInterface
    {
        return $this->priceCheckedAt;
    }

    /** « Ce prix est juste »: l'article quitte la liste « Prix à vérifier ». */
    public function markPriceChecked(): static
    {
        $this->priceCheckedAt = new \DateTime();

        return $this;
    }

    /** Un contenu vraiment change (« 250 » relu de la base vaut « 250.000 ») rouvre la verification du prix. */
    private function contentChanged(?string $before, ?string $after): void
    {
        if (($before === null) !== ($after === null) || abs((float) $before - (float) $after) >= 0.0005) {
            $this->priceCheckedAt = null;
        }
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

    /** @return array{quantity: float, unit: string}|null null aussi quand la proposition est deja le contenu enregistre */
    public function getProposedContent(): ?array
    {
        return $this->proposedQuantity !== null && $this->proposedUnit !== null && (float) $this->proposedQuantity > 0 && !$this->hasContent((float) $this->proposedQuantity, $this->proposedUnit)
            ? ['quantity' => (float) $this->proposedQuantity, 'unit' => $this->proposedUnit]
            : null;
    }

    public function getProposedCount(): ?float
    {
        return $this->proposedCount !== null && !$this->hasCount((float) $this->proposedCount) ? (float) $this->proposedCount : null;
    }

    /** @return self::PROPOSED_BY_TICKET|null null: la proposition vient de Claude, ou il n'y en a pas */
    public function getProposedSource(): ?string
    {
        return $this->proposedSource === self::PROPOSED_BY_TICKET ? self::PROPOSED_BY_TICKET : null;
    }

    /** @param self::PROPOSED_BY_TICKET|null $source une proposition d'une autre origine est remplacee en entier */
    public function proposeContent(?float $quantity, ?string $unit, ?string $source = null): static
    {
        if ($quantity === null) {
            // Effacer le contenu propose laisse le nombre propose, avec son origine.
            [$this->proposedQuantity, $this->proposedUnit] = [null, null];
            $this->proposedSource = $this->proposedCount !== null ? $this->proposedSource : null;

            return $this;
        }
        if ($source !== $this->proposedSource) {
            $this->proposedCount = null;
        }
        $this->proposedSource = $source;
        $known = $quantity > 0 && in_array($unit, [self::UNIT_G, self::UNIT_KG, self::UNIT_ML, self::UNIT_L], true) && !$this->hasContent($quantity, $unit);
        $this->proposedQuantity = $known ? number_format($quantity, 3, '.', '') : null;
        $this->proposedUnit = $known ? $unit : null;

        return $this;
    }

    /** @param self::PROPOSED_BY_TICKET|null $source une proposition d'une autre origine est remplacee en entier */
    public function proposeCount(?float $count, ?string $source = null): static
    {
        if ($count === null) {
            $this->proposedCount = null;
            $this->proposedSource = $this->proposedQuantity !== null ? $this->proposedSource : null;

            return $this;
        }
        if ($source !== $this->proposedSource) {
            $this->proposedQuantity = null;
            $this->proposedUnit = null;
        }
        $this->proposedSource = $source;
        $this->proposedCount = $count > 0 && !$this->hasCount($count) ? number_format($count, 3, '.', '') : null;

        return $this;
    }

    /** Efface les propositions qui ne disent que ce qui est deja enregistre (elles ne se montrent deja plus). */
    public function dropKnownProposals(): static
    {
        if ($this->getProposedContent() === null) {
            $this->proposedQuantity = null;
            $this->proposedUnit = null;
        }
        if ($this->getProposedCount() === null) {
            $this->proposedCount = null;
        }

        return $this;
    }

    /** Vrai si ce contenu est deja celui de l'article: 1000 g et 1 kg sont equivalents. */
    private function hasContent(float $quantity, ?string $unit): bool
    {
        if ($this->packageQuantity === null) {
            return false;
        }
        $base = static fn (float $value, ?string $of): array => match ($of) {
            self::UNIT_KG => [$value * 1000, self::UNIT_G],
            self::UNIT_L => [$value * 1000, self::UNIT_ML],
            default => [$value, $of],
        };
        [$own, $ownUnit] = $base((float) $this->packageQuantity, $this->contentUnit);
        [$other, $otherUnit] = $base($quantity, $unit);

        return $ownUnit === $otherUnit && abs($own - $other) < 0.0005;
    }

    private function hasCount(float $count): bool
    {
        return $this->unitCount !== null && abs((float) $this->unitCount - $count) < 0.0005;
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

    /** Remet l'empreinte en accord avec le texte (App\EventListener\CourseTextKeyListener); vrai si elle change. */
    public function refreshTextKey(CourseTextKey $keys): bool
    {
        $before = $this->textKey;
        $this->textKey = $this->barcode !== null ? $keys->ofBarcode($this->user?->getId() ?? throw new \LogicException('Le compte doit etre enregistre avant ses fiches: leur empreinte depend de lui.'), $this->barcode) : null;

        return $this->textKey !== $before;
    }
}
