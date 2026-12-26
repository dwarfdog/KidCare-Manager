<?php

namespace App\Entity;

use App\Model\CourseParsedPayment;
use App\Repository\CourseReceiptPaymentRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Une partie du reglement d'un ticket. Avec un compte, elle porte une operation de la Banque (creee
 * par le ticket, ou deja presente et rattachee); sans compte, elle est "hors Banque" (bon d'achat,
 * cagnotte de fidelite, especes) et n'ecrit rien dans la Banque.
 */
#[ORM\Entity(repositoryClass: CourseReceiptPaymentRepository::class)]
#[ORM\Index(columns: ['receipt_id'], name: 'IDX_COURSE_PAYMENT_RECEIPT')]
#[ORM\Index(columns: ['bank_transaction_id'], name: 'IDX_COURSE_PAYMENT_TRANSACTION')]
class CourseReceiptPayment
{
    public const KINDS = CourseParsedPayment::KINDS;

    public const KIND_LABELS = [
        CourseParsedPayment::KIND_CARD => 'Carte bancaire',
        CourseParsedPayment::KIND_CASH => 'Espèces',
        CourseParsedPayment::KIND_VOUCHER => "Bon d'achat ou de réduction",
        CourseParsedPayment::KIND_LOYALTY => 'Cagnotte de fidélité',
        CourseParsedPayment::KIND_MEAL_VOUCHER => 'Titres-restaurant',
        CourseParsedPayment::KIND_OTHER => 'Autre',
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 26, unique: true)]
    private string $publicId;

    #[ORM\ManyToOne(inversedBy: 'payments')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?CourseReceipt $receipt = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $user = null;

    #[ORM\Column(length: 16)]
    private string $kind = CourseParsedPayment::KIND_CARD;

    #[ORM\Column(type: Types::DECIMAL, precision: 12, scale: 2)]
    private string $amount = '0.00';

    /** Compte de la Banque qui a paye cette partie; null = hors Banque. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?BankAccount $account = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?BankTransaction $bankTransaction = null;

    /** Vrai quand l'operation existait deja dans la Banque et que le ticket lui a ete rattache. */
    #[ORM\Column(options: ['default' => false])]
    private bool $attachedExisting = false;

    /**
     * Categorie et ventilation de l'operation avant le rattachement, pour les lui rendre si le ticket
     * est detache: {category: ?string, splits: list<{label, amount, category}>}.
     *
     * Le libelle d'une ventilation est un texte saisi: l'etat est chiffre. Vide: aucun etat a rendre.
     *
     * @var array<string, mixed>
     */
    #[ORM\Column(name: 'encrypted_previous_state', type: 'encrypted_json', nullable: true)]
    private array $previousState = [];

    #[ORM\Column(options: ['default' => 0])]
    private int $position = 0;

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

    public function getKind(): string
    {
        return $this->kind;
    }

    public function setKind(string $kind): static
    {
        $this->kind = in_array($kind, self::KINDS, true) ? $kind : CourseParsedPayment::KIND_OTHER;

        return $this;
    }

    public function getKindLabel(): string
    {
        return self::KIND_LABELS[$this->kind] ?? self::KIND_LABELS[CourseParsedPayment::KIND_OTHER];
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

    public function getAccount(): ?BankAccount
    {
        return $this->account;
    }

    public function setAccount(?BankAccount $account): static
    {
        $this->account = $account;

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

    /** Une operation en service de la Banque porte ce paiement (une operation archivee n'y compte plus). */
    public function isInBank(): bool
    {
        return $this->bankTransaction !== null && !$this->bankTransaction->isArchived();
    }

    public function isAttachedExisting(): bool
    {
        return $this->attachedExisting;
    }

    public function setAttachedExisting(bool $attachedExisting): static
    {
        $this->attachedExisting = $attachedExisting;

        return $this;
    }

    /** @return array<string, mixed>|null */
    public function getPreviousState(): ?array
    {
        return $this->previousState !== [] ? $this->previousState : null;
    }

    /** @param array<string, mixed>|null $previousState */
    public function setPreviousState(?array $previousState): static
    {
        $this->previousState = $previousState ?? [];

        return $this;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function setPosition(int $position): static
    {
        $this->position = $position;

        return $this;
    }

    public function getCreatedAt(): \DateTimeInterface
    {
        return $this->createdAt;
    }
}
