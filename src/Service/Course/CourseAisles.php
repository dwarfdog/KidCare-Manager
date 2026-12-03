<?php

namespace App\Service\Course;

use App\Entity\CourseShoppingList;
use App\Entity\CourseStoreAisle;
use App\Entity\User;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseStoreAisleRepository;
use App\Repository\CourseStoreRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Ordre des rayons de chaque magasin, appris des coches faites en mode « Au magasin ».
 *
 * Pendant un passage (les courses d'une liste dans un magasin), la premiere coche d'une famille lui donne
 * son rang: 0 pour la premiere famille cochee, 1 pour la suivante... Le rang moyen sur les passages donne
 * l'ordre du magasin. Il ne remplace l'ordre habituel qu'a partir de MIN_PASSES passages pour la famille.
 */
final class CourseAisles
{
    public const MIN_PASSES = 2;

    public function __construct(
        private readonly CourseStoreAisleRepository $aisles,
        private readonly CourseStoreRepository $stores,
        private readonly CourseCategoryRepository $categories,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Une ligne de la famille vient d'etre cochee dans ce magasin. Enregistre aussitot.
     *
     * @return bool vrai quand la coche a compte (premiere de sa famille pendant ce passage)
     */
    public function learn(User $user, CourseShoppingList $list, string $storePublicId, ?string $familyPublicId): bool
    {
        if ($familyPublicId === null || $list->getId() === null) {
            return false;
        }
        $store = $this->stores->findOneForUserByPublicId($user, $storePublicId);
        $family = $this->categories->findOneForUserByPublicId($user, $familyPublicId);
        if ($store === null || $family === null) {
            return false;
        }
        $rank = 0;
        $mine = null;
        foreach ($this->aisles->findBy(['store' => $store]) as $aisle) {
            if ($aisle->getLastList() === $list) {
                ++$rank;
            }
            if ($aisle->getCategory() === $family) {
                $mine = $aisle;
            }
        }
        if ($mine !== null && $mine->getLastList() === $list) {
            return false;
        }
        if ($mine === null) {
            $mine = (new CourseStoreAisle())->setUser($user)->setStore($store)->setCategory($family);
            $this->entityManager->persist($mine);
        }
        $mine->countPass($list, $rank);
        $this->entityManager->flush();

        return true;
    }

    /**
     * @return array<string, list<string>> par identifiant public de magasin, les identifiants publics des
     *         familles dans l'ordre appris; un magasin sans rien d'appris n'y figure pas
     */
    public function orders(User $user): array
    {
        $rows = [];
        foreach ($this->aisles->findBy(['user' => $user]) as $aisle) {
            if ($aisle->getPasses() >= self::MIN_PASSES && $aisle->getStore() !== null && $aisle->getCategory() !== null) {
                $rows[$aisle->getStore()->getPublicId()][] = [$aisle->getRankAverage(), (int) $aisle->getId(), $aisle->getCategory()->getPublicId()];
            }
        }
        $orders = [];
        foreach ($rows as $store => $families) {
            usort($families, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
            $orders[$store] = array_column($families, 2);
        }

        return $orders;
    }
}
