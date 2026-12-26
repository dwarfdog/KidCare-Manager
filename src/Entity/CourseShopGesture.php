<?php

namespace App\Entity;

use App\Repository\CourseShopGestureRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Un geste recu sur une liste de courses (coche, quantite, ajout, retrait...), fait en ligne ou rejoue
 * apres un passage sans reseau. Deux roles: un geste deja recu n'est jamais applique deux fois
 * ($gestureId, fabrique par l'appareil), et quand deux appareils ont touche le meme article, le geste le
 * plus recent ($madeAtMs, heure du geste a l'horloge du serveur, en millisecondes) l'emporte. Garde 30 jours.
 */
#[ORM\Entity(repositoryClass: CourseShopGestureRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_COURSE_SHOP_GESTURE', fields: ['user', 'gestureId'])]
#[ORM\Index(columns: ['shopping_list_id', 'item_public_id'], name: 'IDX_COURSE_SHOP_GESTURE_ITEM')]
class CourseShopGesture
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $user = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?CourseShoppingList $shoppingList = null;

    #[ORM\Column(length: 40)]
    private string $gestureId = '';

    /** Ligne visee; elle peut avoir disparu depuis, d'ou l'identifiant public et non un lien. */
    #[ORM\Column(length: 26, nullable: true)]
    private ?string $itemPublicId = null;

    #[ORM\Column(length: 10)]
    private string $op = '';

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

    public function getShoppingList(): ?CourseShoppingList
    {
        return $this->shoppingList;
    }

    public function setShoppingList(CourseShoppingList $shoppingList): static
    {
        $this->shoppingList = $shoppingList;

        return $this;
    }

    public function getGestureId(): string
    {
        return $this->gestureId;
    }

    public function setGestureId(string $gestureId): static
    {
        $this->gestureId = substr($gestureId, 0, 40);

        return $this;
    }

    public function getItemPublicId(): ?string
    {
        return $this->itemPublicId;
    }

    public function setItemPublicId(?string $itemPublicId): static
    {
        $this->itemPublicId = $itemPublicId;

        return $this;
    }

    public function getOp(): string
    {
        return $this->op;
    }

    public function setOp(string $op): static
    {
        $this->op = substr($op, 0, 10);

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
