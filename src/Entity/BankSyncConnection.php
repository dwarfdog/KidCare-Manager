<?php

namespace App\Entity;

use App\Repository\BankSyncConnectionRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Autorisation d'acces a une banque, obtenue aupres du prestataire de synchronisation.
 * Elle expire: l'utilisateur doit la renouveler aupres de sa banque a l'echeance.
 */
#[ORM\Entity(repositoryClass: BankSyncConnectionRepository::class)]
#[ORM\Index(columns: ['user_id', 'status'], name: 'IDX_BANK_SYNC_CONNECTION_USER_STATUS')]
class BankSyncConnection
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

    public const STATUS_PENDING = 'pending';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_EXPIRED = 'expired';

    #[ORM\Column(length: 120)]
    private string $bankName = '';

    #[ORM\Column(length: 2)]
    private string $country = 'FR';

    #[ORM\Column(length: 16)]
    private string $status = self::STATUS_PENDING;

    /** Jeton aleatoire qui relie le retour de la banque a cette demande. */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $state = null;

    #[ORM\Column(length: 80, nullable: true)]
    private ?string $sessionId = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $validUntil = null;

    /** @var list<array{uid: string, name: string, iban_tail: string}> comptes exposes par la banque */
    #[ORM\Column(name: 'encrypted_remote_accounts', type: 'encrypted_json', nullable: true)]
    private array $remoteAccounts = [];

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $lastSyncAt = null;

    /** Message de la derniere erreur, celui du prestataire compris. */
    #[ORM\Column(name: 'encrypted_last_error', type: 'encrypted_text', nullable: true)]
    private ?string $lastError = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $createdAt;

    public function __construct()
    {
        $this->publicId = UlidGenerator::generate();
        $this->createdAt = new \DateTime();
    }

    public function getBankName(): string
    {
        return $this->bankName;
    }

    public function getCountry(): string
    {
        return $this->country;
    }

    public function setBank(string $name, string $country): static
    {
        $this->bankName = mb_substr(trim($name), 0, 120);
        $this->country = strtoupper(substr(trim($country), 0, 2));

        return $this;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function isActive(?\DateTimeInterface $now = null): bool
    {
        return $this->status === self::STATUS_ACTIVE && ($this->validUntil === null || $this->validUntil > ($now ?? new \DateTime()));
    }

    public function getState(): ?string
    {
        return $this->state;
    }

    public function setState(?string $state): static
    {
        $this->state = $state;

        return $this;
    }

    public function getSessionId(): ?string
    {
        return $this->sessionId;
    }

    public function getValidUntil(): ?\DateTimeInterface
    {
        return $this->validUntil;
    }

    /** @param list<array{uid: string, name: string, iban_tail: string}> $remoteAccounts */
    public function activate(string $sessionId, ?\DateTimeInterface $validUntil, array $remoteAccounts): static
    {
        $this->sessionId = $sessionId;
        $this->validUntil = $validUntil !== null ? \DateTime::createFromInterface($validUntil) : null;
        $this->remoteAccounts = $remoteAccounts;
        $this->status = self::STATUS_ACTIVE;
        $this->state = null;
        $this->lastError = null;

        return $this;
    }

    public function expire(): static
    {
        $this->status = self::STATUS_EXPIRED;

        return $this;
    }

    /** @return list<array{uid: string, name: string, iban_tail: string}> */
    public function getRemoteAccounts(): array
    {
        return $this->remoteAccounts;
    }

    public function getLastSyncAt(): ?\DateTimeInterface
    {
        return $this->lastSyncAt;
    }

    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    public function recordSync(?string $error = null): static
    {
        $this->lastSyncAt = new \DateTime();
        $this->lastError = $error;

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
