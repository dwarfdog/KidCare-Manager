<?php

namespace App\Entity;

use App\Repository\CourseAiUsageRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Un appel a Claude pour relire un ticket: sert au compteur du mois, au cout estime et au plafond
 * des lectures automatiques. Aucun contenu de ticket n'est garde ici.
 */
#[ORM\Entity(repositoryClass: CourseAiUsageRepository::class)]
#[ORM\Index(columns: ['user_id', 'created_at'], name: 'IDX_COURSE_AI_USAGE_USER_DATE')]
class CourseAiUsage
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

    public const TRIGGER_AUTO = 'auto';
    public const TRIGGER_MANUAL = 'manual';

    public const STATUS_OK = 'ok';
    public const STATUS_REFUSED = 'refused';
    public const STATUS_ERROR = 'error';

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?CourseReceipt $receipt = null;

    #[ORM\Column(length: 40)]
    private string $model = '';

    #[ORM\Column(name: 'trigger_kind', length: 8)]
    private string $trigger = self::TRIGGER_AUTO;

    #[ORM\Column(length: 8)]
    private string $status = self::STATUS_OK;

    #[ORM\Column(options: ['default' => 0])]
    private int $inputTokens = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $outputTokens = 0;

    /** Cout estime en dollars, d'apres les jetons comptes et le tarif public du modele. */
    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 4, options: ['default' => '0.0000'])]
    private string $estimatedCost = '0.0000';

    /** Vrai quand la lecture de Claude a remplace la lecture locale. */
    #[ORM\Column(options: ['default' => false])]
    private bool $adopted = false;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $createdAt;

    public function __construct()
    {
        $this->publicId = UlidGenerator::generate();
        $this->createdAt = new \DateTime();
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

    public function getModel(): string
    {
        return $this->model;
    }

    public function setModel(string $model): static
    {
        $this->model = $model;

        return $this;
    }

    public function getTrigger(): string
    {
        return $this->trigger;
    }

    public function setTrigger(string $trigger): static
    {
        $this->trigger = $trigger;

        return $this;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getInputTokens(): int
    {
        return $this->inputTokens;
    }

    public function setInputTokens(int $inputTokens): static
    {
        $this->inputTokens = $inputTokens;

        return $this;
    }

    public function getOutputTokens(): int
    {
        return $this->outputTokens;
    }

    public function setOutputTokens(int $outputTokens): static
    {
        $this->outputTokens = $outputTokens;

        return $this;
    }

    public function getEstimatedCost(): float
    {
        return (float) $this->estimatedCost;
    }

    public function setEstimatedCost(float|string $estimatedCost): static
    {
        $this->estimatedCost = number_format((float) $estimatedCost, 4, '.', '');

        return $this;
    }

    public function isAdopted(): bool
    {
        return $this->adopted;
    }

    public function setAdopted(bool $adopted): static
    {
        $this->adopted = $adopted;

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
