<?php

namespace App\Entity;

use App\Repository\BankBalanceCheckRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Controle du solde: le solde affiche par la banque a une date, compare au solde calcule par l'application.
 */
#[ORM\Entity(repositoryClass: BankBalanceCheckRepository::class)]
#[ORM\Index(columns: ['account_id', 'check_date'], name: 'IDX_BANK_BALANCE_CHECK_ACCOUNT_DATE')]
class BankBalanceCheck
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
    private \DateTimeInterface $checkDate;

    #[ORM\Column(type: Types::DECIMAL, precision: 12, scale: 2)]
    private string $bankBalance = '0.00';

    #[ORM\Column(type: Types::DECIMAL, precision: 12, scale: 2)]
    private string $computedBalance = '0.00';

    /** Nombre d'operations verifiees d'un coup a l'occasion de ce controle. */
    #[ORM\Column(options: ['default' => 0])]
    private int $verifiedCount = 0;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $createdAt;

    public function __construct()
    {
        $this->publicId = UlidGenerator::generate();
        $this->checkDate = new \DateTime('today');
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

    public function getCheckDate(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->checkDate)->setTime(0, 0);
    }

    public function setCheckDate(\DateTimeInterface $date): static
    {
        $this->checkDate = \DateTime::createFromInterface($date)->setTime(0, 0);

        return $this;
    }

    public function getBankBalance(): float
    {
        return (float) $this->bankBalance;
    }

    public function getComputedBalance(): float
    {
        return (float) $this->computedBalance;
    }

    public function setBalances(float $bank, float $computed): static
    {
        $this->bankBalance = number_format($bank, 2, '.', '');
        $this->computedBalance = number_format($computed, 2, '.', '');

        return $this;
    }

    public function getGap(): float
    {
        return round($this->getBankBalance() - $this->getComputedBalance(), 2);
    }

    public function isMatched(): bool
    {
        return abs($this->getGap()) < 0.005;
    }

    public function getVerifiedCount(): int
    {
        return $this->verifiedCount;
    }

    public function setVerifiedCount(int $count): static
    {
        $this->verifiedCount = max(0, $count);

        return $this;
    }

    public function getCreatedAt(): \DateTimeInterface
    {
        return $this->createdAt;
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
