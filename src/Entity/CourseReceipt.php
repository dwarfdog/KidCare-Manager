<?php

namespace App\Entity;

use App\Repository\CourseReceiptRepository;
use App\Service\UlidGenerator;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: CourseReceiptRepository::class)]
#[ORM\Index(columns: ['user_id', 'status', 'purchase_date'], name: 'IDX_COURSE_RECEIPT_USER_STATUS_DATE')]
#[ORM\Index(columns: ['user_id', 'store_id'], name: 'IDX_COURSE_RECEIPT_USER_STORE')]
#[ORM\Index(columns: ['user_id', 'archived_at'], name: 'IDX_COURSE_RECEIPT_USER_ARCHIVE')]
class CourseReceipt
{
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_PENDING_REVIEW = 'pending_review';
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_FAILED = 'failed';

    public const SOURCE_PHOTO = 'photo';
    public const SOURCE_PDF = 'pdf';
    public const SOURCE_TXT = 'txt';
    public const SOURCE_DOCX = 'docx';
    public const SOURCE_CSV = 'csv';
    public const SOURCE_XLSX = 'xlsx';
    public const SOURCE_MANUAL = 'manual';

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
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?CourseStore $store = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?BankAccount $account = null;

    #[ORM\Column(type: Types::DATE_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $purchaseDate = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 12, scale: 2)]
    private string $totalAmount = '0.00';

    #[ORM\Column(length: 24)]
    private string $sourceFormat = self::SOURCE_MANUAL;

    #[ORM\Column(length: 24)]
    private string $status = self::STATUS_PROCESSING;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $encryptedOcrRawText = null;

    #[ORM\Column(length: 2048, nullable: true)]
    private ?string $encryptedStoreNameGuess = null;

    #[ORM\Column(name: 'encrypted_processing_errors', type: 'encrypted_json', nullable: true)]
    private array $processingErrors = [];

    /** Enseigne reconnue a la lecture ("Lidl", "Kaufland"...), pour pre-remplir le magasin a creer. */
    #[ORM\Column(name: 'encrypted_store_chain_guess', type: 'encrypted_text', length: 2048, nullable: true)]
    private ?string $storeChainGuess = null;

    /** Pays reconnu a la lecture (FR, DE). */
    #[ORM\Column(length: 2, nullable: true)]
    private ?string $storeCountryGuess = null;

    /** Nom du lecteur qui a lu ce ticket (lidl, auchan, generic, ou "custom:<identifiant>"). */
    #[ORM\Column(name: 'encrypted_reading_format', type: 'encrypted_text', length: 2048, nullable: true)]
    private ?string $readingFormat = null;

    /** Total a payer lu sur le ticket; null quand il n'a pas ete lu. */
    #[ORM\Column(type: Types::DECIMAL, precision: 12, scale: 2, nullable: true)]
    private ?string $detectedTotal = null;

    /**
     * Moyens de paiement lus sur le ticket, pour pre-remplir le bloc Paiement de la relecture.
     *
     * @var list<array{label:string, amount:float, kind:string}>
     */
    #[ORM\Column(name: 'encrypted_detected_payments', type: 'encrypted_json', nullable: true)]
    private array $detectedPayments = [];

    /**
     * Remarques de lecture a montrer a la relecture (fichier qui contient plusieurs tickets...).
     *
     * @var list<string>
     */
    #[ORM\Column(name: 'encrypted_reading_notes', type: 'encrypted_json', nullable: true)]
    private array $readingNotes = [];

    /**
     * Rang du ticket dans son fichier quand un meme fichier en porte plusieurs (bande Auchan Drive de
     * deux commandes retirees ensemble): 1 pour le premier, 2 pour le suivant. Null pour un ticket seul.
     */
    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $filePart = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $confirmedAt = null;

    /**
     * Date de la confirmation sans relecture (lignes justes et operation retrouvee sans doute possible); null sinon.
     */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $autoConfirmedAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $archivedAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $updatedAt;

    /** @var Collection<int, CourseReceiptLine> */
    #[ORM\OneToMany(mappedBy: 'receipt', targetEntity: CourseReceiptLine::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $lines;

    /** @var Collection<int, CourseReceiptPayment> */
    #[ORM\OneToMany(mappedBy: 'receipt', targetEntity: CourseReceiptPayment::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC', 'id' => 'ASC'])]
    private Collection $payments;

    /**
     * Categorie de la Banque des montants de ce ticket sans famille ou rattaches a une categorie archivee. null: aucun
     * montant concerne, ou categorie par defaut du compte.
     */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?BankCategory $fallbackBankCategory = null;

    public function __construct()
    {
        $this->publicId = UlidGenerator::generate();
        $this->purchaseDate = new \DateTime('today');
        $this->createdAt = new \DateTime();
        $this->updatedAt = new \DateTime();
        $this->lines = new ArrayCollection();
        $this->payments = new ArrayCollection();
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

    public function getStore(): ?CourseStore
    {
        return $this->store;
    }

    public function setStore(?CourseStore $store): static
    {
        $this->store = $store;
        $this->touch();

        return $this;
    }

    public function getAccount(): ?BankAccount
    {
        return $this->account;
    }

    public function setAccount(?BankAccount $account): static
    {
        $this->account = $account;
        $this->touch();

        return $this;
    }

    public function getPurchaseDate(): ?\DateTimeInterface
    {
        return $this->purchaseDate;
    }

    public function setPurchaseDate(?\DateTimeInterface $purchaseDate): static
    {
        $this->purchaseDate = $purchaseDate;
        $this->touch();

        return $this;
    }

    public function getTotalAmount(): float
    {
        return (float) $this->totalAmount;
    }

    public function setTotalAmount(float|string $totalAmount): static
    {
        $this->totalAmount = number_format((float) $totalAmount, 2, '.', '');
        $this->touch();

        return $this;
    }

    public function getSourceFormat(): string
    {
        return $this->sourceFormat;
    }

    public function setSourceFormat(string $sourceFormat): static
    {
        $this->sourceFormat = $sourceFormat;

        return $this;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): static
    {
        $this->status = $status;
        $this->touch();

        return $this;
    }

    public function isPendingReview(): bool
    {
        return $this->status === self::STATUS_PENDING_REVIEW;
    }

    public function isConfirmed(): bool
    {
        return $this->status === self::STATUS_CONFIRMED;
    }

    public function getEncryptedOcrRawText(): ?string
    {
        return $this->encryptedOcrRawText;
    }

    public function setEncryptedOcrRawText(?string $encryptedOcrRawText): static
    {
        $this->encryptedOcrRawText = $encryptedOcrRawText;

        return $this;
    }

    public function getEncryptedStoreNameGuess(): ?string
    {
        return $this->encryptedStoreNameGuess;
    }

    public function setEncryptedStoreNameGuess(?string $encryptedStoreNameGuess): static
    {
        $this->encryptedStoreNameGuess = $encryptedStoreNameGuess;

        return $this;
    }

    public function getProcessingErrors(): array
    {
        return $this->processingErrors;
    }

    public function setProcessingErrors(array $processingErrors): static
    {
        $this->processingErrors = $processingErrors;

        return $this;
    }

    public function getConfirmedAt(): ?\DateTimeInterface
    {
        return $this->confirmedAt;
    }

    public function markConfirmed(): static
    {
        $this->confirmedAt = new \DateTime();
        $this->status = self::STATUS_CONFIRMED;
        $this->touch();

        return $this;
    }

    public function getArchivedAt(): ?\DateTimeInterface
    {
        return $this->archivedAt;
    }

    public function archive(): static
    {
        $this->archivedAt = new \DateTime();
        $this->touch();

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

    public function getUpdatedAt(): \DateTimeInterface
    {
        return $this->updatedAt;
    }

    public function touch(): static
    {
        $this->updatedAt = new \DateTime();

        return $this;
    }

    /** @return Collection<int, CourseReceiptLine> */
    public function getLines(): Collection
    {
        return $this->lines;
    }

    public function addLine(CourseReceiptLine $line): static
    {
        if (!$this->lines->contains($line)) {
            $this->lines->add($line);
            $line->setReceipt($this);
        }

        return $this;
    }

    public function removeLine(CourseReceiptLine $line): static
    {
        $this->lines->removeElement($line);

        return $this;
    }

    /** @return Collection<int, CourseReceiptPayment> */
    public function getPayments(): Collection
    {
        return $this->payments;
    }

    public function addPayment(CourseReceiptPayment $payment): static
    {
        if (!$this->payments->contains($payment)) {
            $this->payments->add($payment);
            $payment->setReceipt($this);
        }

        return $this;
    }

    public function removePayment(CourseReceiptPayment $payment): static
    {
        $this->payments->removeElement($payment);

        return $this;
    }

    /**
     * Part du ticket ecrite dans la Banque: ses paiements qu'une operation en service porte. Une operation archivee
     * ne compte plus dans la Banque: son paiement est alors hors Banque, comme dans
     * CourseReceiptPaymentRepository::sumOutsideBank().
     */
    public function getBankedAmount(): float
    {
        $sum = 0.0;
        foreach ($this->payments as $payment) {
            if ($payment->isInBank()) {
                $sum += $payment->getAmount();
            }
        }

        return round($sum, 2);
    }

    /** Un paiement fait depuis un compte n'a plus d'operation en service dans la Banque (archivee, ou supprimee). */
    public function hasLostBankOperation(): bool
    {
        foreach ($this->payments as $payment) {
            if ($payment->getAccount() !== null && !$payment->isInBank()) {
                return true;
            }
        }

        return false;
    }

    public function getStoreChainGuess(): ?string
    {
        return $this->storeChainGuess;
    }

    public function setStoreChainGuess(?string $storeChainGuess): static
    {
        $this->storeChainGuess = $storeChainGuess !== null ? mb_substr($storeChainGuess, 0, 60) : null;

        return $this;
    }

    public function getStoreCountryGuess(): ?string
    {
        return $this->storeCountryGuess;
    }

    public function setStoreCountryGuess(?string $storeCountryGuess): static
    {
        $this->storeCountryGuess = $storeCountryGuess !== null ? strtoupper(substr($storeCountryGuess, 0, 2)) : null;

        return $this;
    }

    public function getReadingFormat(): ?string
    {
        return $this->readingFormat;
    }

    public function setReadingFormat(?string $readingFormat): static
    {
        $this->readingFormat = $readingFormat !== null ? mb_substr($readingFormat, 0, 60) : null;

        return $this;
    }

    public function getDetectedTotal(): ?float
    {
        return $this->detectedTotal !== null ? (float) $this->detectedTotal : null;
    }

    public function setDetectedTotal(float|string|null $detectedTotal): static
    {
        $this->detectedTotal = $detectedTotal !== null ? number_format((float) $detectedTotal, 2, '.', '') : null;

        return $this;
    }

    /** @return list<array{label:string, amount:float, kind:string}> */
    public function getDetectedPayments(): array
    {
        return $this->detectedPayments;
    }

    /** @param list<array{label:string, amount:float, kind:string}> $detectedPayments */
    public function setDetectedPayments(array $detectedPayments): static
    {
        $this->detectedPayments = array_values($detectedPayments);

        return $this;
    }

    /** @return list<string> */
    public function getReadingNotes(): array
    {
        return $this->readingNotes;
    }

    /** @param list<string> $readingNotes */
    public function setReadingNotes(array $readingNotes): static
    {
        $this->readingNotes = array_values($readingNotes);

        return $this;
    }

    /** Somme reellement payee d'apres les lignes (remises deduites). */
    public function getLinesPaidSum(): float
    {
        $sum = 0.0;
        foreach ($this->lines as $line) {
            $sum += $line->getPaidAmount();
        }

        return round($sum, 2);
    }


    public function getFilePart(): ?int
    {
        return $this->filePart;
    }

    public function setFilePart(?int $filePart): static
    {
        $this->filePart = $filePart;

        return $this;
    }

    public function getAutoConfirmedAt(): ?\DateTimeInterface
    {
        return $this->autoConfirmedAt;
    }

    public function isAutoConfirmed(): bool
    {
        return $this->autoConfirmedAt !== null;
    }

    /** Note que le ticket a ete confirme sans relecture; une correction a la main efface cette marque. */
    public function setAutoConfirmedAt(?\DateTimeInterface $autoConfirmedAt): static
    {
        $this->autoConfirmedAt = $autoConfirmedAt;

        return $this;
    }
}
