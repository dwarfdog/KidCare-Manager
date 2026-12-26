<?php

namespace App\Entity;

use App\Repository\CourseLabelReadingRepository;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Une etiquette de rayon photographiee sans reseau, lue a l'arrivee, qui attend la validation de l'utilisateur
 * (ecran « Prix d'étiquettes à valider »). Ici, seulement ce qui y a ete lu; la photo n'est gardee, a part, que
 * si aucun prix n'a ete lu (CourseLabelPhotoStore). La ligne est
 * supprimee des que l'utilisateur a enregistre le prix ou ecarte la lecture.
 */
#[ORM\Entity(repositoryClass: CourseLabelReadingRepository::class)]
class CourseLabelReading
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 26, unique: true)]
    private string $publicId;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private CourseProduct $product;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private CourseStore $store;

    /**
     * Ce que CourseLabelParser a lu.
     *
     * @var array<string, mixed>
     */
    #[ORM\Column(name: 'encrypted_reading', type: 'encrypted_json', nullable: true)]
    private array $reading;

    /** Moment de la photo: c'est la date du prix. */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $takenAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /** @param array<string, mixed> $reading */
    public function __construct(User $user, CourseProduct $product, CourseStore $store, array $reading, \DateTimeImmutable $takenAt)
    {
        $this->publicId = UlidGenerator::generate();
        $this->user = $user;
        $this->product = $product;
        $this->store = $store;
        $this->reading = $reading;
        $this->takenAt = $takenAt;
        $this->createdAt = new \DateTimeImmutable();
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

    public function getProduct(): CourseProduct
    {
        return $this->product;
    }

    public function getStore(): CourseStore
    {
        return $this->store;
    }

    /** @return array<string, mixed> */
    public function getReading(): array
    {
        return $this->reading;
    }

    /** @param array<string, mixed> $reading la relecture demandee a Claude */
    public function replaceReading(array $reading): void
    {
        $this->reading = $reading + array_intersect_key($this->reading, ['own' => true]);
    }

    /**
     * Ce que le prix garde de l'article photographie, reuni a un autre depuis (CourseProductManager::ownContent()).
     * Apres une suite de reunions, c'est toujours celui de l'article photographie.
     *
     * @param array<string, mixed> $own
     */
    public function keepOwn(array $own): void
    {
        $this->reading += ['own' => $own];
    }

    /** @return array{quantity: ?float, unit: ?string, count: ?float, sold: string}|null */
    public function getOwn(): ?array
    {
        $own = $this->reading['own'] ?? null;
        if (!is_array($own)) {
            return null;
        }
        $number = static fn (string $name): ?float => is_numeric($own[$name] ?? null) ? (float) $own[$name] : null;

        return ['quantity' => $number('quantity'), 'unit' => is_string($own['unit'] ?? null) ? $own['unit'] : null, 'count' => $number('count'), 'sold' => is_string($own['sold'] ?? null) ? $own['sold'] : CourseProduct::UNIT_PIECE];
    }

    public function getTakenAt(): \DateTimeImmutable
    {
        return $this->takenAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
