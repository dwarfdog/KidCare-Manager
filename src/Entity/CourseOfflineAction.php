<?php

namespace App\Entity;

use App\Repository\CourseOfflineActionRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Une action faite sans reseau dans Courses et recue du telephone (nouvelle liste, produit cree ou corrige,
 * prix vu en rayon, photo de ticket...). Un seul role: une action deja recue n'est jamais refaite
 * ($actionId, fabrique par l'appareil). Ce qu'elle a donne ($outcome, $result) est rendu tel quel a
 * l'appareil qui la renvoie apres une coupure en plein envoi. Garde 30 jours, comme les gestes de la liste
 * (CourseShopGesture), qui gardent leur propre table: un geste
 * n'a une ligne ici que s'il est refuse, ou si la reponse porte un message (CourseShopSync::keepNote()).
 */
#[ORM\Entity(repositoryClass: CourseOfflineActionRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_COURSE_OFFLINE_ACTION', fields: ['user', 'actionId'])]
class CourseOfflineAction
{
    public const APPLIED = 'applied';
    public const REJECTED = 'rejected';
    public const CONFLICT = 'conflict';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $user = null;

    #[ORM\Column(length: 40)]
    private string $actionId = '';

    #[ORM\Column(length: 30)]
    private string $op = '';

    #[ORM\Column(length: 10)]
    private string $outcome = self::APPLIED;

    /**
     * Ce que l'action a donne, en JSON: identifiants crees (« map »), raison d'un refus, message
     * d'un geste applique autrement que demande. Un message peut nommer une ligne: la colonne est chiffree.
     */
    #[ORM\Column(name: 'encrypted_result', type: 'encrypted_text', nullable: true)]
    private ?string $result = null;

    #[ORM\Column(type: Types::BIGINT)]
    private int|string $madeAtMs = 0;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $receivedAt;

    public function __construct()
    {
        $this->receivedAt = new \DateTime();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setUser(User $user): static
    {
        $this->user = $user;

        return $this;
    }

    public function getActionId(): string
    {
        return $this->actionId;
    }

    public function setActionId(string $actionId): static
    {
        $this->actionId = substr($actionId, 0, 40);

        return $this;
    }

    public function getOp(): string
    {
        return $this->op;
    }

    public function setOp(string $op): static
    {
        $this->op = substr($op, 0, 30);

        return $this;
    }

    public function getOutcome(): string
    {
        return $this->outcome;
    }

    public function setOutcome(string $outcome): static
    {
        $this->outcome = $outcome;

        return $this;
    }

    /** @return array<string, mixed> */
    public function getResult(): array
    {
        $result = $this->result !== null ? json_decode($this->result, true) : null;

        return is_array($result) ? $result : [];
    }

    /** @param array<string, mixed> $result */
    public function setResult(array $result): static
    {
        $this->result = $result !== [] ? (string) json_encode($result, JSON_UNESCAPED_UNICODE) : null;

        return $this;
    }

    public function getMadeAtMs(): int
    {
        return (int) $this->madeAtMs;
    }

    public function setMadeAtMs(int $madeAtMs): static
    {
        $this->madeAtMs = $madeAtMs;

        return $this;
    }
}
