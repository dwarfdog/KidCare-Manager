<?php

namespace App\Entity;

use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Une demande d'un rangement complet par lot: les articles d'une famille, ou d'un morceau de grande famille. Un morceau
 * n'est envoye qu'apres la reponse du precedent, dont il reprend les types de produit.
 */
#[ORM\Entity]
class CourseTidyRequest
{
    /** Attend son tour: le morceau precedent de sa famille, ou de la place sur le budget. */
    public const STATUS_PLANNED = 'planned';
    /** Note juste avant l'envoi: une demande restee la a pu partir sans que son lot soit connu. */
    public const STATUS_SENDING = 'sending';
    public const STATUS_SENT = 'sent';
    public const STATUS_APPLIED = 'applied';
    /** Declinee par Claude, et par le second modele quand il y en a un. */
    public const STATUS_REFUSED = 'refused';
    /** Refusee ou en erreur chez Anthropic, reponse inutilisable, ou budget insuffisant: voir getError(). */
    public const STATUS_FAILED = 'failed';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_CANCELLED = 'canceled';
    /** Lot parti, ou perdu, sans reponse possible: son cout reel est inconnu. */
    public const STATUS_LOST = 'lost';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 26, unique: true)]
    private string $publicId;

    #[ORM\ManyToOne(inversedBy: 'requests')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private CourseTidyRun $run;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?CourseCategory $category;

    /** La ligne de budget de l'envoi en cours, ou du dernier. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?CourseAiUsage $aiUsage = null;

    /** Rang du morceau dans sa famille, a partir de 1. */
    #[ORM\Column(type: Types::SMALLINT)]
    private int $part;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $parts;

    /**
     * Articles demandes (course_product.id); une fois la demande envoyee, dans l'ordre ou elle les nomme (a1, a2...).
     *
     * @var list<int>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $products;

    #[ORM\Column(length: 40)]
    private string $model;

    #[ORM\Column(length: 10)]
    private string $status = self::STATUS_PLANNED;

    /** Second envoi, a un autre modele, d'une demande declinee par le premier. */
    #[ORM\Column(options: ['default' => false])]
    private bool $resent = false;

    /** Identifiant du lot chez Anthropic. */
    #[ORM\Column(length: 80, nullable: true)]
    private ?string $batchId = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $sentAt = null;

    /** Cout reel de tous ses envois, en dollars. */
    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 4, options: ['default' => '0.0000'])]
    private string $paid = '0.0000';

    /** Types de produit rendus par Claude, chiffres: ils sont donnes au morceau suivant de la famille. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $encryptedTypes = null;

    /** Ce que le rangement signale sans rien changer (famille suggeree, a voir), chiffre. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $encryptedNotes = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $error = null;

    /** @param list<int> $products */
    public function __construct(CourseTidyRun $run, CourseCategory $category, int $part, int $parts, array $products, string $model)
    {
        $this->publicId = UlidGenerator::generate();
        $this->run = $run;
        $this->category = $category;
        $this->part = $part;
        $this->parts = $parts;
        $this->products = $products;
        $this->model = $model;
        $run->getRequests()->add($this);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    /** Identifiant de la demande dans son lot. */
    public function getPublicId(): string
    {
        return $this->publicId;
    }

    public function getRun(): CourseTidyRun
    {
        return $this->run;
    }

    public function getCategory(): ?CourseCategory
    {
        return $this->category;
    }

    public function getAiUsage(): ?CourseAiUsage
    {
        return $this->aiUsage;
    }

    public function getPart(): int
    {
        return $this->part;
    }

    public function getParts(): int
    {
        return $this->parts;
    }

    /** @return list<int> */
    public function getProducts(): array
    {
        return $this->products;
    }

    public function getModel(): string
    {
        return $this->model;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    /** Vrai quand plus rien n'est attendu pour cette demande. */
    public function isSettled(): bool
    {
        return !in_array($this->status, [self::STATUS_PLANNED, self::STATUS_SENDING, self::STATUS_SENT], true);
    }

    public function settle(string $status, ?string $error = null): void
    {
        $this->status = $status;
        $this->error = $error !== null ? mb_substr($error, 0, 500) : null;
    }

    /**
     * La demande va partir: ce qu'elle nomme et sa ligne de budget sont notes avant l'envoi.
     *
     * @param list<int> $products
     */
    public function sending(array $products, CourseAiUsage $usage): void
    {
        $this->products = $products;
        $this->aiUsage = $usage;
        $this->status = self::STATUS_SENDING;
        $this->sentAt = new \DateTimeImmutable();
        $this->batchId = null;
    }

    /** L'envoi n'a pas ete recu (service sature, reseau): elle attend le prochain passage. */
    public function postpone(): void
    {
        $this->status = self::STATUS_PLANNED;
        $this->sentAt = null;
    }

    public function sent(string $batchId): void
    {
        $this->status = self::STATUS_SENT;
        $this->batchId = $batchId;
    }

    /** Declinee: elle repart une fois, au prochain lot, a un autre modele. */
    public function resend(string $model): void
    {
        $this->resent = true;
        $this->model = $model;
        $this->status = self::STATUS_PLANNED;
    }

    public function isResent(): bool
    {
        return $this->resent;
    }

    public function getBatchId(): ?string
    {
        return $this->batchId;
    }

    public function getSentAt(): ?\DateTimeImmutable
    {
        return $this->sentAt;
    }

    public function getPaid(): float
    {
        return (float) $this->paid;
    }

    public function pay(float $dollars): void
    {
        $this->paid = number_format((float) $this->paid + $dollars, 4, '.', '');
    }

    public function getEncryptedTypes(): ?string
    {
        return $this->encryptedTypes;
    }

    public function setEncryptedTypes(?string $encryptedTypes): static
    {
        $this->encryptedTypes = $encryptedTypes;

        return $this;
    }

    public function getEncryptedNotes(): ?string
    {
        return $this->encryptedNotes;
    }

    public function setEncryptedNotes(?string $encryptedNotes): static
    {
        $this->encryptedNotes = $encryptedNotes;

        return $this;
    }

    public function getError(): ?string
    {
        return $this->error;
    }
}
