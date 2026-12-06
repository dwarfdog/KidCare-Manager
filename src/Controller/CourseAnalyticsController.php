<?php

namespace App\Controller;

use App\Entity\CourseProduct;
use App\Repository\CourseProductGroupRepository;
use App\Repository\CourseProductRepository;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CoursePriceAlerts;
use App\Service\Course\CourseProductManager;
use App\Service\Course\CourseProductOrganizer;
use App\Service\Course\CourseProductPriceAnalyticsService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Evolution du prix dans le temps et comparatif entre magasins pour un produit: une page HTML (selecteur
 * de produit + graphique), les donnees etant embarquees directement dans le HTML
 * (assets/controllers/course_price_chart_controller.js).
 */
#[Route('/courses/analytics', name: 'app_courses_analytics')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class CourseAnalyticsController extends AbstractController
{
    #[Route('', name: '', methods: ['GET'])]
    public function index(Request $request, CourseProductRepository $productRepository, CourseProductGroupRepository $groupRepository, CourseProductManager $productManager, CourseProductOrganizer $organizer, CourseProductPriceAnalyticsService $analytics, CourseCatalog $catalog, CoursePriceAlerts $alerts): Response
    {
        $context = $this->context($request, $productRepository, $productManager, $analytics);
        // Ce qui a bouge sur les produits d'habitude, sur la vue d'ensemble seulement.
        $context['alerts'] = $context['selectedProduct'] === null && trim((string) $request->query->get('group', '')) === '' ? $alerts->forUser($this->getUser()) : [];
        $context['alertRule'] = $alerts->rule();
        // Le catalogue, pour choisir les produits a comparer par famille et par nom usuel.
        $context['config'] = ['view' => 'compare', 'catalog' => $catalog->clientData($this->getUser()), 'stores' => [], 'state' => null, 'token' => '', 'urls' => ['compare' => $this->generateUrl('app_courses_analytics_compare'), 'card' => $this->generateUrl('app_courses_card', ['key' => 'g00000000000000000000000000'])]];

        // Un nom usuel: l'evolution du prix de tous ses articles, une courbe par enseigne.
        $group = trim((string) $request->query->get('group', '')) !== '' ? $groupRepository->findOneForUserByPublicId($this->getUser(), (string) $request->query->get('group')) : null;
        if ($group !== null && !$group->isArchived()) {
            $members = array_values(array_filter($context['products'], static fn (CourseProduct $product): bool => $product->getGroup() === $group));
            $catalogue = $analytics->catalogue($this->getUser(), $members);

            return $this->render('courses/analytics.html.twig', [
                'selectedProduct' => null,
                'selectedGroup' => $catalogue['groups'][0] ?? ['group' => $group, 'name' => $organizer->groupName($group), 'articles' => [], 'chains' => [], 'image' => null, 'category' => ''],
                'chart' => $analytics->evolutionByChain($this->getUser(), $members),
                'changes' => [],
                'basket' => ['stores' => [], 'products' => []],
            ] + $context);
        }

        return $this->render('courses/analytics.html.twig', $context + [
            'selectedGroup' => null,
            'chart' => $context['selectedProduct'] !== null ? $analytics->evolutionByChain($this->getUser(), [$context['selectedProduct']]) : null,
            'usualName' => $context['selectedProduct'] !== null ? $organizer->usualName($context['selectedProduct']) : null,
            'brand' => $context['selectedProduct'] !== null ? $organizer->brand($context['selectedProduct']) : null,
        ]);
    }

    /**
     * Comparaison de deux a quatre produits (noms usuels): leur dernier prix dans chaque enseigne, dans
     * leur unite de comparaison, et l'evolution de leur prix. Rendu seul: la page l'insere sans se recharger.
     */
    #[Route('/compare', name: '_compare', methods: ['GET'])]
    public function compare(Request $request, CourseCatalog $catalog): Response
    {
        // Fragment HTML appele par la page Comparer: ouvert seul, il s'afficherait sans mise en page.
        if (!$request->isXmlHttpRequest()) {
            return $this->redirectToRoute('app_courses_analytics', array_intersect_key($request->query->all(), ['product' => 1]));
        }
        $user = $this->getUser();
        $built = $catalog->build($user);
        $entries = [];
        foreach (array_slice(array_unique(array_map('strval', (array) $request->query->all('k'))), 0, 4) as $key) {
            $entry = $catalog->entry($user, $key);
            if ($entry !== null) {
                $entries[$key] = $entry;
            }
        }

        // Une ligne par enseigne, une colonne par produit; le moins cher de chaque colonne est marque.
        $cells = [];
        $best = [];
        // Un prix ancien n'est « le moins cher » que si aucune enseigne n'a de prix recent.
        $bestOld = [];
        // Nombre d'enseignes ou le prix du produit se compare: « le moins cher » n'a de sens qu'a partir de deux.
        $rivals = [];
        foreach ($entries as $key => $entry) {
            foreach ($catalog->chainPrices($user, $entry) as $row) {
                $cells[$row['chain']['key']][$key] = $row;
                if ($row['comparable']) {
                    $rivals[$key] = ($rivals[$key] ?? 0) + 1;
                    if (!isset($best[$key]) || [$row['old'], $row['value']] < [$bestOld[$key], $best[$key]]) {
                        $best[$key] = $row['value'];
                        $bestOld[$key] = $row['old'];
                    }
                }
            }
        }
        $chains = array_values(array_filter($built['chains'], static fn (array $chain): bool => isset($cells[$chain['key']])));
        usort($chains, static fn (array $a, array $b): int => [!$a['usual'], $a['name']] <=> [!$b['usual'], $b['name']]);

        // Une courbe par produit, tous achats confondus; seuls les produits compares dans la meme unite partagent le graphique.
        $series = [];
        $unitLabel = null;
        $apart = [];
        $slot = 0;
        foreach ($entries as $entry) {
            $unitLabel ??= $entry['unitLabel'];
            $index = $slot++;
            if ($entry['unitLabel'] !== $unitLabel) {
                $apart[] = $entry['name'];
                continue;
            }
            $points = [];
            foreach ($catalog->history($user, $entry)['series'] as $one) {
                foreach ($one['points'] as $point) {
                    $points[] = ['label' => $one['chain']] + $point;
                }
            }
            usort($points, static fn (array $a, array $b): int => $a['t'] <=> $b['t']);
            if ($points !== []) {
                $series[] = ['chain' => $entry['name'], 'slot' => $index, 'points' => $points];
            }
        }

        return $this->render('courses/_compare.html.twig', [
            'entries' => $entries,
            'chains' => $chains,
            'cells' => $cells,
            'best' => $best,
            'bestOld' => $bestOld,
            'rivals' => $rivals,
            'chart' => ['hasData' => $series !== [], 'unitLabel' => (string) $unitLabel, 'series' => $series],
            'points' => array_sum(array_map(static fn (array $one): int => count($one['points']), $series)),
            'apart' => $apart,
        ]);
    }

    /** @return array<string, mixed> */
    private function context(Request $request, CourseProductRepository $productRepository, CourseProductManager $productManager, CourseProductPriceAnalyticsService $analytics): array
    {
        $user = $this->getUser();
        $products = $productRepository->findActiveForUser($user);
        // Par ordre alphabetique: la liste compte vite des centaines de produits.
        usort($products, static fn (CourseProduct $a, CourseProduct $b): int => strcasecmp($productManager->name($a), $productManager->name($b)));
        $selected = $this->selectedProduct($request, $products);

        return [
            'products' => $products,
            'productManager' => $productManager,
            'selectedProduct' => $selected,
            'evolution' => $selected !== null ? $analytics->evolution($user, $selected) : null,
            'comparison' => $selected !== null ? $analytics->latestPricesByStore($user, $selected) : [],
            'germanName' => $selected !== null ? $productManager->germanName($selected) : null,
            'publicPrices' => $selected !== null ? $analytics->publicPrices($user, $selected) : [],
            'chainLabels' => $selected !== null ? $analytics->labelsByChain($user, $selected) : [],
            // Sans produit choisi: la vue d'ensemble.
            'changes' => $selected === null ? $analytics->priceChanges($user) : [],
            'basket' => $selected === null ? $analytics->basketByStore($user) : ['stores' => [], 'products' => []],
        ];
    }

    /** @param CourseProduct[] $products */
    private function selectedProduct(Request $request, array $products): ?CourseProduct
    {
        $requested = trim((string) $request->query->get('product', ''));
        foreach ($products as $product) {
            if ($requested === '' || $product->getPublicId() === $requested) {
                return $requested === '' ? null : $product;
            }
        }

        return null;
    }
}
