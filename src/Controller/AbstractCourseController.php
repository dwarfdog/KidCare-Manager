<?php

namespace App\Controller;

use App\Entity\CourseProduct;
use App\Entity\CourseStore;
use App\Repository\CourseProductRepository;
use App\Repository\CourseStoreRepository;
use App\Service\BankNaturalSorter;
use App\Service\Course\CourseProductManager;
use App\Service\Course\CourseStoreManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;

/**
 * Ce que les ecrans des tickets, des magasins et des produits ont en commun: les produits et les magasins
 * de l'utilisateur, ranges par ordre alphabetique de leur nom dechiffre.
 */
abstract class AbstractCourseController extends AbstractController
{
    public function __construct(
        private readonly BankNaturalSorter $sorter,
        private readonly CourseProductManager $productNames,
        private readonly CourseStoreManager $storeNames,
    ) {
    }

    /** @return CourseProduct[] produits actifs, par ordre alphabetique */
    protected function sortedProducts(CourseProductRepository $repository): array
    {
        return $this->sorter->sort($repository->findActiveForUser($this->getUser()), fn (CourseProduct $product): string => $this->productNames->name($product));
    }

    /** @return CourseStore[] magasins actifs, par ordre alphabetique */
    protected function sortedStores(CourseStoreRepository $repository): array
    {
        return $this->sorter->sort($repository->findActiveForUser($this->getUser()), fn (CourseStore $store): string => $this->storeNames->name($store));
    }
}
