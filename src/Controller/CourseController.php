<?php

namespace App\Controller;

use App\Entity\CourseShoppingList;
use App\Form\CourseShoppingListType;
use App\Repository\CourseShoppingListRepository;
use App\Service\Course\CourseStatisticsService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Ecran « Dépenses » des Courses et listes de courses (creation, archivage). Les tickets sont dans
 * CourseReceiptController, les magasins dans CourseStoreController, les produits dans CourseProductController.
 */
#[Route('/courses', name: 'app_courses_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
class CourseController extends AbstractController
{
    #[Route('/dashboard', name: 'dashboard', methods: ['GET'])]
    public function index(CourseStatisticsService $statistics): Response
    {
        return $this->render('courses/index.html.twig', [
            'dashboard' => $statistics->dashboard($this->getUser()),
        ]);
    }

    #[Route('/shopping-lists', name: 'shopping_lists', methods: ['GET'])]
    public function shoppingLists(CourseShoppingListRepository $shoppingListRepository): Response
    {
        return $this->render('courses/shopping_lists.html.twig', [
            'lists' => $shoppingListRepository->findActiveForUser($this->getUser()),
        ]);
    }

    #[Route('/shopping-lists/new', name: 'shopping_list_new', methods: ['GET', 'POST'])]
    public function shoppingListNew(Request $request, EntityManagerInterface $entityManager): Response
    {
        $list = new CourseShoppingList();
        $form = $this->createForm(CourseShoppingListType::class, $list);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $list->setUser($this->getUser());
            $entityManager->persist($list);
            $entityManager->flush();
            $this->addFlash('success', 'La liste de courses a été créée.');

            return $this->redirectToRoute('app_courses_shopping_list_show', ['publicId' => $list->getPublicId()]);
        }

        return $this->render('courses/shopping_list_form.html.twig', ['form' => $form]);
    }

    #[Route('/shopping-lists/{publicId}/archive', name: 'shopping_list_archive', methods: ['POST'])]
    public function shoppingListArchive(string $publicId, Request $request, CourseShoppingListRepository $shoppingListRepository, EntityManagerInterface $entityManager): Response
    {
        if (!$this->isCsrfTokenValid('courses_list_archive_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }

        $this->shoppingListOr404($publicId, $shoppingListRepository)->archive();
        $entityManager->flush();
        $this->addFlash('warning', 'La liste de courses a été archivée.');

        return $this->redirectToRoute('app_courses_shopping_lists');
    }

    private function shoppingListOr404(string $publicId, CourseShoppingListRepository $repository): CourseShoppingList
    {
        $list = $repository->findOneForUserByPublicId($this->getUser(), $publicId);
        if (!$list instanceof CourseShoppingList) {
            throw $this->createNotFoundException();
        }

        return $list;
    }
}
