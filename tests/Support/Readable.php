<?php

namespace App\Tests\Support;

use Doctrine\Persistence\ObjectRepository;

/** Retrouve une fiche par un texte que la base garde chiffre: une recherche SQL sur ce texte ne trouve jamais rien. */
final class Readable
{
    /**
     * @template T of object
     *
     * @param ObjectRepository<T>  $repository
     * @param array<string, mixed> $criteria   criteres restes lisibles
     *
     * @return T|null
     */
    public static function one(ObjectRepository $repository, string $property, string $text, array $criteria = []): ?object
    {
        foreach ($repository->findBy($criteria) as $entity) {
            if ($entity->{'get' . ucfirst($property)}() === $text) {
                return $entity;
            }
        }

        return null;
    }
}
