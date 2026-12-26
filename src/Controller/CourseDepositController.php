<?php

namespace App\Controller;

use App\Repository\CourseProductRepository;
use App\Service\Course\CourseArticles;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseDeposits;
use App\Service\Course\CourseNumbers;
use App\Service\Course\CoursePriceChecks;
use App\Service\Course\CourseProductManager;
use App\Service\Course\CourseTypedContent;
use App\Service\RequestText;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * « Consignes à valider », la troisieme liste de « Articles à compléter »: les articles suivis d'une ligne de consigne
 * sur un ticket (App\Service\Course\CourseDeposits). L'utilisateur donne la consigne, ou dit qu'il n'y en a pas:
 * l'article quitte alors la liste.
 */
#[Route('/courses/complete/deposits', name: 'app_courses_complete_deposits')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class CourseDepositController extends AbstractController
{
    #[Route('', name: '', methods: ['GET', 'POST'])]
    public function index(Request $request, CourseDeposits $deposits, CourseCatalog $catalog, CoursePriceChecks $checks, CourseProductRepository $products, CourseProductManager $productManager, CourseArticles $articles, EntityManagerInterface $entityManager): Response
    {
        $user = $this->getUser();
        $refused = [];
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid(CourseShopController::CSRF, (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException('Jeton de sécurité invalide : rechargez la page.');
            }
            $saved = 0;
            foreach ($request->request->all('rows') as $publicId => $row) {
                $typed = is_array($row) && is_string($row['deposit'] ?? null) ? trim($row['deposit']) : '';
                $product = $typed !== '' ? $products->findOneForUserByPublicId($user, (string) $publicId) : null;
                if ($product === null || $product->isArchived()) {
                    continue;
                }
                $amount = CourseNumbers::tryParse($typed);
                if ($amount === null || $amount < 0 || $amount >= 1000) {
                    $refused[$product->getPublicId()] = CourseTypedContent::named($articles->label($product), $typed);
                    continue;
                }
                $saved += $productManager->applyDeposit($product, $amount) ? 1 : 0;
            }
            $entityManager->flush();
            if ($saved > 0) {
                $this->addFlash('success', $saved > 1 ? $saved . ' consignes enregistrées.' : '1 consigne enregistrée.');
            }
            if ($refused !== []) {
                $this->addFlash('warning', (count($refused) > 1 ? count($refused) . ' montants n\'ont pas été compris' : '1 montant n\'a pas été compris') . ' : ' . implode(', ', $refused) . '. Indiquez un nombre, 0 s\'il n\'y a pas de consigne.');
            } elseif ($saved === 0) {
                $this->addFlash('warning', 'Rien à enregistrer : aucun montant indiqué.');
            }

            if ($refused === []) {
                return $this->redirectToRoute('app_courses_complete_deposits');
            }
        }

        $entries = $catalog->build($user)['entries'];
        $missing = 0;
        $places = [];
        foreach ($entries as $entry) {
            $missing += $entry['missing'];
            foreach ($entry['articles'] as $article) {
                $places[$article['id']] = ['entry' => $entry, 'article' => $article];
            }
        }
        $rows = [];
        foreach ($deposits->proposals($user) as $proposal) {
            $place = $places[$proposal['product']->getPublicId()] ?? null;
            if ($place !== null) {
                $rows[] = $place + ['proposal' => $proposal];
            }
        }

        return $this->render('courses/deposit_checks.html.twig', ['rows' => $rows, 'typed' => array_intersect_key(array_map(static fn (mixed $row): string => is_array($row) ? RequestText::of($row['deposit'] ?? null) : '', $request->request->all('rows')), $refused), 'missing' => $missing, 'checks' => count($checks->rows($user))]);
    }
}
