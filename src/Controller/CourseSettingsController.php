<?php

namespace App\Controller;

use App\Entity\CourseSettings;
use App\Repository\CourseAiUsageRepository;
use App\Repository\CourseSettingsRepository;
use App\Service\Course\Ai\CourseAiReader;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Reglages de la partie Courses: lecture par Claude (modele, lecture automatique, plafond du mois,
 * compteur) et age au-dela duquel un prix releve est signale comme ancien.
 */
#[Route('/courses/settings', name: 'app_courses_settings')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
class CourseSettingsController extends AbstractController
{
    #[Route('', name: '', methods: ['GET', 'POST'])]
    public function settings(Request $request, CourseSettingsRepository $settingsRepository, CourseAiReader $aiReader, CourseAiUsageRepository $usageRepository, EntityManagerInterface $entityManager): Response
    {
        $settings = $settingsRepository->forUser($this->getUser());

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('courses_settings', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException('Token CSRF invalide.');
            }
            $settings
                ->setAiAutoEnabled($request->request->getBoolean('aiAutoEnabled'))
                ->setAiModel((string) $request->request->get('aiModel', CourseSettings::DEFAULT_AI_MODEL))
                ->setAiMonthlyCap($request->request->getInt('aiMonthlyCap', 50))
                ->setAutoConfirmSure($request->request->getBoolean('autoConfirmSure'))
                ->setProductResearchAuto($request->request->getBoolean('productResearchAuto'))
                ->setProductAiModel((string) $request->request->get('productAiModel', CourseSettings::DEFAULT_AI_MODEL))
                ->setProductResearchMonthlyCap($request->request->getInt('productResearchMonthlyCap', 0))
                ->setPriceMaxAgeDays($request->request->getInt('priceMaxAgeDays', 180));
            $entityManager->flush();
            $this->addFlash('success', 'Les réglages sont enregistrés.');

            return $this->redirectToRoute('app_courses_settings');
        }

        return $this->render('courses/settings.html.twig', [
            'settings' => $settings,
            'models' => CourseSettings::AI_MODELS,
            'usage' => $aiReader->monthSummary($this->getUser()),
            'productUsage' => $usageRepository->productMonthSummary($this->getUser(), new \DateTimeImmutable()),
            'tidyUsage' => $usageRepository->productMonthSummary($this->getUser(), new \DateTimeImmutable(), \App\Entity\CourseAiUsage::PURPOSE_TIDY),
            'priceUsage' => $usageRepository->productMonthSummary($this->getUser(), new \DateTimeImmutable(), \App\Entity\CourseAiUsage::PURPOSE_PRICES),
        ]);
    }
}
