<?php

namespace App\Controller;

use App\Entity\CourseSettings;
use App\Repository\CourseAiUsageRepository;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseSettingsRepository;
use App\Service\Course\Ai\CourseAiBudget;
use App\Service\Course\Ai\CourseAiReader;
use App\Service\Course\Ai\CourseProductResearcher;
use App\Service\Course\CourseBudgetManager;
use App\Service\Course\CourseBudgetStatus;
use App\Service\FrenchNumber;
use App\Service\RequestText;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Reglages de la partie Courses: budget Claude du compte (palier, consomme du mois), lecture par Claude (modele,
 * lecture automatique, compteur), age au-dela duquel un prix releve est ancien, parcours de courses (nombre de magasins
 * au plus, gain minimal qui justifie un magasin de plus) et mode avance (recherche payante des prix du jour).
 * « Budget courses » (objectif de depenses, sans rapport avec le budget Claude) a son propre formulaire: budget().
 */
#[Route('/courses/settings', name: 'app_courses_settings')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
class CourseSettingsController extends AbstractController
{
    private const BUDGET_DRAFT = 'course_budget_draft';

    #[Route('', name: '', methods: ['GET', 'POST'])]
    public function settings(Request $request, CourseSettingsRepository $settingsRepository, CourseAiReader $aiReader, CourseAiUsageRepository $usageRepository, EntityManagerInterface $entityManager, CourseAiBudget $budget, CourseCategoryRepository $categories, CourseBudgetStatus $spending, CourseProductResearcher $researcher): Response
    {
        $settings = $settingsRepository->forUser($this->getUser());

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('courses_settings', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException('Token CSRF invalide.');
            }
            $kept = [];
            // Une valeur vide ou illisible est refusee: le reglage garde la sienne, et la page le dit.
            $age = RequestText::whole($request->request->get('priceMaxAgeDays', (string) $settings->getPriceMaxAgeDays()));
            if ($age === null || $age < 7 || $age > 3650) {
                $kept[] = sprintf('« Un prix est signalé comme ancien après » garde sa valeur (%d jours) : « %s » n\'est pas un nombre entier de 7 à 3650.', $settings->getPriceMaxAgeDays(), mb_substr(trim(RequestText::of($request->request->all()['priceMaxAgeDays'] ?? null)), 0, 40));
            }
            $gain = FrenchNumber::parse($request->request->get('routeMinGain', (string) $settings->getRouteMinGain()));
            if ($gain === null || $gain < 0 || $gain > 999) {
                $kept[] = sprintf('« Un magasin de plus à partir de » garde sa valeur (%s) : « %s » n\'est pas un montant de 0 à 999.', FrenchNumber::money($settings->getRouteMinGain()), mb_substr(trim(RequestText::of($request->request->all()['routeMinGain'] ?? null)), 0, 40));
            }
            $settings
                ->setAiAutoEnabled($request->request->getBoolean('aiAutoEnabled'))
                ->setAiModel((string) $request->request->get('aiModel', CourseSettings::DEFAULT_AI_MODEL))
                ->setAutoConfirmSure($request->request->getBoolean('autoConfirmSure'))
                ->setProductResearchAuto($request->request->getBoolean('productResearchAuto'))
                ->setProductAiModel((string) $request->request->get('productAiModel', CourseSettings::DEFAULT_AI_MODEL))
                ->setPriceMaxAgeDays($age !== null && $age >= 7 && $age <= 3650 ? $age : $settings->getPriceMaxAgeDays())
                ->setRouteMaxStores($request->request->getInt('routeMaxStores', 2))
                ->setRouteMinGain($gain !== null && $gain >= 0 && $gain <= 999 ? $gain : $settings->getRouteMinGain())
                ->setDayPricesEnabled($request->request->getBoolean('dayPricesEnabled'));
            // « À racheter bientôt »: familles cochees = exclues. Le champ temoin dit que les cases etaient dans la
            // page envoyee.
            if ($request->request->has('rebuyFamilies')) {
                $excluded = $request->request->all('rebuyExcluded');
                foreach ($categories->findActiveForUser($this->getUser()) as $category) {
                    $category->setRebuyExcluded(in_array($category->getPublicId(), $excluded, true));
                }
            }
            $entityManager->flush();
            if ($kept === []) {
                $this->addFlash('success', 'Les réglages sont enregistrés.');
            } else {
                $this->addFlash('error', implode(' ', $kept) . ' Les autres réglages sont enregistrés.');
            }

            return $this->redirectToRoute('app_courses_settings');
        }

        // Saisie du « Budget courses » refusee: elle revient a l'ecran telle quelle, une fois (pas dans la copie faite
        // pour le mode sans reseau).
        $draft = $request->headers->has('X-Maisonnee-Copie') ? null : $request->getSession()->remove(self::BUDGET_DRAFT);

        return $this->render('courses/settings.html.twig', [
            'spending' => $spending->inForce($this->getUser()),
            'spendingDraft' => is_array($draft) ? $draft : null,
            'settings' => $settings,
            'families' => $categories->findActiveForUser($this->getUser()),
            'budget' => $budget->status($this->getUser()),
            'researchAside' => $researcher->setAside($this->getUser()),
            'models' => CourseSettings::AI_MODELS,
            'modelPrices' => array_column(\App\Service\Course\Ai\CourseAiPricing::models(), null, 'id'),
            'usage' => $aiReader->monthSummary($this->getUser()),
            'cache' => $usageRepository->cacheMonthSummary($this->getUser(), new \DateTimeImmutable()),
            'unanswered' => $usageRepository->unansweredOfMonth($this->getUser(), new \DateTimeImmutable()),
            'productUsage' => $usageRepository->productMonthSummary($this->getUser(), new \DateTimeImmutable()),
            'tidyUsage' => $usageRepository->productMonthSummary($this->getUser(), new \DateTimeImmutable(), \App\Entity\CourseAiUsage::PURPOSE_TIDY),
            'priceUsage' => $usageRepository->productMonthSummary($this->getUser(), new \DateTimeImmutable(), \App\Entity\CourseAiUsage::PURPOSE_PRICES),
            'lineUsage' => $usageRepository->productMonthSummary($this->getUser(), new \DateTimeImmutable(), \App\Entity\CourseAiUsage::PURPOSE_LINES),
            'labelUsage' => $usageRepository->productMonthSummary($this->getUser(), new \DateTimeImmutable(), \App\Entity\CourseAiUsage::PURPOSE_LABEL),
        ]);
    }

    /**
     * « Budget courses »: objectif global, familles comptees et objectifs par famille, a partir de la periode de paie
     * en cours.
     */
    #[Route('/budget', name: '_budget', methods: ['POST'])]
    public function budget(Request $request, CourseBudgetManager $manager): Response
    {
        if (!$this->isCsrfTokenValid('courses_settings_budget', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $amount = (string) $request->request->get('amount', '');
        $counted = array_values($request->request->all('counted'));
        $amounts = $request->request->all('amounts');
        try {
            $result = $manager->save($this->getUser(), $amount, $counted, $amounts);
        } catch (\InvalidArgumentException $error) {
            $request->getSession()->set(self::BUDGET_DRAFT, ['amount' => $amount, 'counted' => $counted, 'amounts' => $amounts]);
            $this->addFlash('error', $error->getMessage() . ' Rien n\'a été enregistré.');

            return $this->redirectToRoute('app_courses_settings', ['_fragment' => 'budget-courses']);
        }
        $this->addFlash('success', match (true) {
            !$result['saved'] => 'Aucun montant indiqué : aucun objectif de dépenses n\'est enregistré.',
            $result['removed'] => 'L\'objectif de dépenses est retiré à partir de la période en cours. Les périodes passées gardent le leur.',
            default => 'Le budget courses est enregistré : il vaut pour la période en cours et les suivantes.',
        });
        if ($result['tooMuch'] !== null) {
            $this->addFlash('warning', sprintf('La somme de vos objectifs par famille (%s) est plus grande que l\'objectif global. Les deux sont enregistrés tels quels.', FrenchNumber::money($result['tooMuch'] / 100)));
        }
        if ($result['ignored'] !== []) {
            $this->addFlash('warning', 'Montant non gardé, car la famille n\'est pas comptée : ' . implode(', ', $result['ignored']) . '.');
        }

        return $this->redirectToRoute('app_courses_settings', ['_fragment' => 'budget-courses']);
    }

    /** L'utilisateur choisit son palier de budget Claude: il attend alors d'etre marque paye. */
    #[Route('/plan', name: '_plan', methods: ['POST'])]
    public function plan(Request $request, CourseAiBudget $budget, EntityManagerInterface $entityManager): Response
    {
        if (!$this->isCsrfTokenValid('courses_settings_plan', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $status = $budget->status($this->getUser());
        if ($status['admin']) {
            $this->addFlash('error', 'Un compte administrateur n\'a pas de palier : son garde-fou se règle dans Administration.');
        } elseif (!$budget->choose($this->getUser(), $request->request->getInt('plan'))) {
            $this->addFlash('error', 'Choisissez un des paliers proposés.');
        } else {
            $entityManager->flush();
            $after = $budget->status($this->getUser());
            $this->addFlash('success', $after['awaiting']
                ? sprintf('Palier de %s par mois choisi : il s\'ouvrira dès qu\'il sera marqué payé.%s', FrenchNumber::money($after['chosen'], 0, '$'), $after['paid'] !== null ? sprintf(' D\'ici là, votre palier de %s reste actif.', FrenchNumber::money($after['paid'], 0, '$')) : '')
                : sprintf('Votre palier de %s par mois est déjà payé : rien ne change.', FrenchNumber::money($after['chosen'], 0, '$')));
        }

        return $this->redirectToRoute('app_courses_settings');
    }
}
