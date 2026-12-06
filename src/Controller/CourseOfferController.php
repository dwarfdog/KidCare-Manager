<?php

namespace App\Controller;

use App\Entity\CourseOffer;
use App\Entity\CourseProduct;
use App\Repository\CourseOfferRepository;
use App\Repository\CourseProductRepository;
use App\Repository\CourseStoreRepository;
use App\Service\BankNaturalSorter;
use App\Service\Course\CourseProductManager;
use App\Service\Course\CourseStoreManager;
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
        CourseProductManager $productManager,
        CourseStoreManager $storeManager,
        BankNaturalSorter $sorter,
        EntityManagerInterface $entityManager,
    ): Response {
        $user = $this->getUser();
        $input = ['product' => '', 'store' => '', 'unitPrice' => '', 'unit' => CourseProduct::UNIT_PIECE, 'startsOn' => (new \DateTimeImmutable('today'))->format('Y-m-d'), 'endsOn' => '', 'note' => ''];

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('courses_offer', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException('Token CSRF invalide.');
            }
            $input = array_map(static fn ($value): string => trim((string) $value), array_intersect_key($request->request->all(), $input)) + $input;
            $product = $products->findOneForUserByPublicId($user, $input['product']);
            $store = $stores->findOneForUserByPublicId($user, $input['store']);
            $price = (float) str_replace(',', '.', $input['unitPrice']);
            $startsOn = \DateTime::createFromFormat('!Y-m-d', $input['startsOn']);
            $endsOn = \DateTime::createFromFormat('!Y-m-d', $input['endsOn']);
            if ($product === null || $store === null) {
                $this->addFlash('error', 'Choisissez le produit et le magasin de l\'offre.');
            } elseif ($price <= 0) {
                $this->addFlash('error', 'Indiquez le prix de l\'offre.');
            } elseif ($startsOn === false || $endsOn === false || $endsOn < $startsOn) {
                $this->addFlash('error', 'Indiquez les dates de début et de fin de l\'offre (la fin après le début).');
            } else {
                $offer = (new CourseOffer())
                    ->setUser($user)
                    ->setProduct($product)
                    ->setStore($store)
                    ->setUnitPrice($price)
                    ->setUnit($input['unit'])
                    ->setStartsOn($startsOn)
                    ->setEndsOn($endsOn)
                    ->setNote($input['note']);
                $entityManager->persist($offer);
                $entityManager->flush();
                $this->addFlash('success', 'Offre enregistrée : elle sera prise en compte dans les listes de courses pendant sa validité.');

                return $this->redirectToRoute('app_courses_offers');
            }
        }

        $today = new \DateTimeImmutable('today');
        $rows = [];
        foreach ($offers->findForUser($user) as $offer) {
            $rows[] = [
                'offer' => $offer,
                'product' => $offer->getProduct() !== null ? $productManager->name($offer->getProduct()) : '',
                'store' => $offer->getStore() !== null ? $storeManager->name($offer->getStore()) : '',
                'state' => $offer->isActiveOn($today) ? 'active' : ($offer->getEndsOn()->format('Y-m-d') < $today->format('Y-m-d') ? 'past' : 'future'),
            ];
        }

        return $this->render('courses/offers.html.twig', [
            'rows' => $rows,
            'input' => $input,
            'products' => $sorter->sort($products->findActiveForUser($user), static fn (CourseProduct $product): string => $productManager->name($product)),
            'stores' => $sorter->sort($stores->findActiveForUser($user), static fn ($store): string => $storeManager->name($store)),
            'productManager' => $productManager,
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
