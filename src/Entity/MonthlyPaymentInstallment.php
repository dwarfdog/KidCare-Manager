<?php

namespace App\Entity;

use App\Repository\MonthlyPaymentInstallmentRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Versement fait a une nounou pour un mois: un mois peut en recevoir plusieurs (acompte, complement).
 * Chacun peut etre reporte dans la banque (operation liee).
 */
#[ORM\Entity(repositoryClass: MonthlyPaymentInstallmentRepository::class)]
#[ORM\Index(columns: ['payment_id', 'paid_on'], name: 'IDX_PAYMENT_INSTALLMENT_PAYMENT')]
class MonthlyPaymentInstallment
{
    public const MODE_CASH = 'cash';
    public const MODE_TRANSFER = 'transfer';
    public const MODE_CHEQUE = 'cheque';
    public const MODE_OTHER = 'other';
    public const MODES = [
        self::MODE_CASH => 'Espèces',
        self::MODE_TRANSFER => 'Virement',
        self::MODE_CHEQUE => 'Chèque',
        self::MODE_OTHER => 'Autre',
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
    private ?MonthlyPayment $payment = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 2)]
    private string $amount = '0.00';

    #[ORM\Column(type: Types::DATE_MUTABLE)]
    private \DateTimeInterface $paidOn;

    /** Mode de paiement; null pour les versements repris de l'historique, dont le mode n'est pas connu. */
    #[ORM\Column(length: 16, nullable: true)]
    private ?string $mode = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $note = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?BankTransaction $bankTransaction = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $createdAt;

    public function __construct()
    {
        $this->publicId = UlidGenerator::generate();
        $this->paidOn = new \DateTime('today');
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

    public function getPayment(): ?MonthlyPayment
    {
        return $this->payment;
    }

    public function setPayment(?MonthlyPayment $payment): static
    {
        $this->payment = $payment;

        return $this;
    }

    public function getAmount(): float
    {
        return (float) $this->amount;
    }

    public function setAmount(float|string $amount): static
    {
        $this->amount = number_format((float) $amount, 2, '.', '');

        return $this;
    }

    public function getPaidOn(): \DateTimeInterface
    {
        return $this->paidOn;
    }

    public function setPaidOn(\DateTimeInterface $paidOn): static
    {
        $this->paidOn = $paidOn;

        return $this;
    }

    public function getMode(): ?string
    {
        return $this->mode;
    }

    public function setMode(?string $mode): static
    {
        $this->mode = $mode !== null && isset(self::MODES[$mode]) ? $mode : null;

        return $this;
    }

    public function getModeLabel(): string
    {
        return self::MODES[$this->mode] ?? 'Non précisé';
    }

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function setNote(?string $note): static
    {
        $note = $note !== null ? trim($note) : null;
        $this->note = $note !== '' ? $note : null;

        return $this;
    }

    public function getBankTransaction(): ?BankTransaction
    {
        return $this->bankTransaction;
    }

    public function setBankTransaction(?BankTransaction $bankTransaction): static
    {
        $this->bankTransaction = $bankTransaction;

        return $this;
    }

    public function getCreatedAt(): \DateTimeInterface
    {
        return $this->createdAt;
    }
}
