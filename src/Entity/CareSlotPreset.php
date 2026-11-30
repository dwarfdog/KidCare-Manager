<?php

namespace App\Entity;

use App\Repository\CareSlotPresetRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Vignette: un creneau pret a l'emploi (06:45-08:05, par exemple) que l'on glisse sur un jour du planning.
 * Sans nounou, la vignette est proposee pour toutes.
 */
#[ORM\Entity(repositoryClass: CareSlotPresetRepository::class)]
#[ORM\Index(columns: ['user_id', 'archived_at'], name: 'IDX_CARE_PRESET_USER')]
class CareSlotPreset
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
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?Nanny $nanny = null;

    #[ORM\Column(length: 80, nullable: true)]
    private ?string $label = null;

    #[ORM\Column(length: 5)]
    private string $startTime = '08:00';

    #[ORM\Column(length: 5)]
    private string $endTime = '17:00';

    #[ORM\Column(type: Types::SMALLINT, options: ['default' => 0])]
    private int $mealsCount = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $position = 0;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $archivedAt = null;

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

    public function getLabel(): ?string
    {
        return $this->label;
    }

    public function setLabel(?string $label): static
    {
        $label = $label !== null ? mb_substr(trim($label), 0, 80) : null;
        $this->label = $label !== '' ? $label : null;

        return $this;
    }

    public function getStartTime(): string
    {
        return $this->startTime;
    }

    public function getEndTime(): string
    {
        return $this->endTime;
    }

    /** Horaires au format HH:MM; une fin avant le debut signifie "le lendemain". */
    public function setTimes(string $startTime, string $endTime): static
    {
        foreach ([$startTime, $endTime] as $time) {
            if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
                throw new \InvalidArgumentException('Horaire invalide.');
            }
        }
        if ($startTime === $endTime) {
            throw new \InvalidArgumentException('La fin doit différer du début.');
        }
        $this->startTime = $startTime;
        $this->endTime = $endTime;

        return $this;
    }

    public function getMealsCount(): int
    {
        return $this->mealsCount;
    }

    public function setMealsCount(int $mealsCount): static
    {
        $this->mealsCount = max(0, min(9, $mealsCount));

        return $this;
    }

    /** Duree en heures (une fin avant le debut passe au lendemain). */
    public function getHours(): float
    {
        [$sh, $sm] = array_map('intval', explode(':', $this->startTime));
        [$eh, $em] = array_map('intval', explode(':', $this->endTime));
        $minutes = ($eh * 60 + $em) - ($sh * 60 + $sm);
        if ($minutes <= 0) {
            $minutes += 1440;
        }

        return round($minutes / 60, 2);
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

    public function archive(): static
    {
        $this->archivedAt = new \DateTime();

        return $this;
    }

    public function isArchived(): bool
    {
        return $this->archivedAt !== null;
    }

    public function getArchivedAt(): ?\DateTimeInterface
    {
        return $this->archivedAt;
    }
}
