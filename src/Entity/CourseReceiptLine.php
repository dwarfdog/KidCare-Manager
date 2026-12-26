<?php

namespace App\Entity;

use App\Repository\CourseReceiptLineRepository;
use App\Service\Course\CourseTextKey;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: CourseReceiptLineRepository::class)]
#[ORM\Index(columns: ['user_id', 'product_id'], name: 'IDX_COURSE_LINE_USER_PRODUCT')]
#[ORM\Index(columns: ['receipt_id'], name: 'IDX_COURSE_LINE_RECEIPT')]
#[ORM\Index(columns: ['user_id', 'barcode_key'], name: 'IDX_COURSE_LINE_USER_BARCODE')]
class CourseReceiptLine
{
    public const CONFIDENCE_LOW = 'low';
    public const CONFIDENCE_MEDIUM = 'medium';
    public const CONFIDENCE_HIGH = 'high';
    /** Confiances d'une ligne que l'ecran marque « lecture incertaine ». */
    public const UNCERTAIN = [self::CONFIDENCE_LOW, self::CONFIDENCE_MEDIUM];

    /** Un produit achete. */
    public const KIND_PRODUCT = 'product';
    /** Une consigne (payee, ou rendue quand le montant est negatif): hors prix du produit. */
    public const KIND_DEPOSIT = 'deposit';
    /** Une remise ou un ecart qui ne se rattache a aucun produit: reparti sur les categories du ticket. */
    public const KIND_ADJUSTMENT = 'adjustment';

    public const KINDS = [self::KIND_PRODUCT, self::KIND_DEPOSIT, self::KIND_ADJUSTMENT];

    /** Unites du contenu propre a une ligne: un poids, un volume, ou un nombre de pieces. */
    public const CONTENT_UNITS = [CourseProduct::UNIT_G, CourseProduct::UNIT_KG, CourseProduct::UNIT_ML, CourseProduct::UNIT_L, CourseProduct::UNIT_PIECE];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 26, unique: true)]
    private string $publicId;

    #[ORM\ManyToOne(inversedBy: 'lines')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?CourseReceipt $receipt = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $user = null;

    #[ORM\Column(length: 2048)]
    private string $encryptedRawLabel = '';

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?CourseProduct $product = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?CourseCategory $category = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 3)]
    private string $quantity = '1.000';

    #[ORM\Column(length: 12)]
    private string $unit = CourseProduct::UNIT_PIECE;

    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 4, nullable: true)]
    private ?string $unitPrice = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 12, scale: 2)]
    private string $lineTotal = '0.00';

    #[ORM\Column(length: 12)]
    private string $confidence = self::CONFIDENCE_LOW;

    #[ORM\Column(length: 12, options: ['default' => self::KIND_PRODUCT])]
    private string $kind = self::KIND_PRODUCT;

    /** Remise immediate lue pour cette ligne; le montant paye est lineTotal - discountAmount. */
    #[ORM\Column(type: Types::DECIMAL, precision: 12, scale: 2, options: ['default' => '0.00'])]
    private string $discountAmount = '0.00';

    /** Code-barres lu sur le ticket (factures de drive, certaines enseignes). */
    #[ORM\Column(name: 'encrypted_barcode', type: 'encrypted_text', length: 255, nullable: true)]
    private ?string $barcode = null;

    /**
     * Contenu propre a cet achat, saisi par l'utilisateur: poids, volume ou nombre de pieces d'un article de la ligne
     * (marchandise au poids variable dont le poids n'est pas imprime). Il passe devant le contenu lu sur le libelle et
     * devant celui de la fiche de l'article pour le prix a l'unite de cet achat, et ne change ni l'article, ni les
     * montants, ni la Banque.
     */
    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 3, nullable: true)]
    private ?string $contentQuantity = null;

    #[ORM\Column(length: 12, nullable: true)]
    private ?string $contentUnit = null;

    /**
     * Poids ou volume du paquet de cet achat, garde quand son article est reuni a un autre dont le contenu differe: il
     * tient lieu du contenu de la fiche reprise. Ce qui est saisi (contentQuantity) ou lu dans le libelle passe devant.
     * Il ne vaut que pour cet article: une ligne rattachee a un autre le perd.
     */
    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 3, nullable: true)]
    private ?string $keptQuantity = null;

    #[ORM\Column(length: 12, nullable: true)]
    private ?string $keptUnit = null;

    /**
     * Nombre d'unites du paquet de cet achat, note quand son article est reuni a un autre dont le paquet en compte un
     * autre nombre. Vide: celui du libelle, sinon celui de la fiche de l'article. Un nombre de pieces saisi
     * (contentQuantity) passe devant.
     */
    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 3, nullable: true)]
    private ?string $unitCount = null;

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

    public function getReceipt(): ?CourseReceipt
    {
        return $this->receipt;
    }

    public function setReceipt(?CourseReceipt $receipt): static
    {
        $this->receipt = $receipt;

        return $this;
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

    public function getEncryptedRawLabel(): string
    {
        return $this->encryptedRawLabel;
    }

    public function setEncryptedRawLabel(string $encryptedRawLabel): static
    {
        $this->encryptedRawLabel = $encryptedRawLabel;

        return $this;
    }

    public function getProduct(): ?CourseProduct
    {
        return $this->product;
    }

    public function setProduct(?CourseProduct $product): static
    {
        if ($product !== $this->product) {
            // Le contenu et le nombre d'unites gardes decrivaient le paquet de l'article precedent.
            $this->forgetKept();
        }
        $this->product = $product;

        return $this;
    }

    public function getCategory(): ?CourseCategory
    {
        return $this->category;
    }

    public function setCategory(?CourseCategory $category): static
    {
        $this->category = $category;

        return $this;
    }

    public function getQuantity(): float
    {
        return (float) $this->quantity;
    }

    public function setQuantity(float|string $quantity): static
    {
        $this->quantity = number_format((float) $quantity, 3, '.', '');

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

    public function getUnitPrice(): ?float
    {
        return $this->unitPrice !== null ? (float) $this->unitPrice : null;
    }

    public function setUnitPrice(float|string|null $unitPrice): static
    {
        $this->unitPrice = $unitPrice !== null && $unitPrice !== ''
            ? number_format((float) $unitPrice, 4, '.', '')
            : null;

        return $this;
    }

    public function getLineTotal(): float
    {
        return (float) $this->lineTotal;
    }

    public function setLineTotal(float|string $lineTotal): static
    {
        $this->lineTotal = number_format((float) $lineTotal, 2, '.', '');

        return $this;
    }

    public function getConfidence(): string
    {
        return $this->confidence;
    }

    /** Vrai pour une ligne marquee « lecture incertaine »: elle se compare au ticket. */
    public function isUncertain(): bool
    {
        return in_array($this->confidence, self::UNCERTAIN, true);
    }

    public function setConfidence(string $confidence): static
    {
        $this->confidence = $confidence;

        return $this;
    }

    public function getCreatedAt(): \DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function setKind(string $kind): static
    {
        $this->kind = in_array($kind, self::KINDS, true) ? $kind : self::KIND_PRODUCT;

        return $this;
    }

    public function isProduct(): bool
    {
        return $this->kind === self::KIND_PRODUCT;
    }

    public function getDiscountAmount(): float
    {
        return (float) $this->discountAmount;
    }

    public function setDiscountAmount(float|string $discountAmount): static
    {
        $this->discountAmount = number_format(max(0.0, (float) $discountAmount), 2, '.', '');

        return $this;
    }

    /** Montant reellement paye pour cette ligne (remise deduite). */
    public function getPaidAmount(): float
    {
        return round($this->getLineTotal() - $this->getDiscountAmount(), 2);
    }

    public function getBarcode(): ?string
    {
        return $this->barcode;
    }

    public function getContentQuantity(): ?float
    {
        return $this->contentQuantity !== null && $this->contentUnit !== null ? (float) $this->contentQuantity : null;
    }

    public function getContentUnit(): ?string
    {
        return $this->contentQuantity !== null ? $this->contentUnit : null;
    }

    /** Pose le contenu propre a cet achat, ou le retire (quantite vide ou nulle, unite inconnue). */
    public function setContent(float|string|null $quantity, ?string $unit): static
    {
        $known = $quantity !== null && $quantity !== '' && (float) $quantity > 0 && in_array($unit, self::CONTENT_UNITS, true);
        $this->contentQuantity = $known ? number_format((float) $quantity, 3, '.', '') : null;
        $this->contentUnit = $known ? $unit : null;

        return $this;
    }

    public function getKeptQuantity(): ?float
    {
        return $this->keptQuantity !== null && $this->keptUnit !== null ? (float) $this->keptQuantity : null;
    }

    public function getKeptUnit(): ?string
    {
        return $this->keptQuantity !== null ? $this->keptUnit : null;
    }

    /**
     * Pose le poids ou le volume garde pour cet achat, ou le retire (quantite vide ou nulle, unite qui n'est ni un
     * poids ni un volume).
     */
    public function setKeptContent(?float $quantity, ?string $unit): static
    {
        $known = $quantity !== null && $quantity > 0 && in_array($unit, CourseProduct::CONTENT_UNITS, true);
        $this->keptQuantity = $known ? number_format($quantity, 3, '.', '') : null;
        $this->keptUnit = $known ? $unit : null;

        return $this;
    }

    /** Retire ce que la reunion de deux articles avait garde sur cette ligne; ce qui y est saisi reste. */
    public function forgetKept(): static
    {
        $this->keptQuantity = $this->keptUnit = $this->unitCount = null;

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

    public function setBarcode(?string $barcode): static
    {
        $barcode = $barcode !== null ? preg_replace('/\D/', '', $barcode) : null;
        // Un numero de plus de 14 chiffres n'est pas un code-barres: il n'est pas garde, plutot que coupe en un code
        // faux.
        $this->barcode = $barcode !== null && $barcode !== '' && strlen($barcode) <= 14 ? $barcode : null;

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
