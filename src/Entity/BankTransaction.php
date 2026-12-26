<?php

namespace App\Entity;

use App\Repository\BankTransactionRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: BankTransactionRepository::class)]
#[ORM\Index(columns: ['user_id', 'account_id', 'transaction_date'], name: 'IDX_BANK_TRANSACTION_USER_ACCOUNT_DATE')]
#[ORM\Index(columns: ['user_id', 'category_id', 'transaction_date'], name: 'IDX_BANK_TRANSACTION_USER_CATEGORY_DATE')]
#[ORM\Index(columns: ['user_id', 'status', 'transaction_date'], name: 'IDX_BANK_TRANSACTION_USER_STATUS_DATE')]
#[ORM\Index(columns: ['user_id', 'verified_at'], name: 'IDX_BANK_TRANSACTION_USER_VERIFIED')]
#[ORM\Index(columns: ['anticipated_charge_id', 'anticipated_period'], name: 'IDX_BANK_TRANSACTION_ANTICIPATED')]
#[ORM\UniqueConstraint(name: 'UNIQ_BANK_TRANSACTION_IMPORT_HASH', fields: ['user', 'account', 'importHash'])]
#[ORM\UniqueConstraint(name: 'UNIQ_BANK_TRANSACTION_RULE_OCCURRENCE', fields: ['recurringRule', 'occurrenceDate'])]
#[ORM\UniqueConstraint(name: 'UNIQ_BANK_TRANSACTION_LOAN_OCCURRENCE', fields: ['loanAccount', 'occurrenceDate'])]
class BankTransaction
{
    public const TYPE_INCOME = 'income';
    public const TYPE_EXPENSE = 'expense';
    public const TYPE_TRANSFER_IN = 'transfer_in';
    public const TYPE_TRANSFER_OUT = 'transfer_out';

    public const STATUS_PLANNED = 'planned';
    public const STATUS_REAL = 'real';

    public const SOURCE_MANUAL = 'manual';
    public const SOURCE_IMPORT = 'import';
    public const SOURCE_RECURRING = 'recurring';
    public const SOURCE_TRANSFER = 'transfer';
    public const SOURCE_KIDCARE = 'kidcare';
    public const SOURCE_LOAN = 'loan';
    public const SOURCE_COURSES = 'courses';
    public const SOURCE_SYNC = 'sync';
    /** Operation prevue d'une charge anticipee (reservation de son montant pour une periode de paie). */
    public const SOURCE_ANTICIPATED = 'anticipated';

    /** Nature d'une entree d'argent: seul un "revenu" compte dans les revenus des analyses. */
    public const NATURE_INCOME = 'income';
    public const NATURE_LOAN = 'loan';
    public const NATURE_SAVINGS = 'savings';
    public const NATURE_REFUND = 'refund';
    public const NATURES = [
        self::NATURE_INCOME => 'Revenu',
        self::NATURE_REFUND => 'Remboursement',
        self::NATURE_LOAN => 'Emprunt reçu',
        self::NATURE_SAVINGS => 'Retrait d\'épargne',
    ];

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
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?BankAccount $account = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?BankCategory $category = null;

    #[ORM\Column(name: 'transaction_date', type: Types::DATE_MUTABLE)]
    private \DateTimeInterface $date;

    #[ORM\Column(length: 2048)]
    private string $encryptedLabel = '';

    #[ORM\Column(type: Types::DECIMAL, precision: 12, scale: 2)]
    private string $amount = '0.00';

    #[ORM\Column(length: 24)]
    private string $type = self::TYPE_EXPENSE;

    #[ORM\Column(length: 24)]
    private string $status = self::STATUS_REAL;

    #[ORM\Column(length: 24)]
    private string $source = self::SOURCE_MANUAL;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $verifiedAt = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $importHash = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $importedStateHash = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?BankImportBatch $importBatch = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?BankRecurringRule $recurringRule = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?MonthlyPayment $monthlyPayment = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?BankAccount $loanAccount = null;

    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?self $mirrorTransaction = null;

    #[ORM\Column(length: 26, nullable: true)]
    private ?string $transferGroup = null;

    /**
     * Date theorique de l'occurrence (recurrence ou echeance de pret), fixee a la generation.
     * Elle identifie l'occurrence et ne suit pas la date reelle: deplacer l'operation ne libere
     * donc pas la place, et une occurrence archivee reste une occurrence volontairement sautee.
     */
    #[ORM\Column(type: Types::DATE_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $occurrenceDate = null;

    /** Renseignee quand une operation generee automatiquement a ete modifiee manuellement. */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $manuallyEditedAt = null;

    /** Nature d'une entree (cf. NATURES); null pour une sortie ou un virement interne. */
    #[ORM\Column(length: 16, nullable: true)]
    private ?string $nature = null;

    /** Operation exceptionnelle: affichee partout, mais ecartee des moyennes et des comparaisons. */
    #[ORM\Column(options: ['default' => false])]
    private bool $isExceptional = false;

    /** Personne du foyer concernee; null = le foyer. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?BankHouseholdMember $member = null;

    /**
     * Charge anticipee a laquelle l'operation est liee: soit sa reservation (prevue, origine « anticipated »),
     * soit la depense reelle rattachee. anticipatedPeriod: periode de paie (mois ou elle se termine, AAAA-MM).
     */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?BankAnticipatedCharge $anticipatedCharge = null;

    #[ORM\Column(length: 7, nullable: true)]
    private ?string $anticipatedPeriod = null;

    /**
     * Empreinte de la categorie et de la ventilation qu'un ticket de courses a ecrites sur l'operation; null si aucun
     * ticket ne les a ecrites. Quand elles n'y correspondent plus, elles ont ete retouchees dans la Banque
     * (App\Service\Course\CourseBankBridge::isRetouched()).
     */
    #[ORM\Column(length: 81, nullable: true)]
    private ?string $receiptSplit = null;

    /**
     * Libelle, chiffre, que le ticket a ecrit sur l'operation qu'il a creee; null si aucun ticket ne l'a ecrit, ou s'il
     * n'est pas connu. Different du libelle de l'operation, il dit que celui-ci a ete saisi dans la Banque.
     */
    #[ORM\Column(length: 1024, nullable: true)]
    private ?string $encryptedReceiptLabel = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $archivedAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $updatedAt;

    public function __construct()
    {
        $this->publicId = UlidGenerator::generate();
        $this->date = new \DateTime('today');
        $this->createdAt = new \DateTime();
        $this->updatedAt = new \DateTime();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPublicId(): string
    {
        return $this->publicId;
    }

    public function setPublicId(string $publicId): static
    {
        $this->publicId = $publicId;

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

    public function getCategory(): ?BankCategory
    {
        return $this->category;
    }

    public function setCategory(?BankCategory $category): static
    {
        $this->category = $category;
        $this->touch();

        return $this;
    }

    public function getDate(): \DateTimeInterface
    {
        return $this->date;
    }

    public function setDate(\DateTimeInterface $date): static
    {
        $this->date = $date;
        $this->touch();

        return $this;
    }

    public function getEncryptedLabel(): string
    {
        return $this->encryptedLabel;
    }

    public function setEncryptedLabel(string $encryptedLabel): static
    {
        $this->encryptedLabel = $encryptedLabel;
        $this->touch();

        return $this;
    }

    public function getAmount(): float
    {
        return (float) $this->amount;
    }

    public function setAmount(float|string $amount): static
    {
        $this->amount = number_format((float) $amount, 2, '.', '');
        $this->type = $this->inferTypeFromAmount((float) $this->amount);
        $this->touch();

        return $this;
    }

    public function setSignedAmount(float|string $amount, ?string $type = null): static
    {
        $numeric = (float) $amount;
        if ($type === self::TYPE_EXPENSE || $type === self::TYPE_TRANSFER_OUT) {
            $numeric = -abs($numeric);
        } elseif ($type === self::TYPE_INCOME || $type === self::TYPE_TRANSFER_IN) {
            $numeric = abs($numeric);
        }

        $this->amount = number_format($numeric, 2, '.', '');
        $this->type = $type ?? $this->inferTypeFromAmount($numeric);
        $this->touch();

        return $this;
    }

    public function getAbsoluteAmount(): float
    {
        return abs($this->getAmount());
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function setType(string $type): static
    {
        $this->type = $type;
        $this->touch();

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

    public function isReal(): bool
    {
        return $this->status === self::STATUS_REAL;
    }

    public function getVerifiedAt(): ?\DateTimeInterface
    {
        return $this->verifiedAt;
    }

    public function setVerifiedAt(?\DateTimeInterface $verifiedAt): static
    {
        $this->verifiedAt = $verifiedAt;
        $this->touch();

        return $this;
    }

    public function markVerified(?\DateTimeInterface $verifiedAt = null): static
    {
        return $this->setVerifiedAt($verifiedAt ?? new \DateTime());
    }

    public function markUnverified(): static
    {
        return $this->setVerifiedAt(null);
    }

    public function isVerified(): bool
    {
        return $this->verifiedAt !== null;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function setSource(string $source): static
    {
        $this->source = $source;
        $this->touch();

        return $this;
    }

    public function getImportHash(): ?string
    {
        return $this->importHash;
    }

    public function setImportHash(?string $importHash): static
    {
        $this->importHash = $importHash;

        return $this;
    }

    public function getImportedStateHash(): ?string
    {
        return $this->importedStateHash;
    }
    public function setImportedStateHash(?string $hash): static
    {
        $this->importedStateHash = $hash;
        return $this;
    }

    public function getImportBatch(): ?BankImportBatch
    {
        return $this->importBatch;
    }

    public function setImportBatch(?BankImportBatch $importBatch): static
    {
        $this->importBatch = $importBatch;

        return $this;
    }

    public function getRecurringRule(): ?BankRecurringRule
    {
        return $this->recurringRule;
    }

    public function setRecurringRule(?BankRecurringRule $recurringRule): static
    {
        $this->recurringRule = $recurringRule;

        return $this;
    }

    public function getMonthlyPayment(): ?MonthlyPayment
    {
        return $this->monthlyPayment;
    }

    public function setMonthlyPayment(?MonthlyPayment $monthlyPayment): static
    {
        $this->monthlyPayment = $monthlyPayment;

        return $this;
    }

    public function getLoanAccount(): ?BankAccount
    {
        return $this->loanAccount;
    }

    public function setLoanAccount(?BankAccount $loanAccount): static
    {
        $this->loanAccount = $loanAccount;

        return $this;
    }

    public function getMirrorTransaction(): ?self
    {
        return $this->mirrorTransaction;
    }

    public function setMirrorTransaction(?self $mirrorTransaction): static
    {
        $this->mirrorTransaction = $mirrorTransaction;

        return $this;
    }

    public function getTransferGroup(): ?string
    {
        return $this->transferGroup;
    }

    public function setTransferGroup(?string $transferGroup): static
    {
        $this->transferGroup = $transferGroup;

        return $this;
    }

    public function getOccurrenceDate(): ?\DateTimeImmutable
    {
        return $this->occurrenceDate !== null ? \DateTimeImmutable::createFromInterface($this->occurrenceDate)->setTime(0, 0) : null;
    }

    public function setOccurrenceDate(?\DateTimeInterface $occurrenceDate): static
    {
        $this->occurrenceDate = $occurrenceDate !== null
            ? \DateTime::createFromInterface($occurrenceDate)->setTime(0, 0)
            : null;

        return $this;
    }

    public function getManuallyEditedAt(): ?\DateTimeImmutable
    {
        return $this->manuallyEditedAt !== null ? \DateTimeImmutable::createFromInterface($this->manuallyEditedAt) : null;
    }

    public function markManuallyEdited(): static
    {
        $this->manuallyEditedAt = new \DateTime();

        return $this;
    }

    public function getReceiptSplit(): ?string
    {
        return $this->receiptSplit;
    }

    public function setReceiptSplit(?string $receiptSplit): static
    {
        $this->receiptSplit = $receiptSplit;

        return $this;
    }

    public function getEncryptedReceiptLabel(): ?string
    {
        return $this->encryptedReceiptLabel;
    }

    public function setEncryptedReceiptLabel(?string $encryptedReceiptLabel): static
    {
        $this->encryptedReceiptLabel = $encryptedReceiptLabel;

        return $this;
    }

    public function isManuallyEdited(): bool
    {
        return $this->manuallyEditedAt !== null;
    }

    /** Operation creee par une recurrence ou par l'echeancier d'un pret. */
    public function isGenerated(): bool
    {
        return $this->recurringRule !== null || $this->loanAccount !== null;
    }

    /** Vrai quand la date reelle n'est plus la date theorique de l'occurrence. */
    public function isMoved(): bool
    {
        return $this->occurrenceDate !== null && $this->occurrenceDate->format('Y-m-d') !== $this->date->format('Y-m-d');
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

    /** Sortie des archives (annulation du report d'une echeance de pret, par exemple). */
    public function unarchive(): static
    {
        $this->archivedAt = null;
        $this->touch();

        return $this;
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

    private function inferTypeFromAmount(float $amount): string
    {
        return $amount >= 0 ? self::TYPE_INCOME : self::TYPE_EXPENSE;
    }

    public function getNature(): ?string
    {
        return $this->nature;
    }

    public function setNature(?string $nature): static
    {
        $this->nature = $nature !== null && isset(self::NATURES[$nature]) ? $nature : null;
        $this->touch();

        return $this;
    }

    /** Vrai pour une entree qui est un revenu (et non un emprunt, un retrait d'epargne ou un remboursement). */
    public function isRevenue(): bool
    {
        return $this->type === self::TYPE_INCOME && ($this->nature === null || $this->nature === self::NATURE_INCOME);
    }

    public function isExceptional(): bool
    {
        return $this->isExceptional;
    }

    public function setIsExceptional(bool $isExceptional): static
    {
        $this->isExceptional = $isExceptional;
        $this->touch();

        return $this;
    }

    public function getMember(): ?BankHouseholdMember
    {
        return $this->member;
    }

    public function setMember(?BankHouseholdMember $member): static
    {
        $this->member = $member;
        $this->touch();

        return $this;
    }

    public function isTransfer(): bool
    {
        return in_array($this->type, [self::TYPE_TRANSFER_IN, self::TYPE_TRANSFER_OUT], true);
    }

    public function getAnticipatedCharge(): ?BankAnticipatedCharge
    {
        return $this->anticipatedCharge;
    }

    public function getAnticipatedPeriod(): ?string
    {
        return $this->anticipatedPeriod;
    }

    /** Lie l'operation a une charge anticipee pour une periode (AAAA-MM), ou la detache (null). */
    public function linkAnticipated(?BankAnticipatedCharge $charge, ?string $period): static
    {
        $this->anticipatedCharge = $charge;
        $this->anticipatedPeriod = $charge !== null ? $period : null;
        $this->touch();

        return $this;
    }

    /** Reservation d'une charge anticipee: prevue, jamais realisee toute seule, supprimee a la fin de sa periode. */
    public function isAnticipatedReservation(): bool
    {
        return $this->anticipatedCharge !== null && $this->source === self::SOURCE_ANTICIPATED && $this->status === self::STATUS_PLANNED;
    }

    /** Depense reelle (ou prevue saisie a la main) rattachee a une charge anticipee. */
    public function isAnticipatedExpense(): bool
    {
        return $this->anticipatedCharge !== null && !$this->isAnticipatedReservation();
    }
}
