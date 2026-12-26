<?php

namespace App\Entity;

use App\Repository\CourseLineHintRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Ce que Claude a propose pour un libelle de ticket qu'aucun article du catalogue ne reconnait: type de produit,
 * marque, precision, contenu, famille. Garde par compte, enseigne et libelle (son empreinte), pour que le meme
 * libelle ne soit jamais redemande; un libelle que Claude n'a pas su identifier est garde aussi.
 * L'indice n'est qu'une proposition montree a la relecture: il n'est jamais applique sans que l'utilisateur
 * le reprenne (App\Service\Course\Recognition\CourseHintLineRecognizer).
 * Le contenu de l'indice est un texte libre: il est chiffre comme tous les textes libres de l'application.
 */
#[ORM\Entity(repositoryClass: CourseLineHintRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_COURSE_LINE_HINT_LABEL', columns: ['user_id', 'hint_key'])]
class CourseLineHint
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

    /**
     * Empreinte de l'enseigne et du libelle ensemble (App\Service\Course\CourseTextKey::ofHint()): ni l'une ni l'autre
     * n'est lisible.
     */
    #[ORM\Column(length: 64, nullable: true)]
    private string $hintKey = '';

    /**
     * JSON chiffre: type, brand, precision, quantity, unit, count, family, confidence, model, date; « unknown » quand
     * Claude n'a pas su.
     */
    #[ORM\Column(type: Types::TEXT)]
    private string $encryptedHint = '';

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $createdAt;

    public function __construct()
    {
        $this->publicId = UlidGenerator::generate();
        $this->createdAt = new \DateTime();
    }

    /**
     * Empreinte d'un libelle de ticket: elle sert pendant le travail; en base, seule l'empreinte avec cle (hintKey) est
     * gardee.
     */
    public static function hash(string $label): string
    {
        return hash('sha256', CourseStoreAlias::normalize($label));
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

    public function getHintKey(): string
    {
        return $this->hintKey;
    }

    public function setHintKey(string $hintKey): static
    {
        $this->hintKey = $hintKey;

        return $this;
    }

    public function getEncryptedHint(): string
    {
        return $this->encryptedHint;
    }

    public function setEncryptedHint(string $encryptedHint): static
    {
        $this->encryptedHint = $encryptedHint;

        return $this;
    }

    public function getCreatedAt(): \DateTimeInterface
    {
        return $this->createdAt;
    }
}
