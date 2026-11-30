<?php

namespace App\Entity;

use App\Repository\NannyAssignmentRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: NannyAssignmentRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_NANNY_ASSIGNMENT_USER_NANNY', fields: ['user', 'nanny'])]
class NannyAssignment
{
    public const WEEK_FLEXIBLE = 'flexible';
    public const WEEK_CYCLE = 'cycle';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 26, unique: true)]
    private string $publicId;

    #[ORM\ManyToOne(inversedBy: 'nannyAssignments')]
    #[ORM\JoinColumn(nullable: false)]
    private ?User $user = null;

    #[ORM\ManyToOne(inversedBy: 'assignments')]
    #[ORM\JoinColumn(nullable: false)]
    private ?Nanny $nanny = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $attachedAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $detachedAt = null;

    /** Enfant attribue par defaut aux gardes de cette nounou. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?BankHouseholdMember $defaultChild = null;

    /** Compte qui paie habituellement cette nounou (prevision de tresorerie et report dans la banque). */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?BankAccount $paymentAccount = null;

    /** Jour habituel du paiement, dans le mois qui suit les gardes (1 a 28). */
    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $paymentDay = null;

    /** Semaines "flexibles" (vignettes et templates a la main) ou "cycle" (suite de semaines generee). */
    #[ORM\Column(length: 16, options: ['default' => self::WEEK_FLEXIBLE])]
    private string $weekMode = self::WEEK_FLEXIBLE;

    /** Cycle: liste ordonnee de semaines, chacune etant une liste d'identifiants publics de templates. */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $cycle = null;

    /** Lundi de la semaine 1 du cycle. */
    #[ORM\Column(type: Types::DATE_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $cycleStart = null;

    #[ORM\Column(type: Types::SMALLINT, options: ['default' => 4])]
    private int $cycleWeeksAhead = 4;

    #[ORM\Column(options: ['default' => false])]
    private bool $cycleSkipHolidays = false;

    /** Dernier lundi deja genere par le cycle: une semaine n'est jamais generee deux fois. */
    #[ORM\Column(type: Types::DATE_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $cycleGeneratedUntil = null;

    public function __construct()
    {
        $this->publicId = UlidGenerator::generate();
        $this->attachedAt = new \DateTime();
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

    public function getNanny(): ?Nanny
    {
        return $this->nanny;
    }

    public function setNanny(?Nanny $nanny): static
    {
        $this->nanny = $nanny;

        return $this;
    }

    public function getAttachedAt(): \DateTimeInterface
    {
        return $this->attachedAt;
    }

    public function setAttachedAt(\DateTimeInterface $attachedAt): static
    {
        $this->attachedAt = $attachedAt;

        return $this;
    }

    public function getDetachedAt(): ?\DateTimeInterface
    {
        return $this->detachedAt;
    }

    public function setDetachedAt(?\DateTimeInterface $detachedAt): static
    {
        $this->detachedAt = $detachedAt;

        return $this;
    }

    public function getDefaultChild(): ?BankHouseholdMember
    {
        return $this->defaultChild;
    }

    public function setDefaultChild(?BankHouseholdMember $defaultChild): static
    {
        $this->defaultChild = $defaultChild;

        return $this;
    }

    public function getPaymentAccount(): ?BankAccount
    {
        return $this->paymentAccount;
    }

    public function setPaymentAccount(?BankAccount $paymentAccount): static
    {
        $this->paymentAccount = $paymentAccount;

        return $this;
    }

    public function getPaymentDay(): ?int
    {
        return $this->paymentDay;
    }

    public function setPaymentDay(?int $paymentDay): static
    {
        $this->paymentDay = $paymentDay !== null ? max(1, min(28, $paymentDay)) : null;

        return $this;
    }

    public function getWeekMode(): string
    {
        return $this->weekMode;
    }

    public function setWeekMode(string $weekMode): static
    {
        $this->weekMode = $weekMode === self::WEEK_CYCLE ? self::WEEK_CYCLE : self::WEEK_FLEXIBLE;

        return $this;
    }

    public function usesCycle(): bool
    {
        return $this->weekMode === self::WEEK_CYCLE && $this->getCycle() !== [] && $this->cycleStart !== null;
    }

    /** @return list<list<string>> */
    public function getCycle(): array
    {
        $weeks = [];
        foreach ($this->cycle ?? [] as $week) {
            $weeks[] = array_values(array_filter(array_map('strval', is_array($week) ? $week : [])));
        }

        return $weeks;
    }

    /** @param array<int, array<int, string>> $cycle */
    public function setCycle(array $cycle): static
    {
        $weeks = [];
        foreach ($cycle as $week) {
            $weeks[] = array_values(array_unique(array_filter(array_map('strval', $week))));
        }
        $this->cycle = $weeks !== [] ? $weeks : null;

        return $this;
    }

    public function getCycleStart(): ?\DateTimeInterface
    {
        return $this->cycleStart;
    }

    public function setCycleStart(?\DateTimeInterface $cycleStart): static
    {
        $this->cycleStart = $cycleStart;

        return $this;
    }

    public function getCycleWeeksAhead(): int
    {
        return $this->cycleWeeksAhead;
    }

    public function setCycleWeeksAhead(int $cycleWeeksAhead): static
    {
        $this->cycleWeeksAhead = max(1, min(12, $cycleWeeksAhead));

        return $this;
    }

    public function isCycleSkipHolidays(): bool
    {
        return $this->cycleSkipHolidays;
    }

    public function setCycleSkipHolidays(bool $cycleSkipHolidays): static
    {
        $this->cycleSkipHolidays = $cycleSkipHolidays;

        return $this;
    }

    public function getCycleGeneratedUntil(): ?\DateTimeInterface
    {
        return $this->cycleGeneratedUntil;
    }

    public function setCycleGeneratedUntil(?\DateTimeInterface $cycleGeneratedUntil): static
    {
        $this->cycleGeneratedUntil = $cycleGeneratedUntil;

        return $this;
    }
}
