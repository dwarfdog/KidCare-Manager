<?php

namespace App\Controller;

use App\Entity\CourseSettings;
use App\Repository\CourseAiUsageRepository;
use App\Repository\CourseSettingsRepository;
use App\Service\Course\Ai\CourseAiBudget;
use App\Service\Course\Ai\CourseAiReader;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Reglages de la partie Courses: budget Claude du compte (palier, consomme du mois), lecture par Claude
 * (modele, lecture automatique, compteur), age au-dela duquel un prix releve est ancien, parcours de courses (nombre de magasins au plus,
 * gain minimal qui justifie un magasin de plus) et mode avance (recherche payante des prix du jour).
 */
#[Route('/courses/settings', name: 'app_courses_settings')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
class CourseSettingsController extends AbstractController
{
    #[Route('', name: '', methods: ['GET', 'POST'])]
    public function settings(Request $request, CourseSettingsRepository $settingsRepository, CourseAiReader $aiReader, CourseAiUsageRepository $usageRepository, EntityManagerInterface $entityManager, CourseAiBudget $budget): Response
    {
        $settings = $settingsRepository->forUser($this->getUser());

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('courses_settings', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException('Token CSRF invalide.');
            }
            $settings
                ->setAiAutoEnabled($request->request->getBoolean('aiAutoEnabled'))
                ->setAiModel((string) $request->request->get('aiModel', CourseSettings::DEFAULT_AI_MODEL))
                ->setAutoConfirmSure($request->request->getBoolean('autoConfirmSure'))
                ->setProductResearchAuto($request->request->getBoolean('productResearchAuto'))
                ->setProductAiModel((string) $request->request->get('productAiModel', CourseSettings::DEFAULT_AI_MODEL))
                ->setPriceMaxAgeDays($request->request->getInt('priceMaxAgeDays', 180))
                ->setRouteMaxStores($request->request->getInt('routeMaxStores', 2))
                ->setRouteMinGain((float) str_replace(',', '.', (string) $request->request->get('routeMinGain', '3')))
                ->setDayPricesEnabled($request->request->getBoolean('dayPricesEnabled'));
            $entityManager->flush();
            $this->addFlash('success', 'Les réglages sont enregistrés.');

            return $this->redirectToRoute('app_courses_settings');
        }

        return $this->render('courses/settings.html.twig', [
            'settings' => $settings,
            'budget' => $budget->status($this->getUser()),
            'models' => CourseSettings::AI_MODELS,
            'modelPrices' => array_column(\App\Service\Course\Ai\CourseAiPricing::models(), null, 'id'),
            'usage' => $aiReader->monthSummary($this->getUser()),
            'productUsage' => $usageRepository->productMonthSummary($this->getUser(), new \DateTimeImmutable()),
            'tidyUsage' => $usageRepository->productMonthSummary($this->getUser(), new \DateTimeImmutable(), \App\Entity\CourseAiUsage::PURPOSE_TIDY),
            'priceUsage' => $usageRepository->productMonthSummary($this->getUser(), new \DateTimeImmutable(), \App\Entity\CourseAiUsage::PURPOSE_PRICES),
        ]);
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
                ? sprintf('Palier de %d $ par mois choisi : il s\'ouvrira dès qu\'il sera marqué payé.%s', $after['chosen'], $after['paid'] !== null ? sprintf(' D\'ici là, votre palier de %d $ reste actif.', $after['paid']) : '')
                : sprintf('Votre palier de %d $ par mois est déjà payé : rien ne change.', $after['chosen']));
        }

        return $this->redirectToRoute('app_courses_settings');
    }
}
