<?php

namespace App\Controller;

use App\Entity\CourseProduct;
use App\Entity\CourseStore;
use App\Repository\CourseProductRepository;
use App\Repository\CourseStoreRepository;
use App\Service\Course\CourseArticles;
use App\Service\Course\CourseOrder;
use App\Service\Course\CourseStoreManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;

/**
 * Ce que les ecrans des tickets, des magasins et des produits ont en commun: les produits et les magasins
 * du compte, ranges par ordre alphabetique du nom montre a l'ecran.
 */
abstract class AbstractCourseController extends AbstractController
{
    public function __construct(
        private readonly CourseArticles $articleNames,
        private readonly CourseStoreManager $storeNames,
    ) {
    }

    /** @return CourseProduct[] produits actifs, par ordre alphabetique */
    protected function sortedProducts(CourseProductRepository $repository): array
    {
        return CourseOrder::sort($repository->findActiveForUser($this->getUser()), fn (CourseProduct $product): string => $this->articleNames->label($product));
    }

    /** @return CourseStore[] magasins actifs, par ordre alphabetique */
    protected function sortedStores(CourseStoreRepository $repository): array
    {
        return CourseOrder::sort($repository->findActiveForUser($this->getUser()), fn (CourseStore $store): string => $this->storeNames->name($store));
    }
}
