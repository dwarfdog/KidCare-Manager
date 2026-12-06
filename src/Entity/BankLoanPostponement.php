<?php

namespace App\Entity;

use App\Repository\BankLoanPostponementRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Echeance de pret reportee en fin de pret: le mois n'a pas d'echeance, le capital ne bouge pas et le
 * pret dure un mois de plus. L'echeance qui existait deja (prevue, ou reelle non verifiee) est rangee
 * dans les archives sans y apparaitre; annuler le report la remet en place.
 */
#[ORM\Entity(repositoryClass: BankLoanPostponementRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_BANK_LOAN_POSTPONEMENT_MONTH', fields: ['loan', 'month'])]
class BankLoanPostponement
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

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?BankAccount $loan = null;

    /** Mois de l'echeance reportee, au format Y-m. */
    #[ORM\Column(length: 7)]
    private string $month = '';

    /** Date prevue de l'echeance reportee. */
    #[ORM\Column(type: Types::DATE_MUTABLE)]
    private \DateTimeInterface $date;

    /** Montant de l'echeance reportee. */
    #[ORM\Column(type: Types::DECIMAL, precision: 12, scale: 2)]
    private string $amount = '0.00';

    /** Echeance deja enregistree au moment du report, rangee dans les archives; null pour une projection. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?BankTransaction $transaction = null;

    /** La date de fin saisie du pret a recule d'un mois avec ce report (elle revient si le report est annule). */
    #[ORM\Column(options: ['default' => false])]
    private bool $endDateShifted = false;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $createdAt;

    public function __construct()
    {
        $this->publicId = UlidGenerator::generate();
        $this->date = new \DateTime('today');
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

    public function setUser(User $user): static
    {
        $this->user = $user;

        return $this;
    }

    public function getLoan(): ?BankAccount
    {
        return $this->loan;
    }

    public function setLoan(BankAccount $loan): static
    {
        $this->loan = $loan;

        return $this;
    }

    public function getMonth(): string
    {
        return $this->month;
    }

    public function getDate(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->date)->setTime(0, 0);
    }

    public function setDate(\DateTimeInterface $date): static
    {
        $this->date = \DateTime::createFromInterface($date)->setTime(0, 0);
        $this->month = $this->date->format('Y-m');

        return $this;
    }

    public function getAmount(): float
    {
        return (float) $this->amount;
    }

    public function setAmount(float $amount): static
    {
        $this->amount = number_format(max(0.0, $amount), 2, '.', '');

        return $this;
    }

    public function getTransaction(): ?BankTransaction
    {
        return $this->transaction;
    }

    public function setTransaction(?BankTransaction $transaction): static
    {
        $this->transaction = $transaction;

        return $this;
    }

    public function isEndDateShifted(): bool
    {
        return $this->endDateShifted;
    }

    public function setEndDateShifted(bool $shifted): static
    {
        $this->endDateShifted = $shifted;

        return $this;
    }

    public function getCreatedAt(): \DateTimeInterface
    {
        return $this->createdAt;
    }
}
