<?php

namespace App\Controller;

use App\Entity\CourseProduct;
use App\Repository\CourseProductRepository;
use App\Repository\CourseStoreRepository;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseShelfPrices;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Prix vu en rayon: saisi depuis le lecteur de code-barres, une ligne de la liste en mode « Au magasin »
 * ou la fiche d'un produit. Toujours sur un article precis et un magasin. Jeton des gestes de la liste
 * (en-tete X-CSRF-Token, ou champ _token d'un formulaire). Reponses en JSON.
 */
#[Route('/courses', name: 'app_courses_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class CourseShelfPriceController extends AbstractController
{
    private const ULID = '[0-9A-HJKMNP-TV-Z]{26}';

    public function __construct(
        private readonly CourseShelfPrices $shelf,
        private readonly CourseCatalog $catalog,
    ) {
    }

    /**
     * Corps (JSON ou formulaire): store (identifiant public du magasin), price, unit (piece, kg, l...),
     * promo (vrai: c'est une promotion, rangee avec les offres), until (AAAA-MM-JJ, fin de la promotion).
     */
    #[Route('/products/{publicId}/shelf-price', name: 'product_shelf_price', requirements: ['publicId' => self::ULID], methods: ['POST'])]
    public function record(string $publicId, Request $request, CourseProductRepository $products, CourseStoreRepository $stores): JsonResponse
    {
        $data = $this->guarded($request);
        $user = $this->getUser();
        $product = $products->findOneForUserByPublicId($user, $publicId);
        if (!$product instanceof CourseProduct || $product->isArchived()) {
            throw $this->createNotFoundException('Produit introuvable.');
        }
        $store = is_string($data['store'] ?? null) ? $stores->findOneForUserByPublicId($user, $data['store']) : null;
        if ($store === null || $store->isArchived()) {
            return $this->json(['error' => 'Choisissez le magasin où vous avez vu ce prix.'], 422);
        }
        $price = round((float) str_replace([',', ' ', '€'], ['.', '', ''], is_scalar($data['price'] ?? null) ? (string) $data['price'] : ''), 2);
        if ($price <= 0 || $price > 9999) {
            return $this->json(['error' => 'Indiquez le prix vu en rayon (un nombre, par exemple 1,89).'], 422);
        }
        $unit = in_array($data['unit'] ?? null, CourseProduct::UNITS, true) ? (string) $data['unit'] : $product->getDefaultUnit();
        $promo = filter_var($data['promo'] ?? false, FILTER_VALIDATE_BOOL);
        $until = null;
        if ($promo && is_string($data['until'] ?? null) && $data['until'] !== '') {
            $until = \DateTimeImmutable::createFromFormat('!Y-m-d', $data['until']);
            if ($until === false || $until < new \DateTimeImmutable('today')) {
                return $this->json(['error' => 'La fin de la promotion doit être une date, aujourd\'hui ou plus tard.'], 422);
            }
        }
        $result = $this->shelf->record($user, $product, $store, $price, $unit, $promo, $until);
        $this->catalog->reset();

        return $this->json([
            'ok' => true,
            'kind' => $result['kind'],
            'until' => $result['until']?->format('Y-m-d'),
            'message' => $result['kind'] === 'offer'
                ? sprintf('Promotion enregistrée avec vos offres, valable jusqu\'au %s.', $result['until']->format('d/m/Y'))
                : 'Prix vu en rayon enregistré : il compte dans vos comparaisons dès maintenant.',
        ]);
    }

    /** Retire un prix vu en rayon saisi par erreur (une promotion se retire dans « Offres »). */
    #[Route('/shelf-prices/{id}/remove', name: 'shelf_price_remove', requirements: ['id' => '\\d+'], methods: ['POST'])]
    public function remove(int $id, Request $request): JsonResponse
    {
        $this->guarded($request);
        if (!$this->shelf->remove($this->getUser(), $id)) {
            throw $this->createNotFoundException('Prix introuvable.');
        }
        $this->catalog->reset();

        return $this->json(['ok' => true]);
    }

    /** @return array<string, mixed> le corps de la requete, jeton verifie */
    private function guarded(Request $request): array
    {
        if (!$this->isCsrfTokenValid(CourseShopController::CSRF, (string) ($request->request->get('_token') ?? $request->headers->get('X-CSRF-Token')))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide : rechargez la page.');
        }
        if ($request->request->count() > 0) {
            return $request->request->all();
        }
        try {
            return $request->getContent() !== '' ? $request->toArray() : [];
        } catch (\Throwable) {
            return [];
        }
    }
}
