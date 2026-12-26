<?php

namespace App\Entity;

use App\Repository\CourseOfflineConflictRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Ce qu'une action faite sans reseau n'a pas pu faire toute seule, et qui attend une resolution sur l'ecran
 * « Conflits » (visible depuis tous ses appareils):
 *  - KIND_FIELD: le meme reglage a ete change sur l'appareil et sur le serveur; rien n'est ecrase;
 *  - KIND_DELETED: l'appareil a modifie ce qui a ete supprime (ou archive) entre-temps sur le serveur;
 *  - KIND_EDITED: l'appareil a supprime ce qui a ete modifie entre-temps sur le serveur;
 *  - KIND_REJECTED: l'action a ete refusee par les regles de saisie (la raison est dite); elle reste
 *    affichee jusqu'a ce que l'utilisateur l'ait lue;
 *  - KIND_NOTICE: l'action est enregistree, mais une partie de ce qui en depend dans la Banque n'a pas suivi, ou un prix
 *    vu en rayon est alle a l'article ou au magasin garde par une reunion (le message dit quoi); elle reste affichee jusqu'a ce que l'utilisateur l'ait lue.
 * Tout texte de l'utilisateur est chiffre (BankEncryptionService).
 */
#[ORM\Entity(repositoryClass: CourseOfflineConflictRepository::class)]
#[ORM\Index(columns: ['user_id', 'resolved_at'], name: 'IDX_COURSE_OFFLINE_CONFLICT_OPEN')]
class CourseOfflineConflict
{
    public const KIND_FIELD = 'field';
    public const KIND_DELETED = 'deleted';
    public const KIND_EDITED = 'edited';
    public const KIND_REJECTED = 'rejected';
    public const KIND_NOTICE = 'notice';
    /** Ce qui se lit seulement: aucun choix a faire. */
    public const TO_READ = [self::KIND_REJECTED, self::KIND_NOTICE];

    public const TARGET_PRODUCT = 'product';
    public const TARGET_TYPE = 'type';
    public const TARGET_LIST = 'list';
    public const TARGET_SHELF = 'shelf';
    public const TARGET_RECEIPT = 'receipt';

    public const MINE = 'mine';
    public const THEIRS = 'theirs';
    public const DISMISSED = 'dismissed';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 26, unique: true)]
    private string $publicId;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $user = null;

    #[ORM\Column(length: 10)]
    private string $kind = self::KIND_FIELD;

    #[ORM\Column(length: 30)]
    private string $op = '';

    #[ORM\Column(length: 10)]
    private string $targetKind = self::TARGET_PRODUCT;

    /**
     * Identifiant public de ce qui est vise (produit, liste) ou cle de fiche (« g... », « p... »); il peut avoir
     * disparu.
     */
    #[ORM\Column(length: 40, nullable: true)]
    private ?string $targetId = null;

    #[ORM\Column(length: 40)]
    private string $actionId = '';

    /**
     * Le reglage en cause (KIND_FIELD): name, usualName, brand, precision, family, defaultUnit, content, barcode,
     * germanName, compare.
     */
    #[ORM\Column(length: 40, nullable: true)]
    private ?string $field = null;

    /** Nom de ce qui est vise, tel qu'il etait au moment du constat (chiffre). */
    #[ORM\Column(type: Types::TEXT)]
    private string $encryptedLabel = '';

    /** Valeur de l'appareil, lisible (chiffree). */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $encryptedMine = null;

    /** La valeur du serveur au moment du constat, lisible (chiffree). */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $encryptedTheirs = null;

    /** Raison d'un refus, ou precision a montrer (chiffree). */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $encryptedMessage = null;

    /**
     * Donnees necessaires pour appliquer la valeur de l'appareil si elle est choisie: les champs de l'action, en JSON
     * (chiffre).
     */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $encryptedPayload = null;

    /** Heure a laquelle l'action a ete faite sur l'appareil. */
    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $madeAt;

    /** Heure a laquelle le serveur a recu l'action et constate le conflit: sa valeur a ete lue a ce moment-la. */
    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $detectedAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $resolvedAt = null;

    #[ORM\Column(length: 10, nullable: true)]
    private ?string $resolution = null;

    public function __construct()
    {
        $this->publicId = UlidGenerator::generate();
        $this->madeAt = new \DateTime();
        $this->detectedAt = new \DateTime();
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

    public function setUser(User $user): static
    {
        $this->user = $user;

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

    public function getOp(): string
    {
        return $this->op;
    }

    public function setOp(string $op): static
    {
        $this->op = substr($op, 0, 30);

        return $this;
    }

    public function getTargetKind(): string
    {
        return $this->targetKind;
    }

    public function getTargetId(): ?string
    {
        return $this->targetId;
    }

    public function setTarget(string $kind, ?string $id): static
    {
        $this->targetKind = $kind;
        $this->targetId = $id !== null && $id !== '' ? substr($id, 0, 40) : null;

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

    public function getField(): ?string
    {
        return $this->field;
    }

    public function setField(?string $field): static
    {
        $this->field = $field;

        return $this;
    }

    public function getEncryptedLabel(): string
    {
        return $this->encryptedLabel;
    }

    public function setEncryptedLabel(string $encryptedLabel): static
    {
        $this->encryptedLabel = $encryptedLabel;

        return $this;
    }

    public function getEncryptedMine(): ?string
    {
        return $this->encryptedMine;
    }

    public function setEncryptedMine(?string $encryptedMine): static
    {
        $this->encryptedMine = $encryptedMine;

        return $this;
    }

    public function getEncryptedTheirs(): ?string
    {
        return $this->encryptedTheirs;
    }

    public function setEncryptedTheirs(?string $encryptedTheirs): static
    {
        $this->encryptedTheirs = $encryptedTheirs;

        return $this;
    }

    public function getEncryptedMessage(): ?string
    {
        return $this->encryptedMessage;
    }

    public function setEncryptedMessage(?string $encryptedMessage): static
    {
        $this->encryptedMessage = $encryptedMessage;

        return $this;
    }

    public function getEncryptedPayload(): ?string
    {
        return $this->encryptedPayload;
    }

    public function setEncryptedPayload(?string $encryptedPayload): static
    {
        $this->encryptedPayload = $encryptedPayload;

        return $this;
    }

    public function getMadeAt(): \DateTimeInterface
    {
        return $this->madeAt;
    }

    public function setMadeAt(\DateTimeInterface $madeAt): static
    {
        $this->madeAt = $madeAt;

        return $this;
    }

    public function getDetectedAt(): \DateTimeInterface
    {
        return $this->detectedAt;
    }

    public function getResolvedAt(): ?\DateTimeInterface
    {
        return $this->resolvedAt;
    }

    public function getResolution(): ?string
    {
        return $this->resolution;
    }

    public function isOpen(): bool
    {
        return $this->resolvedAt === null;
    }

    public function resolve(string $resolution): static
    {
        $this->resolution = $resolution;
        $this->resolvedAt = new \DateTime();

        return $this;
    }
}
