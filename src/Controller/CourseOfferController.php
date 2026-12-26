<?php

namespace App\Controller;

use App\Entity\CourseOffer;
use App\Entity\CourseProduct;
use App\Repository\CourseOfferRepository;
use App\Repository\CourseProductRepository;
use App\Repository\CourseStoreRepository;
use App\Service\Course\CourseArticles;
use App\Service\Course\CourseOrder;
use App\Service\Course\CourseDates;
use App\Service\Course\CourseShelfPrices;
use App\Service\Course\CourseStoreManager;
use App\Service\Course\CourseUnits;
use App\Service\FrenchNumber;
use App\Service\RequestText;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Offres vues en magasin ou dans un prospectus, saisies a la main: aucune source ouverte ne les
 * publie. Une offre valable aujourd'hui remplace le prix du magasin dans les listes de courses.
 */
#[Route('/courses/offers', name: 'app_courses_offer')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
class CourseOfferController extends AbstractController
{
    #[Route('', name: 's', methods: ['GET', 'POST'])]
    public function offers(
        Request $request,
        CourseOfferRepository $offers,
        CourseProductRepository $products,
        CourseStoreRepository $stores,
        CourseArticles $articles,
        CourseStoreManager $storeManager,
        EntityManagerInterface $entityManager,
        \App\Service\Course\CourseCatalog $catalog,
        CourseShelfPrices $shelfPrices,
    ): Response {
        $user = $this->getUser();
        $input = ['product' => '', 'store' => '', 'unitPrice' => '', 'unit' => CourseProduct::UNIT_PIECE, 'startsOn' => (new \DateTimeImmutable('today'))->format('Y-m-d'), 'endsOn' => '', 'note' => ''];

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('courses_offer', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException('Token CSRF invalide.');
            }
            $input = array_map('trim', RequestText::all(array_intersect_key($request->request->all(), $input))) + $input;
            $product = $products->findOneForUserByPublicId($user, $input['product']);
            $store = $stores->findOneForUserByPublicId($user, $input['store']);
            $price = CourseShelfPrices::price($input['unitPrice']);
            $startsOn = CourseDates::day($input['startsOn']);
            $endsOn = CourseDates::day($input['endsOn']);
            if ($product === null || $store === null || $product->isArchived() || $store->getArchivedAt() !== null) {
                $this->addFlash('error', 'Choisissez l\'article et le magasin de l\'offre.');
            } elseif ($price === null) {
                $this->addFlash('error', sprintf('Indiquez le prix de l\'offre : un nombre entre 0,01 et %s (« %s » n\'en est pas un). Rien n\'a été enregistré.', FrenchNumber::money(CourseShelfPrices::MAX_PRICE, 0), mb_substr($input['unitPrice'], 0, 40)));
            } elseif ($startsOn === null || $endsOn === null || $endsOn < $startsOn) {
                $this->addFlash('error', 'Indiquez les dates de début et de fin de l\'offre : des jours qui existent, entre 2000 et 2099, la fin après le début.');
            } else {
                $offer = (new CourseOffer())
                    ->setUser($user)
                    ->setProduct($product)
                    ->setStore($store)
                    ->setUnitPrice($price)
                    ->setUnit($input['unit'])
                    ->setStartsOn(\DateTime::createFromImmutable($startsOn))
                    ->setEndsOn(\DateTime::createFromImmutable($endsOn))
                    ->setNote($input['note']);
                if ($shelfPrices->addOffer($offer)) {
                    $this->addFlash('success', 'Offre enregistrée : elle sera prise en compte dans les listes de courses pendant sa validité.');
                } else {
                    $this->addFlash('info', CourseShelfPrices::ALREADY);
                }

                return $this->redirectToRoute('app_courses_offers');
            }
        }

        $today = new \DateTimeImmutable('today');
        $rows = [];
        foreach ($offers->findForUser($user) as $offer) {
            $rows[] = [
                'offer' => $offer,
                // Contenu propre a cette offre (etiquette photographiee, « Pour ce prix seulement »).
                'content' => CourseUnits::pack($offer->getUnitCount(), $offer->getContent()['quantity'] ?? null, $offer->getContent()['unit'] ?? null),
                'product' => $offer->getProduct() !== null ? $articles->label($offer->getProduct()) : '',
                'store' => $offer->getStore() !== null ? $storeManager->name($offer->getStore()) : '',
                'state' => $offer->isActiveOn($today) ? 'active' : ($offer->getEndsOn()->format('Y-m-d') < $today->format('Y-m-d') ? 'past' : 'future'),
            ];
        }

        return $this->render('courses/offers.html.twig', [
            'rows' => $rows,
            'input' => $input,
            'products' => CourseOrder::sort($products->findActiveForUser($user), $articles->label(...)),
            'stores' => CourseOrder::sort($stores->findActiveForUser($user), static fn ($store): string => $storeManager->name($store)),
            'searchTexts' => $catalog->searchIndex($user),
            'storeManager' => $storeManager,
        ]);
    }

    #[Route('/{publicId}/archive', name: '_archive', methods: ['POST'])]
    public function archive(string $publicId, Request $request, CourseOfferRepository $offers, EntityManagerInterface $entityManager): Response
    {
        if (!$this->isCsrfTokenValid('courses_offer_archive_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $offer = $offers->findOneForUserByPublicId($this->getUser(), $publicId);
        if ($offer === null) {
            throw $this->createNotFoundException();
        }
        $offer->archive();
        $entityManager->flush();
        $this->addFlash('warning', 'L\'offre a été retirée.');

        return $this->redirectToRoute('app_courses_offers');
    }
}
