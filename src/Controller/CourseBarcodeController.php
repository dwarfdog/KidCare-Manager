<?php

namespace App\Controller;

use App\Entity\CourseProduct;
use App\Repository\CourseProductRepository;
use App\Service\Course\CourseBarcodeLookup;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseNumbers;
use App\Service\Course\CoursePictureService;
use App\Service\Course\CoursePriceBook;
use App\Service\RequestText;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Le lecteur de code-barres de « Mes courses »: retrouver la fiche d'un code lu, puis, si l'utilisateur
 * le demande, completer cette fiche (code-barres, contenance, photo). Les trois ecritures se font sur un
 * geste explicite, avec le jeton des gestes de la liste (en-tete X-CSRF-Token).
 */
#[Route('/courses', name: 'app_courses_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class CourseBarcodeController extends AbstractController
{
    use FreesSession;

    private const ULID = '[0-9A-HJKMNP-TV-Z]{26}';
    /** Au-dela, un contenu est une faute de frappe (CourseShelfPrices::content() a la meme limite). */
    private const MAX_SIZE = 99999.0;

    public function __construct(
        private readonly CourseBarcodeLookup $lookup,
        private readonly CourseCatalog $catalog,
        private readonly CourseProductRepository $products,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * La fiche d'un code-barres. Lecture seule: ouvrir le lecteur ne change rien en base. Le code peut partir vers Open
     * Food Facts: seule une page de l'application peut le demander (en-tete qu'un lien ou une image venus d'ailleurs ne
     * posent pas).
     */
    #[Route('/barcode/{code}', name: 'barcode_lookup', requirements: ['code' => '\\d{8,14}'], methods: ['GET'])]
    public function find(string $code, Request $request): JsonResponse
    {
        if (!$request->isXmlHttpRequest()) {
            throw $this->createAccessDeniedException('Un code-barres se cherche depuis le lecteur de l\'application.');
        }
        $user = $this->getUser();
        $this->freeSession($request);
        $result = $this->lookup->lookup($user, $code);
        if (!$result['valid'] && !$result['found']) {
            return $this->json(['error' => 'Ce code-barres n\'est pas valide : vérifiez les chiffres (8, 12, 13 ou 14 chiffres, le dernier est une clé de contrôle).', 'invalid' => true], 422, ['Cache-Control' => 'no-store']);
        }

        return $this->json($result, 200, ['Cache-Control' => 'no-store']);
    }

    /** Rattache le code lu a la fiche que l'utilisateur a designee. */
    #[Route('/products/{publicId}/barcode-set', name: 'product_barcode_set', requirements: ['publicId' => self::ULID], methods: ['POST'])]
    public function barcodeSet(string $publicId, Request $request): JsonResponse
    {
        $product = $this->guarded($publicId, $request);
        $data = $this->body($request);
        $code = preg_replace('/\D/', '', RequestText::of($data['barcode'] ?? null)) ?? '';
        if (!CourseBarcodeLookup::valid($code)) {
            return $this->json(['error' => 'Ce code-barres n\'est pas valide : vérifiez les chiffres.'], 422);
        }
        $other = $this->lookup->holder($this->getUser(), $product, $code);
        if ($other !== null) {
            // Deux fiches pour un meme code ne sont jamais reunies d'office: le conflit est signale.
            $conflict = $this->lookup->describe($this->getUser(), $other);

            return $this->json(['error' => sprintf('Ce code-barres est déjà sur la fiche « %s ». Si c\'est le même article, réunissez les deux fiches dans le catalogue.', $conflict['label']), 'conflict' => $conflict], 422);
        }
        $current = (string) $product->getBarcode();
        if ($current !== '' && !CourseBarcodeLookup::same($current, $code) && !filter_var($data['replace'] ?? false, FILTER_VALIDATE_BOOL)) {
            return $this->json(['error' => sprintf('Cette fiche porte déjà un autre code-barres (%s).', $current), 'current' => $current, 'canReplace' => true], 422);
        }
        // Saisie manuelle: aux lectures suivantes, ce code ouvre directement cette fiche.
        $product->setBarcode($code)->setBarcodeSource(CourseProduct::BARCODE_SOURCE_USER);
        $this->entityManager->flush();

        return $this->done($product);
    }

    /**
     * Contenance d'une fiche qui n'en a pas, acceptee par l'utilisateur (celle d'Open Food Facts, proposee par
     * l'ecran).
     */
    #[Route('/products/{publicId}/size-set', name: 'product_size_set', requirements: ['publicId' => self::ULID], methods: ['POST'])]
    public function sizeSet(string $publicId, Request $request): JsonResponse
    {
        $product = $this->guarded($publicId, $request);
        $data = $this->body($request);
        $quantity = is_scalar($data['quantity'] ?? null) ? round(CourseNumbers::tryParse((string) $data['quantity']) ?? 0.0, 3) : 0.0;
        $unit = RequestText::of($data['unit'] ?? null);
        if ($quantity <= 0 || $quantity > self::MAX_SIZE || !in_array($unit, [CourseProduct::UNIT_G, CourseProduct::UNIT_KG, CourseProduct::UNIT_ML, CourseProduct::UNIT_L], true)) {
            return $this->json(['error' => 'Contenu non reconnu : un nombre plus grand que zéro (99 999 au plus) et une unité (g, kg, ml ou l). Rien n\'a été enregistré.'], 422);
        }
        if (CoursePriceBook::productContent($product) !== null) {
            return $this->json(['error' => 'Cette fiche a déjà un contenu : corrigez-le dans la fiche de l\'article.'], 422);
        }
        // Meme effet que la page « Articles à compléter »: contenance confirmee par l'utilisateur, la proposition de
        // Claude s'efface.
        $product->setPackageQuantity($quantity)->setContentUnit($unit)->setContentSource('user')->proposeContent(null, null)->proposeCount(null);
        $this->entityManager->flush();

        return $this->done($product);
    }

    /** Photo du produit prise par l'appareil (champ « image »). */
    #[Route('/products/{publicId}/picture-set', name: 'product_picture_set', requirements: ['publicId' => self::ULID], methods: ['POST'])]
    public function pictureSet(string $publicId, Request $request, CoursePictureService $pictures): JsonResponse
    {
        $product = $this->guarded($publicId, $request);
        $file = $request->files->get('image');
        if (!$file instanceof UploadedFile) {
            return $this->json(['error' => 'Aucune image reçue.'], 422);
        }
        try {
            $picture = $pictures->fromUpload($this->getUser(), $file);
        } catch (\InvalidArgumentException $exception) {
            return $this->json(['error' => $exception->getMessage()], 422);
        }
        $pictures->remove($this->getUser(), $product->getPictureRef());
        $product->setPictureRef($picture->getPublicId());
        $this->entityManager->flush();

        return $this->done($product);
    }

    private function guarded(string $publicId, Request $request): CourseProduct
    {
        if (!$this->isCsrfTokenValid(CourseShopController::CSRF, (string) $request->headers->get('X-CSRF-Token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide : rechargez la page.');
        }
        $product = $this->products->findOneForUserByPublicId($this->getUser(), $publicId);
        if (!$product instanceof CourseProduct || $product->isArchived()) {
            throw $this->createNotFoundException('Article introuvable.');
        }

        return $product;
    }

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        try {
            return $request->getContent() !== '' ? $request->toArray() : [];
        } catch (\Throwable) {
            return [];
        }
    }

    private function done(CourseProduct $product): JsonResponse
    {
        // Le catalogue garde en memoire ce qu'il a lu: il est relu apres l'ecriture.
        $this->catalog->reset();

        return $this->json(['ok' => true, 'product' => $this->lookup->describe($this->getUser(), $product)]);
    }
}
