<?php

namespace App\Controller;

use App\Entity\CourseShoppingList;
use App\Entity\CourseShoppingListItem;
use App\Form\CourseShoppingListType;
use App\Repository\CourseShoppingListRepository;
use App\Service\Course\CourseBudgetStatus;
use App\Service\Course\CourseListAsShown;
use App\Service\Course\CourseListWrite;
use App\Service\Course\CourseShopListEditor;
use App\Service\Course\CourseStatisticsService;
use App\Service\RequestText;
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
    public function index(Request $request, CourseStatisticsService $statistics, CourseBudgetStatus $budget): Response
    {
        $user = $this->getUser();
        // Une periode passee (« ?periode=2026-11 », cle de BankPayPeriods); absente ou illisible: celle en cours.
        $asked = (string) $request->query->get('periode', '');
        $dashboard = $statistics->dashboard($user, preg_match('/^20\d{2}-(?:0[1-9]|1[0-2])$/', $asked) === 1 ? $asked : null);
        $status = $budget->status($user, $dashboard['periodKey']);

        return $this->render('courses/index.html.twig', [
            'dashboard' => $dashboard,
            'budget' => $status,
            // Un objectif existe, ou a existe: les periodes passees se consultent.
            'budgetKnown' => $budget->inForce($user) !== null,
            'bankBudgets' => $status !== null ? $budget->bankBudgetNames($user) : [],
        ]);
    }

    #[Route('/shopping-lists', name: 'shopping_lists', methods: ['GET'])]
    public function shoppingLists(CourseShoppingListRepository $shoppingListRepository): Response
    {
        $lists = $shoppingListRepository->findActiveForUser($this->getUser());

        return $this->render('courses/shopping_lists.html.twig', [
            'lists' => $lists,
            // Chaque liste telle que la page la montre, jointe a « Archiver ».
            'shown' => array_map(static fn (CourseShoppingList $list): string => json_encode(CourseListAsShown::of($list), JSON_THROW_ON_ERROR), $lists),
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

    /**
     * « base »: la liste telle que la page la montrait (CourseListAsShown). Changee depuis, elle n'est pas archivee, et le
     * message nomme les lignes ajoutees. Sans « base » (page chargee avant une mise a jour), elle est archivee.
     */
    #[Route('/shopping-lists/{publicId}/archive', name: 'shopping_list_archive', methods: ['POST'])]
    #[CourseListWrite]
    public function shoppingListArchive(string $publicId, Request $request, CourseShoppingListRepository $shoppingListRepository, EntityManagerInterface $entityManager, CourseShopListEditor $editor): Response
    {
        if (!$this->isCsrfTokenValid('courses_list_archive_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }

        $list = $this->shoppingListOr404($publicId, $shoppingListRepository);
        $base = json_decode(RequestText::of($request->request->all()['base'] ?? null), true);
        if (is_array($base) && ($base['version'] ?? null) !== $list->getVersion() && !CourseListAsShown::same($list, $base)) {
            $names = array_values(array_unique(array_map(static fn (CourseShoppingListItem $item): string => '« ' . $editor->name($item) . ' »', CourseListAsShown::added($list, $base))));
            $last = array_pop($names);
            $added = $last === null ? '' : ($names === [] ? ' Ajouté depuis : ' . $last . '.' : ' Ajoutés depuis : ' . implode(', ', $names) . ' et ' . $last . '.');
            $this->addFlash('warning', sprintf('« %s » n\'a pas été archivée : elle a changé depuis l\'affichage de cette page.%s Vérifiez-la, puis archivez-la de nouveau si vous le souhaitez.', $list->getName(), $added));

            return $this->redirectToRoute('app_courses_shopping_lists');
        }
        $list->archive();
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
