<?php

namespace App\Controller;

use App\Entity\CourseProduct;
use App\Repository\CourseProductRepository;
use App\Repository\CourseSettingsRepository;
use App\Repository\CourseStoreRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseArticles;
use App\Service\Course\CourseBarcodeLookup;
use App\Service\Course\CourseOrder;
use App\Service\Course\CourseProductManager;
use App\Service\Course\CourseStoreManager;
use App\Service\Course\External\CourseExternalException;
use App\Service\Course\External\CourseExternalPriceService;
use App\Service\Course\External\CourseNearbyStoreService;
use App\Service\Course\External\CourseOsmClient;
use App\Service\FrenchCount;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Ecrans de la partie Courses qui interrogent un service exterieur, toujours a la demande:
 * magasins du secteur (OpenStreetMap), prix publics (Open Prices), nom allemand, contenance et
 * code-barres (Open Food Facts). Chaque ecran dit ce qui est envoye.
 */
#[Route('/courses', name: 'app_courses_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
class CourseExternalController extends AbstractController
{
    use FreesSession;

    /**
     * Contenu lu dans Open Food Facts, garde en session le temps d'afficher la fiche
     * (CourseProductController::productEdit()).
     */
    public const OFF_CONTENT = 'courses_off_content';

    /** Derniere recherche de magasins du secteur: une seule, chiffree, gardee dix minutes. */
    private const NEARBY = 'courses_nearby';

    #[Route('/stores/nearby', name: 'stores_nearby', methods: ['GET'])]
    public function nearby(Request $request, CourseNearbyStoreService $nearby, CourseSettingsRepository $settingsRepository, CourseStoreRepository $storeRepository, CourseStoreManager $storeManager, EntityManagerInterface $entityManager, BankEncryptionService $encryption): Response
    {
        $kept = self::keptSearch($request->getSession(), $encryption);
        $settings = $settingsRepository->forUser($this->getUser());
        $query = trim((string) $request->query->get('place', ''));
        $radius = max(1, min(50, $request->query->getInt('radius', $settings->getSearchRadiusKm())));
        $kinds = array_values(array_intersect((array) $request->query->all('kinds'), array_keys(CourseOsmClient::KINDS))) ?: ['food'];
        $lat = $request->query->get('lat');
        $lon = $request->query->get('lon');
        $label = mb_substr(trim((string) $request->query->get('label', '')), 0, 120);
        // Une recherche interroge l'exterieur et memorise le lieu et le rayon: elle n'est faite que si la
        // demande vient de cet ecran (jeton). Un lien venu d'ailleurs ouvre la page, rien de plus.
        $asked = $query !== '' || $lat !== null;
        $trusted = $this->isCsrfTokenValid('courses_nearby', (string) $request->query->get('_token'));
        if ($asked && !$trusted) {
            $this->addFlash('info', 'Lancez la recherche avec le bouton « Chercher » de cette page.');
            $lat = $lon = null;
        }

        $places = [];
        $shops = null;
        try {
            if ($trusted && $lat === null && $query !== '') {
                $places = $nearby->findPlaces($query);
                if (count($places) === 1) {
                    [$lat, $lon, $label] = [$places[0]['lat'], $places[0]['lon'], $places[0]['label']];
                    $places = [];
                } elseif ($places === []) {
                    $this->addFlash('warning', sprintf('Aucune commune trouvée pour « %s ».', $query));
                }
            }
            if ($lat !== null && $lon !== null && is_numeric($lat) && is_numeric($lon)) {
                // Le resultat est garde dix minutes: revenir sur la page apres l'ajout d'un magasin ne
                // relance pas la recherche, lente, dans OpenStreetMap.
                $search = json_encode([round((float) $lat, 4), round((float) $lon, 4), $radius, $kinds], JSON_THROW_ON_ERROR);
                if ($kept !== null && $kept['search'] === $search && !$request->query->getBoolean('refresh')) {
                    $shops = $nearby->withStores($this->getUser(), $kept['shops']);
                } else {
                    $this->freeSession($request);
                    $shops = $nearby->search($this->getUser(), (float) $lat, (float) $lon, $radius, $kinds);
                    $request->getSession()->set(self::NEARBY, ['at' => time(), 'found' => $encryption->encrypt(json_encode(['search' => $search, 'shops' => array_map(static fn (array $shop): array => array_diff_key($shop, ['store' => true]), $shops)], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION))]);
                }
                $nearby->rememberPlace($this->getUser(), $label !== '' ? $label : $query, (float) $lat, (float) $lon);
                $settings->setSearchRadiusKm($radius);
                $entityManager->flush();
            }
        } catch (CourseExternalException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        $unlinked = [];
        foreach ($storeRepository->findActiveForUser($this->getUser()) as $store) {
            if ($store->getOsmRef() === null) {
                $unlinked[$store->getPublicId()] = $storeManager->name($store);
            }
        }
        uasort($unlinked, CourseOrder::compare(...));
        // Venu de « Rattacher » (page Magasins): le magasin a relier est deja choisi dans la liste.
        $preselect = (string) $request->query->get('magasin', '');
        $preselect = isset($unlinked[$preselect]) ? $preselect : '';

        return $this->render('courses/stores_nearby.html.twig', [
            'query' => $query,
            'radius' => $radius,
            'kinds' => $kinds,
            'kindChoices' => CourseOsmClient::KINDS,
            'places' => $places,
            'savedPlaces' => $settings->getSearchPlaces(),
            'current' => $lat !== null && $lon !== null ? ['lat' => (float) $lat, 'lon' => (float) $lon, 'label' => $label !== '' ? $label : $query] : null,
            'shops' => $shops,
            'unlinked' => $unlinked,
            'preselect' => $preselect,
            'storeManager' => $storeManager,
        ]);
    }

    /**
     * La recherche gardee, si elle a moins de dix minutes; sinon elle quitte la session. Les entrees
     * « courses_nearby_... » (une par recherche, lisibles) sont aussi retirees de la session.
     *
     * @return array{search: string, shops: list<array<string, mixed>>}|null
     */
    private static function keptSearch(SessionInterface $session, BankEncryptionService $encryption): ?array
    {
        foreach (array_keys($session->all()) as $name) {
            if (str_starts_with((string) $name, self::NEARBY . '_')) {
                $session->remove((string) $name);
            }
        }
        $kept = $session->get(self::NEARBY);
        if ($kept === null || (int) ($kept['at'] ?? 0) > time() - 600) {
            return $kept !== null ? json_decode($encryption->decrypt((string) $kept['found']), true, 512, JSON_THROW_ON_ERROR) : null;
        }
        $session->remove(self::NEARBY);

        return null;
    }

    #[Route('/stores/nearby/add', name: 'stores_nearby_add', methods: ['POST'])]
    public function nearbyAdd(Request $request, CourseNearbyStoreService $nearby, CourseStoreRepository $storeRepository, EntityManagerInterface $entityManager): Response
    {
        if (!$this->isCsrfTokenValid('courses_nearby', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $osmRef = (string) $request->request->get('osmRef');
        $lat = (float) $request->request->get('lat');
        $lon = (float) $request->request->get('lon');
        if (preg_match('/^(node|way|relation)\/\d+$/', $osmRef) !== 1) {
            throw $this->createNotFoundException();
        }

        $existing = $storeRepository->findOneForUserByPublicId($this->getUser(), (string) $request->request->get('store'));
        if ($existing !== null && $existing->isArchived()) {
            $this->addFlash('error', 'Ce magasin est archivé : rétablissez-le depuis les Archives avant de le relier. Rien n\'a été enregistré.');
        } elseif ($existing !== null) {
            $nearby->link($existing, $osmRef, $lat, $lon);
            $this->addFlash('success', 'Votre magasin est relié à ce magasin d\'OpenStreetMap : ses prix publics pourront être cherchés.');
        } else {
            $nearby->add($this->getUser(), [
                'osmRef' => $osmRef,
                'name' => mb_substr(trim((string) $request->request->get('name')), 0, 120) ?: 'Magasin',
                'brand' => trim((string) $request->request->get('brand')) ?: null,
                'lat' => $lat,
                'lon' => $lon,
                'address' => trim((string) $request->request->get('address')) ?: null,
                'country' => trim((string) $request->request->get('country')) ?: null,
            ]);
            $this->addFlash('success', 'Magasin ajouté à vos magasins d\'habitude.');
        }
        $entityManager->flush();

        // Retour a la page d'origine, seulement si c'est une adresse de cette application.
        $back = (string) $request->request->get('back');

        // (Ni espace ni caractere de controle ni barre inverse: « /<tabulation>/ailleurs » ne passe pas pour une
        // adresse d'ici.)
        return $this->redirect(preg_match('#^/courses/[^\x00-\x20\\\\]*$#', $back) === 1 && !str_contains($back, '//') ? $back : $this->generateUrl('app_courses_stores_nearby'));
    }

    #[Route('/stores/nearby/forget', name: 'stores_nearby_forget', methods: ['POST'])]
    public function nearbyForget(Request $request, CourseNearbyStoreService $nearby, EntityManagerInterface $entityManager): Response
    {
        if (!$this->isCsrfTokenValid('courses_nearby', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $nearby->forgetPlace($this->getUser(), (float) $request->request->get('lat'), (float) $request->request->get('lon'));
        $entityManager->flush();

        return $this->redirectToRoute('app_courses_stores_nearby');
    }

    #[Route('/products/{publicId}/public-prices', name: 'product_public_prices', methods: ['POST'])]
    public function publicPrices(string $publicId, Request $request, CourseProductRepository $productRepository, CourseExternalPriceService $external): Response
    {
        $product = $this->productOr404($publicId, $request, $productRepository);
        try {
            $this->freeSession($request);
            $result = $external->refreshPrices($this->getUser(), $product);
            $this->addFlash($result['total'] > 0 ? 'success' : 'warning', $result['total'] > 0
                ? FrenchCount::format('Prix publics mis à jour : %d nouveau(x) relevé(s), %d connu(s) pour cet article.', $result['added'], $result['total'])
                : 'Aucun prix public n\'est connu d\'Open Prices pour ce code-barres.');
        } catch (CourseExternalException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_courses_analytics', ['product' => $publicId]);
    }

    #[Route('/products/{publicId}/enrich', name: 'product_enrich', methods: ['POST'])]
    public function enrich(string $publicId, Request $request, CourseProductRepository $productRepository, CourseExternalPriceService $external, EntityManagerInterface $entityManager): Response
    {
        $product = $this->productOr404($publicId, $request, $productRepository);
        try {
            $this->freeSession($request);
            $result = $external->enrich($product);
            $entityManager->flush();
            if (!$result['found']) {
                $this->addFlash('warning', 'Open Food Facts ne connaît pas ce code-barres.');
            } else {
                $known = $result['content'] !== null || $result['count'] !== null;
                if ($known) {
                    // Montre une fois sur la fiche, a cote des champs: rien n'est enregistre sans « Reprendre » puis
                    // « Enregistrer ».
                    $request->getSession()->set(self::OFF_CONTENT, ['product' => $publicId, 'content' => $result['content'], 'count' => $result['count']]);
                }
                $parts = array_filter([
                    $result['germanName'] !== null ? 'Nom allemand ajouté depuis Open Food Facts : « ' . $result['germanName'] . ' ».' : null,
                    match (true) {
                        $known => 'Contenu lu dans Open Food Facts : ' . $result['written'] . '. Il est écrit à côté des cases « Contenu du paquet » : rien n\'est enregistré sans « Reprendre », puis « Enregistrer ».',
                        $result['written'] !== null => 'Open Food Facts écrit « ' . $result['written'] . ' » : ce texte ne se lit pas sans risque d\'erreur, indiquez vous-même le contenu du paquet.',
                        default => null,
                    },
                ]);
                $this->addFlash('success', $parts !== []
                    ? implode(' ', $parts)
                    : sprintf('Open Food Facts connaît cet article (« %s »), sans rien à ajouter à la fiche : pas de nom allemand, ou les champs sont déjà remplis.', $result['name'] ?? 'sans nom'));
            }
        } catch (CourseExternalException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_courses_product_edit', ['publicId' => $publicId]);
    }

    /** Recherche d'un code-barres par le nom du produit, puis choix dans la liste trouvee. */
    #[Route('/products/{publicId}/barcode', name: 'product_barcode', methods: ['GET', 'POST'])]
    public function barcode(string $publicId, Request $request, CourseProductRepository $productRepository, CourseProductManager $productManager, CourseArticles $articles, CourseExternalPriceService $external, CourseBarcodeLookup $lookup, EntityManagerInterface $entityManager): Response
    {
        $product = $productRepository->findOneForUserByPublicId($this->getUser(), $publicId);
        if (!$product instanceof CourseProduct || $product->isArchived()) {
            throw $this->createNotFoundException();
        }
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('courses_product_external_' . $publicId, (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException('Token CSRF invalide.');
            }
            // Meme regle que le lecteur de code-barres: un code mal forme ou deja porte par une autre fiche
            // est refuse, et la fiche garde le code qu'elle avait.
            $code = preg_replace('/\D/', '', (string) $request->request->get('barcode')) ?? '';
            $other = CourseBarcodeLookup::valid($code) ? $lookup->holder($this->getUser(), $product, $code) : null;
            if (!CourseBarcodeLookup::valid($code)) {
                $this->addFlash('error', 'Ce code-barres n\'est pas valide : la fiche n\'a pas été modifiée.');
            } elseif ($other !== null) {
                $this->addFlash('error', sprintf('Ce code-barres est déjà sur la fiche « %s ». Si c\'est le même article, réunissez les deux fiches dans le catalogue.', $articles->label($other)));
            } else {
                $product->setBarcode($code)->setBarcodeSource(CourseProduct::BARCODE_SOURCE_USER);
                $entityManager->flush();
                $this->addFlash('success', 'Code-barres enregistré sur la fiche de l\'article.');
            }

            return $this->redirectToRoute('app_courses_product_edit', ['publicId' => $publicId]);
        }

        $terms = trim((string) $request->query->get('q', ''));
        $candidates = null;
        // Les mots partent vers Open Food Facts: seulement si la demande vient de cette page (jeton). Un lien venu
        // d'ailleurs ouvre la page avec les mots, rien de plus.
        if ($terms !== '' && !$this->isCsrfTokenValid('courses_product_external_' . $publicId, (string) $request->query->get('_token'))) {
            $this->addFlash('info', 'Lancez la recherche avec le bouton « Chercher » de cette page.');
        } elseif ($terms !== '') {
            try {
                $this->freeSession($request);
                $candidates = $external->searchBarcode($terms);
            } catch (CourseExternalException $exception) {
                $this->addFlash('error', $exception->getMessage());
            }
        }

        return $this->render('courses/product_barcode.html.twig', [
            'product' => $product,
            'productName' => $articles->label($product),
            // Mots proposes a la recherche: le libelle de la fiche, sans le contenu ajoute au nom montre.
            'terms' => $terms !== '' ? $terms : $productManager->name($product),
            'candidates' => $candidates,
        ]);
    }

    private function productOr404(string $publicId, Request $request, CourseProductRepository $repository): CourseProduct
    {
        if (!$this->isCsrfTokenValid('courses_product_external_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $product = $repository->findOneForUserByPublicId($this->getUser(), $publicId);
        if (!$product instanceof CourseProduct || $product->isArchived()) {
            throw $this->createNotFoundException();
        }

        return $product;
    }
}
