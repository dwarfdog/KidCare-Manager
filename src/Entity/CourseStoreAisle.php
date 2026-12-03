<?php

namespace App\Entity;

use App\Repository\CourseStoreAisleRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Ordre des rayons d'un magasin, appris des coches faites en mode « Au magasin »: pour une famille, le
 * rang moyen auquel elle est cochee pour la premiere fois pendant un passage, et le nombre de passages.
 * $lastList est la liste du dernier passage compte: une famille n'est comptee qu'une fois par passage.
 */
#[ORM\Entity(repositoryClass: CourseStoreAisleRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_COURSE_STORE_AISLE', fields: ['store', 'category'])]
class CourseStoreAisle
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
    private ?CourseStore $store = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?CourseCategory $category = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?CourseShoppingList $lastList = null;

    /** Rang moyen de la famille dans le magasin (0 = cochee en premier). */
    #[ORM\Column(type: Types::DECIMAL, precision: 8, scale: 3, options: ['default' => '0.000'])]
    private string $rankAverage = '0.000';

    #[ORM\Column(options: ['default' => 0])]
    private int $passes = 0;

    #[ORM\Column(type: Types::DATETIME_MUTABLE)]
    private \DateTimeInterface $updatedAt;

    public function __construct()
    {
        $this->updatedAt = new \DateTime();
    }

    public function getId(): ?int
    {
        return $this->id;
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

    public function getStore(): ?CourseStore
    {
        return $this->store;
    }

    public function setStore(CourseStore $store): static
    {
        $this->store = $store;

        return $this;
    }

    public function getCategory(): ?CourseCategory
    {
        return $this->category;
    }

    public function setCategory(CourseCategory $category): static
    {
        $this->category = $category;

        return $this;
    }

    public function getLastList(): ?CourseShoppingList
    {
        return $this->lastList;
    }

    public function getRankAverage(): float
    {
        return (float) $this->rankAverage;
    }

    public function getPasses(): int
    {
        return $this->passes;
    }

    /** Compte un passage de plus: la famille a ete cochee au rang $rank pendant les courses de $list. */
    public function countPass(CourseShoppingList $list, int $rank): static
    {
        $this->rankAverage = number_format(($this->getRankAverage() * $this->passes + max(0, $rank)) / ($this->passes + 1), 3, '.', '');
        ++$this->passes;
        $this->lastList = $list;
        $this->updatedAt = new \DateTime();

        return $this;
    }
}
