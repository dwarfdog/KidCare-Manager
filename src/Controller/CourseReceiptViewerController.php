<?php

namespace App\Controller;

use App\Entity\CourseProduct;
use App\Repository\CourseProductRepository;
use App\Repository\CourseReceiptRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseNumbers;
use App\Service\Course\CourseReceiptPriceCheck;
use App\Service\Course\CourseReceiptViewer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Ce que l'ecran de relecture demande pendant la relecture: l'image du ticket (une page), et le controle d'un prix
 * corrige a l'ecran contre le dernier prix connu du produit. Aucune de ces routes n'ecrit.
 */
#[Route('/courses/receipts/{publicId}', name: 'app_courses_receipt_', requirements: ['publicId' => '[0-9A-HJKMNP-TV-Z]{26}'])]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class CourseReceiptViewerController extends AbstractController
{
    /** L'image d'une page du ticket, dans le repere des positions de ligne donnees a l'ecran de relecture. */
    #[Route('/image/{page}', name: 'image', requirements: ['page' => '\\d{1,3}'], defaults: ['page' => 1], methods: ['GET'])]
    public function image(string $publicId, int $page, CourseReceiptRepository $receipts, CourseReceiptViewer $viewer): Response
    {
        $receipt = $receipts->findOneForUserByPublicId($this->getUser(), $publicId);
        $jpeg = $receipt !== null ? $viewer->image($receipt, $page) : null;
        if ($jpeg === null) {
            throw $this->createNotFoundException();
        }

        return new Response($jpeg, 200, [
            'Content-Type' => (string) (@getimagesizefromstring($jpeg)['mime'] ?? 'image/jpeg'),
            'Content-Disposition' => 'inline',
            'Content-Length' => (string) strlen($jpeg),
            // Un ticket est une piece personnelle: ni cache partage, ni copie gardee par le navigateur.
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Dit si le prix saisi s'ecarte fort du dernier prix connu du produit. Meme regle qu'a l'ouverture de la relecture
     * (App\Service\Course\CourseReceiptPriceCheck).
     */
    #[Route('/price-check', name: 'price_check', methods: ['GET'])]
    public function priceCheck(string $publicId, Request $request, CourseReceiptRepository $receipts, CourseProductRepository $products, CourseReceiptPriceCheck $check, BankEncryptionService $encryption): JsonResponse
    {
        $receipt = $receipts->findOneForUserByPublicId($this->getUser(), $publicId);
        if ($receipt === null) {
            throw $this->createNotFoundException();
        }
        $product = $products->findOneForUserByPublicId($this->getUser(), trim((string) $request->query->get('product', '')));
        $unitPrice = CourseNumbers::tryParse((string) $request->query->get('unitPrice', '')) ?? 0.0;
        // Un ticket deja confirme est lui-meme dans le releve des prix: le comparer a lui-meme ne dirait rien.
        if (!$product instanceof CourseProduct || $receipt->isConfirmed()) {
            return $this->json(['known' => false, 'alert' => false]);
        }
        $unit = (string) $request->query->get('unit', CourseProduct::UNIT_PIECE);

        $label = (string) $request->query->get('label', '');
        $own = CourseReceiptPriceCheck::own(CourseNumbers::tryParse((string) $request->query->get('contentQuantity', '')), (string) $request->query->get('contentUnit', ''), ...CourseReceiptController::keptOn($receipt, $product, $label, $encryption));

        return $this->json($check->check($this->getUser(), $product, $unitPrice, $unit !== '' ? $unit : CourseProduct::UNIT_PIECE, $label, $own));
    }
}
