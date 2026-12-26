<?php

namespace App\Controller;

use App\Entity\CourseStore;
use App\Form\CourseStoreType;
use App\Repository\CourseStoreRepository;
use App\Service\Course\CourseOrder;
use App\Service\Course\CourseProductPriceAnalyticsService;
use App\Service\Course\CourseStoreManager;
use App\Service\FrenchCount;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Magasins: liste, page d'un magasin (ce qui y a ete achete), creation, modification, fusion, magasin
 * d'habitude et archivage. La recherche des magasins du secteur est dans CourseExternalController.
 */
#[Route('/courses', name: 'app_courses_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
class CourseStoreController extends AbstractCourseController
{
    #[Route('/stores', name: 'stores', methods: ['GET'])]
    public function stores(CourseStoreRepository $storeRepository, CourseStoreManager $storeManager, \App\Service\Course\CourseChainRegistry $chainRegistry, \App\Service\Course\CourseStoreDeduplicator $deduplicator): Response
    {
        $stores = $this->sortedStores($storeRepository);
        // L'enseigne de chaque magasin (celle qui porte le logo): "Auchan" pour l'hypermarche comme pour son Drive.
        $chains = $chainRegistry->sync($this->getUser());
        $storeChains = [];
        $chainStores = [];
        foreach ($stores as $store) {
            $key = \App\Entity\CourseChain::keyOf(\App\Service\Course\CourseChains::of($store, $storeManager->name($store)));
            $storeChains[$store->getId()] = $chains[$key] ?? null;
            $chainStores[$key] = ($chainStores[$key] ?? 0) + 1;
        }

        return $this->render('courses/stores.html.twig', [
            'stores' => $stores,
            'storeManager' => $storeManager,
            'chains' => array_filter($chains, static fn (string $key): bool => isset($chainStores[$key]), ARRAY_FILTER_USE_KEY),
            'chainStores' => $chainStores,
            'storeChains' => $storeChains,
            'duplicates' => $deduplicator->plan($this->getUser()),
        ]);
    }

    /**
     * Tout ce dont le prix est connu dans un magasin (achat, prix vu en rayon, web, offre): dernier prix de chaque produit, et comparaison avec les autres
     * magasins.
     */
    #[Route('/stores/{publicId}', name: 'store_show', requirements: ['publicId' => '[0-9A-HJKMNP-TV-Z]{26}'], methods: ['GET'])]
    public function storeShow(string $publicId, CourseStoreRepository $storeRepository, CourseStoreManager $storeManager, CourseProductPriceAnalyticsService $analytics, \App\Service\Course\CourseChainRegistry $chainRegistry, \App\Service\Course\CourseCatalog $catalog): Response
    {
        $store = $this->storeOr404($publicId, $storeRepository);
        $storeName = $storeManager->name($store);

        $rows = $analytics->storeCatalog($this->getUser(), $store);
        // Familles des articles de ce magasin, dans l'ordre du catalogue; « Sans famille » en dernier.
        $families = CourseOrder::sort(array_filter(array_unique(array_column($rows, 'category'))), static fn (string $name): string => $name);
        if (in_array(null, array_column($rows, 'category'), true)) {
            $families[] = 'Sans famille';
        }

        return $this->render('courses/store_show.html.twig', [
            'store' => $store,
            'storeName' => $storeName,
            // La meme enseigne que dans la liste des magasins ("Auchan" pour l'hypermarche comme pour son Drive).
            'chain' => $chainRegistry->sync($this->getUser())[\App\Entity\CourseChain::keyOf(\App\Service\Course\CourseChains::of($store, $storeName))] ?? null,
            'rows' => $rows,
            'families' => $families,
            'searchTexts' => $catalog->searchIndex($this->getUser()),
        ]);
    }

    #[Route('/stores/new', name: 'store_new', methods: ['GET', 'POST'])]
    public function storeNew(Request $request, CourseStoreManager $storeManager, EntityManagerInterface $entityManager): Response
    {
        $form = $this->createForm(CourseStoreType::class, ['country' => 'FR', 'usual' => true]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $storeManager->save($this->getUser(), new CourseStore(), $form->getData());
            $entityManager->flush();
            $this->addFlash('success', 'Le magasin a été créé.');

            return $this->redirectToRoute('app_courses_stores');
        }

        return $this->render('courses/store_form.html.twig', ['title' => 'Nouveau magasin', 'form' => $form]);
    }

    #[Route('/stores/{publicId}/edit', name: 'store_edit', methods: ['GET', 'POST'])]
    public function storeEdit(string $publicId, Request $request, CourseStoreRepository $storeRepository, CourseStoreManager $storeManager, EntityManagerInterface $entityManager): Response
    {
        $store = $this->storeOr404($publicId, $storeRepository);
        $form = $this->createForm(CourseStoreType::class, [
            'name' => $storeManager->name($store),
            'chain' => $store->getChain(),
            'address' => $storeManager->address($store),
            'country' => $store->getCountry(),
            'usual' => $store->isUsual(),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $storeManager->save($this->getUser(), $store, $form->getData());
            $entityManager->flush();
            $this->addFlash('success', 'Le magasin a été modifié.');

            return $this->redirectToRoute('app_courses_stores');
        }

        return $this->render('courses/store_form.html.twig', [
            'title' => 'Modifier le magasin',
            'form' => $form,
            'store' => $store,
            'others' => array_values(array_filter($this->sortedStores($storeRepository), static fn (CourseStore $other): bool => $other !== $store)),
            'storeManager' => $storeManager,
        ]);
    }

    /** Fusionne ce magasin dans un autre: ses tickets, ses offres et ses libelles appris passent a l'autre. */
    #[Route('/stores/{publicId}/merge', name: 'store_merge', methods: ['POST'])]
    public function storeMerge(string $publicId, Request $request, CourseStoreRepository $storeRepository, CourseStoreManager $storeManager, EntityManagerInterface $entityManager): Response
    {
        $store = $this->storeOr404($publicId, $storeRepository);
        if (!$this->isCsrfTokenValid('courses_store_merge_' . $store->getPublicId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $target = $storeRepository->findOneForUserByPublicId($this->getUser(), (string) $request->request->get('target'));
        if ($target === null || $target === $store || $target->isArchived()) {
            $this->addFlash('error', 'Choisissez le magasin à garder.');

            return $this->redirectToRoute('app_courses_store_edit', ['publicId' => $store->getPublicId()]);
        }
        $moved = $storeManager->merge($this->getUser(), $store, $target);
        $entityManager->flush();
        $this->addFlash('success', FrenchCount::format('« %s » est fusionné dans « %s » : %d ticket(s) repris. Les prochains tickets portant cet en-tête iront au magasin gardé.', $storeManager->name($store), $storeManager->name($target), $moved));

        return $this->redirectToRoute('app_courses_store_show', ['publicId' => $target->getPublicId()]);
    }

    /** Bascule "magasin d'habitude": seuls ceux-la entrent dans le calcul des listes de courses. */
    #[Route('/stores/{publicId}/usual', name: 'store_usual', methods: ['POST'])]
    public function storeUsual(string $publicId, Request $request, CourseStoreRepository $storeRepository, EntityManagerInterface $entityManager): Response
    {
        if (!$this->isCsrfTokenValid('courses_store_usual_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $store = $this->storeOr404($publicId, $storeRepository);
        $store->setUsual(!$store->isUsual());
        $entityManager->flush();

        return $this->redirectToRoute('app_courses_stores');
    }

    #[Route('/stores/{publicId}/archive', name: 'store_archive', methods: ['POST'])]
    public function storeArchive(string $publicId, Request $request, CourseStoreRepository $storeRepository, CourseStoreManager $storeManager, EntityManagerInterface $entityManager): Response
    {
        if (!$this->isCsrfTokenValid('courses_store_archive_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }

        $storeManager->archive($this->getUser(), $this->storeOr404($publicId, $storeRepository));
        $entityManager->flush();
        $this->addFlash('warning', 'Le magasin a été archivé.');

        return $this->redirectToRoute('app_courses_stores');
    }

    private function storeOr404(string $publicId, CourseStoreRepository $repository): CourseStore
    {
        $store = $repository->findOneForUserByPublicId($this->getUser(), $publicId);
        if (!$store instanceof CourseStore) {
            throw $this->createNotFoundException();
        }

        return $store;
    }
}
