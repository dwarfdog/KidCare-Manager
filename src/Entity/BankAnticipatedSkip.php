<?php

namespace App\Entity;

use App\Repository\BankAnticipatedSkipRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * « N'aura pas lieu »: periode de paie (AAAA-MM, mois ou elle se termine) ou une charge anticipee n'est pas attendue.
 */
#[ORM\Entity(repositoryClass: BankAnticipatedSkipRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_BANK_ANTICIPATED_SKIP_PERIOD', fields: ['charge', 'period'])]
class BankAnticipatedSkip
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private BankAnticipatedCharge $charge;

    #[ORM\Column(length: 7)]
    private string $period;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $createdAt;

    public function __construct(BankAnticipatedCharge $charge, string $period)
    {
        $this->charge = $charge;
        $this->period = $period;
        $this->createdAt = new \DateTime();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCharge(): BankAnticipatedCharge
    {
        return $this->charge;
    }

    public function getPeriod(): string
    {
        return $this->period;
    }

    public function getCreatedAt(): \DateTimeInterface
    {
        return $this->createdAt;
    }
}
