<?php

namespace App\Controller;

use App\Entity\CourseProduct;
use App\Repository\CourseProductRepository;
use App\Repository\CourseStoreRepository;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseMergedArticle;
use App\Service\Course\CourseShelfPrices;
use App\Service\Course\Offline\CourseReceivedActions;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Prix vu en rayon: saisi depuis le lecteur de code-barres, une ligne de la liste en mode « En magasin »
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
        private readonly CourseMergedArticle $merged,
    ) {
    }

    /**
     * Corps (JSON ou formulaire): store (identifiant public du magasin), price, unit (piece, kg, l...),
     * promo (vrai: c'est une promotion, rangee avec les offres), until (AAAA-MM-JJ, fin de la promotion).
     * Article ou magasin reuni a un autre entre-temps: le prix va a celui qui est garde, et « message » le nomme.
     * Envoye deux fois sous le meme identifiant (CourseReceivedActions), il n'est enregistre qu'une fois.
     */
    #[Route('/products/{publicId}/shelf-price', name: 'product_shelf_price', requirements: ['publicId' => self::ULID], methods: ['POST'])]
    public function record(string $publicId, Request $request, CourseProductRepository $products, CourseReceivedActions $received): Response
    {
        $data = $this->guarded($request);

        return $received->once($this->getUser(), $request, 'shelf.price', fn (): JsonResponse => $this->save($publicId, $data, $products));
    }

    /** @param array<string, mixed> $data */
    private function save(string $publicId, array $data, CourseProductRepository $products): JsonResponse
    {
        $user = $this->getUser();
        $product = $products->findOneForUserByPublicId($user, $publicId);
        if (!$product instanceof CourseProduct) {
            throw $this->createNotFoundException('Article introuvable.');
        }
        ['product' => $product, 'moved' => $moved, 'own' => $own, 'problem' => $problem] = $this->merged->article($user, $product);
        $storeMoved = null;
        if (is_string($data['store'] ?? null) && $data['store'] !== '') {
            ['store' => $store, 'moved' => $storeMoved, 'problem' => $storeProblem] = $this->merged->store($user, $data['store']);
            $problem ??= $storeProblem;
            $data['store'] = $store?->getPublicId();
        }
        if ($product === null || $problem !== null) {
            return $this->json(['error' => $problem . ' : le prix n\'a pas été enregistré.'], 422);
        }
        // Memes regles que le rejeu d'un prix note sans reseau (CourseShelfPrices::submit).
        $result = $this->shelf->submit($user, $product, $data, null, $own);
        if ($result['error'] !== null) {
            return $this->json(['error' => $result['error']], 422);
        }
        $this->catalog->reset();
        $said = CourseMergedArticle::said($moved, $storeMoved);

        return $this->json([
            'ok' => true,
            'kind' => $result['kind'],
            'until' => $result['until']?->format('Y-m-d'),
            'message' => ($said !== null ? $said . '. ' : '') . ($result['known'] ? CourseShelfPrices::ALREADY : ($result['kind'] === 'offer'
                ? sprintf('Promotion enregistrée avec vos offres, valable jusqu\'au %s.', $result['until']->format('d/m/Y'))
                : 'Prix vu en rayon enregistré : il compte dans vos comparaisons dès maintenant.')),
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
