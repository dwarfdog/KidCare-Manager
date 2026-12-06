<?php

namespace App\Controller;

use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseSubcategory;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseChainRepository;
use App\Repository\CoursePictureRepository;
use App\Repository\CourseProductRepository;
use App\Repository\CourseSubcategoryRepository;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseChainRegistry;
use App\Service\Course\CoursePictureService;
use App\Service\Course\CourseProductManager;
use App\Service\Course\CourseProductOrganizer;
use App\Service\Course\CourseShelfPrices;
use App\Service\Course\CourseUnits;
use App\Service\Course\CourseStoreDeduplicator;
use App\Service\Course\CourseSubcategorySeeder;
use App\Service\Course\External\CourseChainLogoService;
use App\Service\Course\External\CourseExternalException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * La fiche d'un nom usuel (ou d'un article sans nom usuel): prix par enseigne dans l'unite de
 * comparaison, evolution, articles et libelles de ticket. La meme adresse rend la fiche seule quand la
 * page la demande pour sa fenetre (requete XMLHttpRequest), ou une page complete sinon.
 * S'y ajoutent ce qui enrichit le catalogue: photos, contenances a completer, sous-categories, logos.
 */
#[Route('/courses', name: 'app_courses_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class CourseCardController extends AbstractController
{
    private const ULID = '[0-9A-HJKMNP-TV-Z]{26}';
    private const KEY = '[gp][0-9A-HJKMNP-TV-Z]{26}';

    public function __construct(
        private readonly CourseCatalog $catalog,
        private readonly CourseProductRepository $products,
        private readonly CoursePictureService $pictures,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('/card/{key}', name: 'card', requirements: ['key' => self::KEY], methods: ['GET'])]
    public function card(string $key, Request $request, CourseShelfPrices $shelfPrices): Response
    {
        $user = $this->getUser();
        $entry = $this->catalog->entry($user, $key) ?? throw $this->createNotFoundException('Produit introuvable.');
        $catalog = $this->catalog->build($user);
        // Prix vus en rayon deja saisis pour les articles de cette fiche (pour retirer une erreur), et magasins proposes.
        $articleNames = [];
        foreach ($entry['articles'] as $article) {
            $articleNames[(int) $article['product']->getId()] = trim(($article['brand'] ?? '') . ' ' . $article['contentText']) ?: $article['name'];
        }
        $shelf = [];
        foreach ($shelfPrices->recent($user, array_column($entry['articles'], 'product')) as $seen) {
            $storeId = (int) $seen->getStore()?->getId();
            if (isset($catalog['stores'][$storeId])) {
                $shelf[] = [
                    'id' => $seen->getId(),
                    'date' => $seen->getObservedOn(),
                    'store' => $catalog['stores'][$storeId]['name'],
                    'article' => $articleNames[(int) $seen->getProduct()?->getId()] ?? '',
                    'sold' => number_format($seen->getUnitPrice(), 2, ',', ' ') . ' €' . ($seen->getUnit() !== CourseProduct::UNIT_PIECE ? ' / ' . CourseUnits::label($seen->getUnit()) : ''),
                ];
            }
        }
        $shelfStores = array_values($catalog['stores']);
        usort($shelfStores, static fn (array $a, array $b): int => [!$a['usual'], $a['name']] <=> [!$b['usual'], $b['name']]);

        return $this->render($request->isXmlHttpRequest() ? 'courses/_card.html.twig' : 'courses/card_page.html.twig', [
            'entry' => $entry,
            'prices' => $this->catalog->chainPrices($user, $entry),
            'history' => $this->catalog->history($user, $entry),
            'family' => $entry['family'] !== null ? $catalog['families'][$entry['family']] : null,
            'chains' => $catalog['chains'],
            'shelf' => $shelf,
            'shelfStores' => $shelfStores,
            'shelfUntil' => (new \DateTimeImmutable('today'))->modify('+' . CourseShelfPrices::PROMO_DAYS . ' days')->format('Y-m-d'),
            'token' => $this->container->get('security.csrf.token_manager')->getToken(CourseShopController::CSRF)->getValue(),
        ]);
    }

    /** Nom usuel, sous-categorie et unite de comparaison d'une fiche. */
    #[Route('/card/{key}/settings', name: 'card_settings', requirements: ['key' => self::KEY], methods: ['POST'])]
    public function settings(string $key, Request $request, CourseProductOrganizer $organizer, CourseProductManager $productManager, CourseSubcategoryRepository $subcategories): JsonResponse
    {
        $this->guard($request);
        $user = $this->getUser();
        $entry = $this->catalog->entry($user, $key) ?? throw $this->createNotFoundException('Produit introuvable.');
        /** @var list<CourseProduct> $members */
        $members = array_map(static fn (array $article): CourseProduct => $article['product'], $entry['articles']);

        $name = CourseProductOrganizer::cleanName((string) $request->request->get('name', ''));
        $group = $entry['group'];
        if ($name !== '' && $name !== $entry['name']) {
            // Tous les articles rejoignent le nom usuel demande: s'il existe deja, les deux fiches n'en font plus qu'une.
            $previous = $group;
            foreach ($members as $product) {
                $group = $organizer->assign($user, $product, $name);
            }
            if ($previous !== null && $group !== null && $previous !== $group) {
                // Les lignes de liste et les prix du jour de l'ancien nom usuel suivent le nouveau, sa photo et
                // son unite de comparaison aussi.
                $productManager->replaceGroup($previous, $group);
            } elseif ($previous !== null && $group === $previous) {
                // Meme nom a une majuscule ou un accent pres: c'est l'ecriture du nom usuel qui est corrigee.
                $organizer->rename($group, $name);
            }
        }
        if ($request->request->has('subcategory')) {
            $sub = trim((string) $request->request->get('subcategory')) !== '' ? $subcategories->findOneForUserByPublicId($user, (string) $request->request->get('subcategory')) : null;
            foreach ($members as $product) {
                $product->setSubcategory($sub !== null && $sub->getCategory() === $product->getCategory() ? $sub : null);
            }
        }
        if ($group !== null && $request->request->has('compareUnit')) {
            $unit = (string) $request->request->get('compareUnit');
            $group->setCompare($unit !== '' ? $unit : null, (string) $request->request->get('compareLabel', ''))->setCompareByUser($unit !== '');
        }
        $this->entityManager->flush();

        return $this->json(['ok' => true, 'key' => $group !== null ? 'g' . $group->getPublicId() : $key]);
    }

    /** Photo d'une fiche (nom usuel) ou d'un article: envoi d'un fichier, ou retrait. */
    #[Route('/card/{key}/picture', name: 'card_picture', requirements: ['key' => self::KEY], methods: ['POST'])]
    public function picture(string $key, Request $request): JsonResponse
    {
        $this->guard($request);
        $user = $this->getUser();
        $entry = $this->catalog->entry($user, $key) ?? throw $this->createNotFoundException('Produit introuvable.');
        $article = trim((string) $request->request->get('article', ''));
        /** @var CourseProduct|CourseProductGroup|null $owner */
        $owner = $entry['group'];
        foreach ($entry['articles'] as $candidate) {
            if (($article !== '' && $candidate['id'] === $article) || ($article === '' && $owner === null)) {
                $owner = $candidate['product'];
                break;
            }
        }
        if ($owner === null) {
            throw $this->createNotFoundException('Produit introuvable.');
        }
        if ($request->request->getBoolean('remove')) {
            $this->pictures->remove($user, $owner->getPictureRef());
            $owner->setPictureRef(null);
            $this->entityManager->flush();

            return $this->json(['ok' => true, 'key' => $key]);
        }
        $file = $request->files->get('picture');
        if (!$file instanceof UploadedFile) {
            return $this->json(['error' => 'Choisissez une image.'], 422);
        }
        try {
            $picture = $this->pictures->fromUpload($user, $file);
        } catch (\InvalidArgumentException $exception) {
            return $this->json(['error' => $exception->getMessage()], 422);
        }
        $this->pictures->remove($user, $owner->getPictureRef());
        $owner->setPictureRef($picture->getPublicId());
        $this->entityManager->flush();

        return $this->json(['ok' => true, 'key' => $key]);
    }

    #[Route('/pictures/{publicId}', name: 'picture', requirements: ['publicId' => self::ULID], methods: ['GET'])]
    public function show(string $publicId, CoursePictureRepository $pictures): Response
    {
        $picture = $pictures->findOneForUserByPublicId($this->getUser(), $publicId) ?? throw $this->createNotFoundException('Image introuvable.');
        $response = new Response($picture->getBinary(), 200, ['Content-Type' => $picture->getMime(), 'X-Content-Type-Options' => 'nosniff']);
        // Une image ne change jamais sous le meme identifiant: le navigateur peut la garder.
        $response->setPrivate();
        $response->setMaxAge(2592000);
        $response->setImmutable();

        return $response;
    }

    /**
     * Les articles dont le prix ne peut pas etre ramene a l'unite de comparaison de leur nom usuel, faute
     * de contenance ou de nombre d'unites: une ligne par article, a completer a la main.
     */
    #[Route('/complete', name: 'complete', methods: ['GET', 'POST'])]
    public function complete(Request $request): Response
    {
        $user = $this->getUser();
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid(CourseShopController::CSRF, (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException('Jeton de sécurité invalide.');
            }
            $saved = 0;
            foreach ((array) $request->request->all('rows') as $publicId => $row) {
                $product = is_array($row) ? $this->products->findOneForUserByPublicId($user, (string) $publicId) : null;
                if ($product === null) {
                    continue;
                }
                $saved += $this->saveContent($product, $row) ? 1 : 0;
            }
            $this->entityManager->flush();
            if ($request->isXmlHttpRequest()) {
                return $this->json(['ok' => true, 'saved' => $saved]);
            }
            $this->addFlash($saved > 0 ? 'success' : 'warning', $saved > 0 ? sprintf('%d article(s) complété(s).', $saved) : 'Rien à enregistrer : remplissez au moins une ligne.');

            return $this->redirectToRoute('app_courses_complete', ['page' => max(1, $request->query->getInt('page', 1))]);
        }

        $rows = [];
        foreach ($this->catalog->build($user)['entries'] as $entry) {
            foreach ($entry['articles'] as $article) {
                if (!$article['missing']) {
                    continue;
                }
                $last = null;
                foreach ($article['prices'] as $price) {
                    if ($last === null || $price['date'] > $last['date']) {
                        $last = $price;
                    }
                }
                $rows[] = ['entry' => $entry, 'article' => $article, 'last' => $last];
            }
        }
        usort($rows, static fn (array $a, array $b): int => [$b['article']['purchases'], $a['entry']['name']] <=> [$a['article']['purchases'], $b['entry']['name']]);

        // Affichage par tranches de 40 articles (les memes donnees, dans le meme ordre): la page serait sinon tres lourde.
        $perPage = 40;
        $total = count($rows);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($pages, max(1, $request->query->getInt('page', 1)));

        return $this->render('courses/complete.html.twig', [
            'rows' => array_slice($rows, ($page - 1) * $perPage, $perPage),
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'perPage' => $perPage,
            'stores' => $this->catalog->build($user)['stores'],
        ]);
    }

    #[Route('/categories/{publicId}/subcategories', name: 'subcategory_add', requirements: ['publicId' => self::ULID], methods: ['POST'])]
    public function subcategoryAdd(string $publicId, Request $request, CourseCategoryRepository $categories, CourseSubcategoryRepository $subcategories): Response
    {
        $this->guard($request);
        $category = $categories->findOneForUserByPublicId($this->getUser(), $publicId) ?? throw $this->createNotFoundException('Famille introuvable.');
        $name = trim((string) $request->request->get('name', ''));
        if ($name === '') {
            $this->addFlash('error', 'Donnez un nom à la sous-catégorie.');
        } else {
            $position = 0;
            foreach ($subcategories->findBy(['user' => $this->getUser(), 'category' => $category]) as $existing) {
                $position = max($position, $existing->getPosition() + 1);
            }
            $this->entityManager->persist((new CourseSubcategory())->setUser($this->getUser())->setCategory($category)->setName($name)->setPosition($position));
            $this->entityManager->flush();
            $this->addFlash('success', sprintf('Sous-catégorie « %s » ajoutée à « %s ».', $name, $category->getName()));
        }

        return $this->redirectToRoute('app_courses_categories');
    }

    #[Route('/subcategories/{publicId}', name: 'subcategory_edit', requirements: ['publicId' => self::ULID], methods: ['POST'])]
    public function subcategoryEdit(string $publicId, Request $request, CourseSubcategoryRepository $subcategories): Response
    {
        $this->guard($request);
        $sub = $subcategories->findOneForUserByPublicId($this->getUser(), $publicId) ?? throw $this->createNotFoundException('Sous-catégorie introuvable.');
        if ($request->request->getBoolean('archive')) {
            // Ses produits retournent dans leur famille, sans sous-categorie.
            foreach ($this->products->findBy(['user' => $this->getUser(), 'subcategory' => $sub]) as $product) {
                $product->setSubcategory(null);
            }
            $sub->archive();
            $this->addFlash('warning', sprintf('Sous-catégorie « %s » retirée : ses produits restent dans leur famille.', $sub->getName()));
        } elseif (trim((string) $request->request->get('name', '')) !== '') {
            $sub->setName((string) $request->request->get('name'));
            $this->addFlash('success', 'Sous-catégorie renommée.');
        }
        $this->entityManager->flush();

        return $this->redirectToRoute('app_courses_categories');
    }

    /** Pose les sous-categories proposees, pour un compte qui n'en a aucune. */
    #[Route('/subcategories/seed', name: 'subcategory_seed', methods: ['POST'])]
    public function subcategorySeed(Request $request, CourseSubcategorySeeder $seeder): Response
    {
        $this->guard($request);
        $created = $seeder->seed($this->getUser());
        $this->addFlash($created > 0 ? 'success' : 'warning', $created > 0 ? sprintf('%d sous-catégories proposées ont été créées.', $created) : 'Vous avez déjà des sous-catégories : rien n\'a été ajouté.');

        return $this->redirectToRoute('app_courses_categories');
    }

    /** Reunit les magasins en double sûrs. */
    #[Route('/stores/tidy', name: 'stores_tidy', methods: ['POST'])]
    public function storesTidy(Request $request, CourseStoreDeduplicator $deduplicator): Response
    {
        $this->guard($request);
        $done = $deduplicator->apply($this->getUser());
        $this->addFlash($done !== [] ? 'success' : 'warning', $done !== [] ? implode(' ', array_map(static fn (string $line): string => $line . '.', $done)) : 'Aucun magasin en double.');

        return $this->redirectToRoute('app_courses_stores');
    }

    /** Cherche sur Wikimedia le logo des enseignes qui n'en ont pas. */
    #[Route('/chains/logos', name: 'chain_logos', methods: ['POST'])]
    public function chainLogos(Request $request, CourseChainLogoService $logos): Response
    {
        $this->guard($request);
        try {
            $result = $logos->fetchMissing($this->getUser(), true);
            $this->addFlash('success', sprintf('Logos trouvés : %s. %s', $result['found'] !== [] ? implode(', ', $result['found']) : 'aucun', $result['missing'] !== [] ? 'Sans logo : ' . implode(', ', $result['missing']) . ' (vous pouvez envoyer le vôtre).' : ''));
        } catch (CourseExternalException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_courses_stores');
    }

    #[Route('/chains/{publicId}/logo', name: 'chain_logo', requirements: ['publicId' => self::ULID], methods: ['POST'])]
    public function chainLogo(string $publicId, Request $request, CourseChainRepository $chains, CourseChainRegistry $registry): Response
    {
        $this->guard($request);
        $user = $this->getUser();
        $registry->sync($user);
        $chain = $chains->findOneForUserByPublicId($user, $publicId) ?? throw $this->createNotFoundException('Enseigne introuvable.');
        $file = $request->files->get('logo');
        if ($request->request->getBoolean('remove')) {
            $this->pictures->remove($user, $chain->getPictureRef());
            $chain->setPictureRef(null);
            $this->addFlash('warning', sprintf('Logo de %s retiré.', $chain->getName()));
        } elseif ($file instanceof UploadedFile) {
            try {
                $picture = $this->pictures->fromUpload($user, $file, CoursePictureService::LOGO_SIZE, true);
                $this->pictures->remove($user, $chain->getPictureRef());
                $chain->setPictureRef($picture->getPublicId());
                $this->addFlash('success', sprintf('Logo de %s enregistré.', $chain->getName()));
            } catch (\InvalidArgumentException $exception) {
                $this->addFlash('error', $exception->getMessage());
            }
        } else {
            $this->addFlash('error', 'Choisissez une image.');
        }
        $this->entityManager->flush();

        return $this->redirectToRoute('app_courses_stores');
    }

    /**
     * @param array<string, mixed> $row quantity, unit, count
     */
    private function saveContent(CourseProduct $product, array $row): bool
    {
        $changed = false;
        $quantity = (float) str_replace(',', '.', (string) ($row['quantity'] ?? ''));
        $unit = (string) ($row['unit'] ?? '');
        if ($quantity > 0 && in_array($unit, [CourseProduct::UNIT_G, CourseProduct::UNIT_KG, CourseProduct::UNIT_ML, CourseProduct::UNIT_L], true)) {
            $product->setPackageQuantity($quantity)->setContentUnit($unit)->setContentSource('user');
            $changed = true;
        }
        $count = (float) str_replace(',', '.', (string) ($row['count'] ?? ''));
        if ($count > 0) {
            $product->setUnitCount($count)->setContentSource('user');
            $changed = true;
        }

        if ($changed) {
            // La proposition de Claude a ete confirmee ou corrigee: elle n'a plus lieu d'etre.
            $product->proposeContent(null, null)->proposeCount(null);
        }

        return $changed;
    }

    private function guard(Request $request): void
    {
        if (!$this->isCsrfTokenValid(CourseShopController::CSRF, (string) ($request->request->get('_token') ?? $request->headers->get('X-CSRF-Token')))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide : rechargez la page.');
        }
    }
}
