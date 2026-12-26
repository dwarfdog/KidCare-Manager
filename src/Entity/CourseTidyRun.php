<?php

namespace App\Entity;

use App\Repository\CourseTidyRunRepository;
use App\Service\UlidGenerator;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Un rangement complet du catalogue confie a Claude par lot (Message Batches: resultat differe, moitie prix).
 * Ses demandes, une par famille ou par morceau de grande famille, sont des CourseTidyRequest.
 */
#[ORM\Entity(repositoryClass: CourseTidyRunRepository::class)]
class CourseTidyRun
{
    /** Des demandes attendent leur reponse, ou leur tour d'etre envoyees. */
    public const STATUS_WAITING = 'waiting';
    /** Arret demande par l'utilisateur: Anthropic finit ce qui etait commence. */
    public const STATUS_CANCELLING = 'canceling';
    public const STATUS_DONE = 'done';
    public const STATUS_CANCELLED = 'canceled';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 26, unique: true)]
    private string $publicId;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(length: 12)]
    private string $status = self::STATUS_WAITING;

    /**
     * Compteurs du rangement (CourseCatalogueTidier::EMPTY), additionnes a chaque reponse appliquee.
     *
     * @var array<string, int|float>
     */
    #[ORM\Column(type: Types::JSON, options: ['default' => '[]'])]
    private array $summary = [];

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /** Dernier passage de l'application chez Anthropic pour ce rangement. */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $checkedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $endedAt = null;

    /** @var Collection<int, CourseTidyRequest> */
    #[ORM\OneToMany(targetEntity: CourseTidyRequest::class, mappedBy: 'run', cascade: ['persist'])]
    #[ORM\OrderBy(['id' => 'ASC'])]
    private Collection $requests;

    public function __construct(User $user)
    {
        $this->publicId = UlidGenerator::generate();
        $this->user = $user;
        $this->createdAt = new \DateTimeImmutable();
        $this->requests = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPublicId(): string
    {
        return $this->publicId;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [self::STATUS_WAITING, self::STATUS_CANCELLING], true);
    }

    public function cancel(): void
    {
        $this->status = self::STATUS_CANCELLING;
    }

    public function end(): void
    {
        $this->status = $this->status === self::STATUS_CANCELLING ? self::STATUS_CANCELLED : self::STATUS_DONE;
        $this->endedAt = new \DateTimeImmutable();
    }

    /** @return array<string, int|float> */
    public function getSummary(): array
    {
        return $this->summary;
    }

    /** @param array<string, int|float> $summary */
    public function setSummary(array $summary): static
    {
        $this->summary = $summary;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getCheckedAt(): ?\DateTimeImmutable
    {
        return $this->checkedAt;
    }

    public function markChecked(): void
    {
        $this->checkedAt = new \DateTimeImmutable();
    }

    public function getEndedAt(): ?\DateTimeImmutable
    {
        return $this->endedAt;
    }

    /** Vrai quand au moins une demande est chez Anthropic, ou en est revenue. */
    public function hasLeft(): bool
    {
        return $this->requests->exists(static fn (int $key, CourseTidyRequest $request): bool => $request->getBatchId() !== null);
    }

    /** @return Collection<int, CourseTidyRequest> */
    public function getRequests(): Collection
    {
        return $this->requests;
    }
}
