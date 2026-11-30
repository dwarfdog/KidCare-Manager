<?php

namespace App\Entity;

use App\Repository\BankLoanStatementRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Capital restant du constate sur un releve de pret a une date donnee.
 * L'historique des constats donne la courbe reelle du capital et permet d'estimer le taux.
 */
#[ORM\Entity(repositoryClass: BankLoanStatementRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_BANK_LOAN_STATEMENT_DATE', fields: ['account', 'statementDate'])]
class BankLoanStatement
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
    private ?BankAccount $account = null;

    #[ORM\Column(type: Types::DATE_MUTABLE)]
    private \DateTimeInterface $statementDate;

    #[ORM\Column(type: Types::DECIMAL, precision: 12, scale: 2)]
    private string $capital = '0.00';

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $createdAt;

    public function __construct()
    {
        $this->publicId = UlidGenerator::generate();
        $this->statementDate = new \DateTime('today');
        $this->createdAt = new \DateTime();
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

    public function getStatementDate(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->statementDate)->setTime(0, 0);
    }

    public function setStatementDate(\DateTimeInterface $date): static
    {
        $this->statementDate = \DateTime::createFromInterface($date)->setTime(0, 0);

        return $this;
    }

    public function getCapital(): float
    {
        return (float) $this->capital;
    }

    public function setCapital(float $capital): static
    {
        $this->capital = number_format(max(0.0, $capital), 2, '.', '');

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
