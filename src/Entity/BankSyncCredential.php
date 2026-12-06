<?php

namespace App\Entity;

use App\Repository\BankSyncCredentialRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Identifiants de l'application creee par l'utilisateur chez le prestataire de synchronisation bancaire.
 * La cle privee est chiffree comme les autres donnees sensibles du module.
 */
#[ORM\Entity(repositoryClass: BankSyncCredentialRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_BANK_SYNC_CREDENTIAL_USER', fields: ['user'])]
class BankSyncCredential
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

    #[ORM\Column(length: 64)]
    private string $applicationId = '';

    #[ORM\Column(type: Types::TEXT)]
    private string $encryptedPrivateKey = '';

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $updatedAt;

    public function __construct()
    {
        $this->publicId = UlidGenerator::generate();
        $this->updatedAt = new \DateTime();
    }

    public function getApplicationId(): string
    {
        return $this->applicationId;
    }

    public function getEncryptedPrivateKey(): string
    {
        return $this->encryptedPrivateKey;
    }

    public function update(string $applicationId, string $encryptedPrivateKey): static
    {
        $this->applicationId = trim($applicationId);
        $this->encryptedPrivateKey = $encryptedPrivateKey;
        $this->updatedAt = new \DateTime();

        return $this;
    }

    public function getUpdatedAt(): \DateTimeInterface
    {
        return $this->updatedAt;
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
