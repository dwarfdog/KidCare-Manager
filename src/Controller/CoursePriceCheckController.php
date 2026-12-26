<?php

namespace App\Controller;

use App\Entity\CourseProduct;
use App\Entity\CourseReceiptLine;
use App\Repository\CourseProductRepository;
use App\Service\Course\CourseArticles;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseDeposits;
use App\Service\Course\CoursePriceChecks;
use App\Service\Course\CourseProductManager;
use App\Service\Course\CourseTypedContent;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * « Prix à vérifier », la seconde liste de « Articles à compléter »: les articles dont le prix est tres loin de ceux de
 * leur type, ou bien plus bas dans un autre magasin (App\Service\Course\CoursePriceChecks). L'utilisateur corrige le
 * contenu, ou dit « Ce prix est juste ».
 */
#[Route('/courses/complete/prices', name: 'app_courses_complete_prices')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class CoursePriceCheckController extends AbstractController
{
    public function __construct(
        private readonly CourseCatalog $catalog,
        private readonly CoursePriceChecks $checks,
        private readonly CourseProductRepository $products,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('', name: '', methods: ['GET', 'POST'])]
    public function index(Request $request, CourseProductManager $productManager, CourseDeposits $deposits, CourseArticles $articles): Response
    {
        $user = $this->getUser();
        $refused = [];
        if ($request->isMethod('POST')) {
            $this->guard($request);
            $saved = 0;
            foreach ($request->request->all('rows') as $publicId => $row) {
                $product = is_array($row) ? $this->products->findOneForUserByPublicId($user, (string) $publicId) : null;
                if ($product === null || $product->isArchived()) {
                    continue;
                }
                ['count' => $count, 'each' => $each, 'refused' => $illegible] = CourseTypedContent::read($row);
                if ($illegible !== null) {
                    $refused[$product->getPublicId()] = CourseTypedContent::named($articles->label($product), $illegible);
                }
                if ($count === null && $each === null) {
                    continue;
                }
                // Une case laissee vide garde ce que l'article savait deja, comme dans « Articles à compléter ».
                $saved += $productManager->applyContent($product, $count, $each, is_string($row['contentUnit'] ?? null) ? $row['contentUnit'] : null, true) ? 1 : 0;
            }
            $this->entityManager->flush();
            if ($saved > 0 || $refused === []) {
                $this->addFlash($saved > 0 ? 'success' : 'warning', $saved > 0
                    ? sprintf('%s. Un article dont le prix reste loin des autres reste dans la liste.', $saved > 1 ? $saved . ' contenus corrigés' : '1 contenu corrigé')
                    : 'Rien à enregistrer : aucun contenu différent de celui déjà enregistré.');
            }
            if ($refused === []) {
                return $this->redirectToRoute('app_courses_complete_prices', array_filter(['q' => (string) $request->query->get('q', '')]));
            }
            $this->addFlash('error', CourseTypedContent::message($refused));
        }

        $catalog = $this->catalog->build($user);
        $rows = $this->checks->rows($user);
        $missing = 0;
        foreach ($catalog['entries'] as $entry) {
            $missing += $entry['missing'];
        }

        return $this->render('courses/price_checks.html.twig', [
            'rows' => $rows,
            'typed' => CourseTypedContent::shown($request->request->all('rows'), array_keys($refused)),
            'doubtful_percent' => $this->getParameter('app.courses.alert_doubtful_percent'),
            'alone' => ['factor' => $this->getParameter('app.courses.price_check_subcategory_factor'), 'min' => $this->getParameter('app.courses.price_check_subcategory_min')],
            'missing' => $missing,
            'deposits' => count($deposits->proposals($user)),
            'stores' => $catalog['stores'],
            'receipts' => $this->receiptsOf($rows),
            'searchTexts' => $this->catalog->searchIndex($user),
        ]);
    }

    /**
     * « Ce prix est juste »: l'article quitte la liste, jusqu'a un autre contenu, un autre type, ou un nouvel achat a
     * un prix tres different.
     */
    #[Route('/{publicId}/right', name: '_right', requirements: ['publicId' => '[0-9A-HJKMNP-TV-Z]{26}'], methods: ['POST'])]
    public function right(string $publicId, Request $request): Response
    {
        $this->guard($request);
        $product = $this->products->findOneForUserByPublicId($this->getUser(), $publicId);
        if (!$product instanceof CourseProduct || $product->isArchived()) {
            throw $this->createNotFoundException('Article introuvable.');
        }
        $product->markPriceChecked();
        $this->entityManager->flush();
        if ($request->isXmlHttpRequest()) {
            return $this->json(['ok' => true]);
        }
        $this->addFlash('success', 'Prix confirmé : cet article n\'est plus à vérifier.');

        return $this->redirectToRoute('app_courses_complete_prices');
    }

    /**
     * Le ticket de chaque prix lu sur un ticket, pour y corriger la ligne.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return array<int, string> identifiant public du ticket, par identifiant de ligne
     */
    private function receiptsOf(array $rows): array
    {
        $lines = array_values(array_filter(array_merge(...array_map(static fn (array $row): array => [$row['price']['lineId'] ?? null, ...array_column($row['elsewhere']['prices'] ?? [], 'lineId')], $rows))));
        if ($lines === []) {
            return [];
        }
        $found = $this->entityManager->createQuery(sprintf('SELECT l.id AS line, r.publicId AS receipt FROM %s l JOIN l.receipt r WHERE l.id IN (:lines) AND l.user = :user', CourseReceiptLine::class))
            ->setParameter('lines', $lines)->setParameter('user', $this->getUser())->getArrayResult();

        return array_column($found, 'receipt', 'line');
    }

    private function guard(Request $request): void
    {
        if (!$this->isCsrfTokenValid(CourseShopController::CSRF, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide : rechargez la page.');
        }
    }
}
