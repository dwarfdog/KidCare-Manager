<?php

namespace App\Entity;

use App\Repository\SchoolHolidayPeriodRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Copie locale du calendrier scolaire officiel, pour une zone. Le premier et le dernier jour sont
 * des jours de vacances.
 */
#[ORM\Entity(repositoryClass: SchoolHolidayPeriodRepository::class)]
#[ORM\Index(columns: ['zone', 'starts_on'], name: 'IDX_SCHOOL_HOLIDAY_ZONE_START')]
class SchoolHolidayPeriod
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 8)]
    private string $zone = '';

    #[ORM\Column(length: 120)]
    private string $label = '';

    #[ORM\Column(type: Types::DATE_MUTABLE)]
    private \DateTimeInterface $startsOn;

    #[ORM\Column(type: Types::DATE_MUTABLE)]
    private \DateTimeInterface $endsOn;

    #[ORM\Column(length: 9, nullable: true)]
    private ?string $schoolYear = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $fetchedAt;

    public function __construct(string $zone, string $label, \DateTimeInterface $startsOn, \DateTimeInterface $endsOn, ?string $schoolYear = null)
    {
        $this->zone = $zone;
        $this->label = mb_substr($label, 0, 120);
        $this->startsOn = $startsOn;
        $this->endsOn = $endsOn;
        $this->schoolYear = $schoolYear;
        $this->fetchedAt = new \DateTime();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getZone(): string
    {
        return $this->zone;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getStartsOn(): \DateTimeInterface
    {
        return $this->startsOn;
    }

    public function getEndsOn(): \DateTimeInterface
    {
        return $this->endsOn;
    }

    public function getSchoolYear(): ?string
    {
        return $this->schoolYear;
    }

    public function getFetchedAt(): \DateTimeInterface
    {
        return $this->fetchedAt;
    }
}
