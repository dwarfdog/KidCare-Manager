<?php

namespace App\Entity;

use App\Repository\MonthlyPaymentAdjustmentRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Reliquat: somme reportee d'un mois sur un autre pour que les paiements finissent par correspondre
 * au travail realise. Positif: du en plus a la nounou; negatif: a deduire.
 *
 * - settlement: ecart entre le du et le verse quand un mois est solde;
 * - care_change: garde ajoutee, corrigee ou supprimee dans un mois deja solde;
 * - rounding: ecart de calcul d'un mois solde, reporte par la commande app:kidcare:ledger;
 * - manual: ligne saisie a la main.
 *
 * Tant qu'aucun mois non solde ne peut la recevoir, la ligne est "en attente" (targetPayment null).
 */
#[ORM\Entity(repositoryClass: MonthlyPaymentAdjustmentRepository::class)]
#[ORM\Index(columns: ['user_id', 'nanny_snapshot_key', 'origin_month'], name: 'IDX_PAYMENT_ADJUSTMENT_ORIGIN')]
class MonthlyPaymentAdjustment
{
    public const KIND_SETTLEMENT = 'settlement';
    public const KIND_CARE_CHANGE = 'care_change';
    public const KIND_ROUNDING = 'rounding';
    public const KIND_MANUAL = 'manual';
    /** Lignes creees et tenues a jour par l'application (jamais par l'utilisateur). */
    public const AUTOMATIC_KINDS = [self::KIND_SETTLEMENT, self::KIND_CARE_CHANGE, self::KIND_ROUNDING];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 26, unique: true)]
    private string $publicId;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $user = null;

    #[ORM\Column(length: 26)]
    private string $nannySnapshotKey = '';

    #[ORM\Column(length: 16)]
    private string $kind = self::KIND_MANUAL;

    /** Mois d'ou vient l'ecart (AAAA-MM); null pour une ligne manuelle sans mois d'origine. */
    #[ORM\Column(length: 7, nullable: true)]
    private ?string $originMonth = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $label = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 2)]
    private string $amount = '0.00';

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?MonthlyPayment $targetPayment = null;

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

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): static
    {
        $this->user = $user;

        return $this;
    }

    public function getNannySnapshotKey(): string
    {
        return $this->nannySnapshotKey;
    }

    public function setNannySnapshotKey(string $nannySnapshotKey): static
    {
        $this->nannySnapshotKey = $nannySnapshotKey;

        return $this;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function setKind(string $kind): static
    {
        $this->kind = $kind;

        return $this;
    }

    public function isAutomatic(): bool
    {
        return in_array($this->kind, self::AUTOMATIC_KINDS, true);
    }

    public function getOriginMonth(): ?string
    {
        return $this->originMonth;
    }

    public function setOriginMonth(?string $originMonth): static
    {
        $this->originMonth = $originMonth;

        return $this;
    }

    public function getLabel(): ?string
    {
        return $this->label;
    }

    public function setLabel(?string $label): static
    {
        $label = $label !== null ? mb_substr(trim($label), 0, 255) : null;
        $this->label = $label !== '' ? $label : null;

        return $this;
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

    public function getTargetPayment(): ?MonthlyPayment
    {
        return $this->targetPayment;
    }

    public function setTargetPayment(?MonthlyPayment $targetPayment): static
    {
        $this->targetPayment = $targetPayment;

        return $this;
    }

    public function getCreatedAt(): \DateTimeInterface
    {
        return $this->createdAt;
    }
}
