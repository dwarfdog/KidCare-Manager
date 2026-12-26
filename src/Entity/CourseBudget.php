<?php

namespace App\Entity;

use App\Repository\CourseBudgetRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * « Budget courses »: l'objectif de depenses d'un compte, tel qu'il vaut a partir d'une periode de paie. Une ligne par
 * periode ou il a ete change: une periode passee garde ainsi l'objectif et les familles comptees de son epoque.
 *
 * La periode est designee par sa cle (App\Service\BankPayPeriods, AAAA-MM), pas par une date: la cle ne change pas
 * quand un salaire est verse en avance et deplace le debut de la periode.
 */
#[ORM\Entity(repositoryClass: CourseBudgetRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_COURSE_BUDGET_USER_PERIOD', columns: ['user_id', 'period_key'])]
class CourseBudget
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(length: 7)]
    private string $periodKey;

    /** Objectif global, en centimes; null: plus d'objectif a partir de cette periode. */
    #[ORM\Column(nullable: true)]
    private ?int $amountCents = null;

    /**
     * Familles « hors budget » (identifiants publics). Ce sont les exclues qui sont gardees: une famille creee plus
     * tard est comptee.
     *
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON, options: ['default' => '[]'])]
    private array $excludedFamilies = [];

    /**
     * Objectifs par famille, facultatifs: identifiant public => centimes.
     *
     * @var array<string, int>
     */
    #[ORM\Column(type: Types::JSON, options: ['default' => '[]'])]
    private array $familyAmounts = [];

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $updatedAt;

    public function __construct(User $user, string $periodKey)
    {
        $this->user = $user;
        $this->periodKey = $periodKey;
        $this->updatedAt = new \DateTime();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getPeriodKey(): string
    {
        return $this->periodKey;
    }

    public function getAmountCents(): ?int
    {
        return $this->amountCents;
    }

    /** @return list<string> */
    public function getExcludedFamilies(): array
    {
        return $this->excludedFamilies;
    }

    /** @return array<string, int> */
    public function getFamilyAmounts(): array
    {
        return $this->familyAmounts;
    }

    public function getUpdatedAt(): \DateTimeInterface
    {
        return $this->updatedAt;
    }

    /**
     * @param list<string>       $excludedFamilies
     * @param array<string, int> $familyAmounts
     */
    public function change(?int $amountCents, array $excludedFamilies, array $familyAmounts): static
    {
        $this->amountCents = $amountCents;
        $this->excludedFamilies = array_values($excludedFamilies);
        $this->familyAmounts = $familyAmounts;
        $this->updatedAt = new \DateTime();

        return $this;
    }
}
