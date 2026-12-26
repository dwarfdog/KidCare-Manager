<?php

namespace App\Entity;

use App\Repository\CourseChainRepository;
use App\Service\Course\CourseChains;
use App\Service\Course\CourseTextKey;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Enseigne ("Auchan", "Lidl"): elle porte le logo affiche a cote des prix. Un magasin lui est rattache
 * par le nom de son enseigne (App\Service\Course\CourseChains::key), sans cle etrangere: "Auchan" et
 * "Auchan Drive" sont deux magasins de la meme enseigne.
 */
#[ORM\Entity(repositoryClass: CourseChainRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_COURSE_CHAIN_USER_KEY', columns: ['user_id', 'name_key'])]
class CourseChain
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

    #[ORM\Column(name: 'encrypted_name', type: 'encrypted_name', length: 2048, nullable: true)]
    private string $name = '';

    /** Identifiant public du logo (App\Entity\CoursePicture). */
    #[ORM\Column(length: 26, nullable: true)]
    private ?string $pictureRef = null;

    /** Derniere recherche du logo sur Wikimedia, qu'elle ait abouti ou non. */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $logoCheckedAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $createdAt;

    /** Empreinte de la cle de l'enseigne: une seule fiche par enseigne. */
    #[ORM\Column(name: 'name_key', length: 64, nullable: true)]
    private ?string $textKey = null;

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

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = mb_substr(trim($name), 0, 120);

        return $this;
    }

    public function getChainKey(): string
    {
        return CourseChains::fold($this->name);
    }

    /** Cle de la fiche qui porterait ce nom, coupe a la longueur gardee. */
    public static function keyOf(string $name): string
    {
        return (new self())->setName($name)->getChainKey();
    }

    public function getPictureRef(): ?string
    {
        return $this->pictureRef;
    }

    public function setPictureRef(?string $pictureRef): static
    {
        $this->pictureRef = $pictureRef;

        return $this;
    }

    public function getLogoCheckedAt(): ?\DateTimeInterface
    {
        return $this->logoCheckedAt;
    }

    public function markLogoChecked(): static
    {
        $this->logoCheckedAt = new \DateTime();

        return $this;
    }

    /** Remet l'empreinte en accord avec le texte (App\EventListener\CourseTextKeyListener); vrai si elle change. */
    public function refreshTextKey(CourseTextKey $keys): bool
    {
        $before = $this->textKey;
        $this->textKey = $keys->of($this->user?->getId() ?? throw new \LogicException('Le compte doit etre enregistre avant ses fiches: leur empreinte depend de lui.'), CourseTextKey::CHAIN, $this->getChainKey());

        return $this->textKey !== $before;
    }
}
