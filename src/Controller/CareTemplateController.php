<?php

namespace App\Controller;

use App\Entity\CareTemplate;
use App\Entity\Nanny;
use App\Form\CareTemplateType;
use App\Repository\CareSlotPresetRepository;
use App\Repository\CareTemplateRepository;
use App\Repository\NannyRateRepository;
use App\Repository\NannyRepository;
use App\Service\ActivityLogger;
use App\Service\ApplicationSettings;
use App\Service\RequestText;
use App\Service\TemplateApplicationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/care-template', name: 'app_care_template_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
class CareTemplateController extends AbstractController
{
    public function __construct(
        private readonly NannyRateRepository $rates,
        private readonly CareSlotPresetRepository $presets,
        private readonly NannyRepository $nannies,
        private readonly ApplicationSettings $settings,
    ) {
    }

    /** Page « Modèles »: trois sous-onglets (vignettes, semaines types, application en lot). */
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request, CareTemplateRepository $templateRepository): Response
    {
        $user = $this->getUser();
        $rows = [];
        foreach ($templateRepository->findForUser($user) as $template) {
            $rows[] = ['template' => $template] + $this->figures($template);
        }
        $tab = (string) $request->query->get('tab', 'vignettes');

        return $this->render('care_template/index.html.twig', [
            'rows' => $rows,
            'days' => CareTemplate::DAYS,
            'currency' => $this->settings->currency(),
            'presets' => $this->presets->findActive($user),
            'nannies' => $this->nannies->findAssignedToUser($user),
            'tab' => in_array($tab, ['vignettes', 'semaines', 'lot'], true) ? $tab : 'vignettes',
        ]);
    }

    /**
     * Applique plusieurs templates sur plusieurs semaines en une fois. Un creneau deja occupe n'est pas recree.
     */
    #[Route('/apply-batch', name: 'apply_batch', methods: ['POST'])]
    public function applyBatch(Request $request, CareTemplateRepository $templateRepository, TemplateApplicationService $applicationService): Response
    {
        if (!$this->isCsrfTokenValid('template_batch', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $user = $this->getUser();
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $request->request->get('start'));
        $weeks = max(1, min(8, (int) $request->request->get('weeks', 1)));
        $templates = [];
        foreach (array_slice(RequestText::all($request->request->all('templates')), 0, 20) as $publicId) {
            $template = $templateRepository->findOneForUserByPublicId($user, $publicId);
            if ($template instanceof CareTemplate && $template->getNanny() instanceof Nanny) {
                $templates[] = $template;
            }
        }
        if ($start === false || $templates === []) {
            $this->addFlash('error', 'Cochez au moins une semaine type et indiquez la première semaine.');

            return $this->redirectToRoute('app_care_template_index', ['tab' => 'lot']);
        }
        $monday = $start->modify('monday this week');
        $created = 0;
        $refused = 0;
        foreach ($templates as $template) {
            for ($week = 0; $week < $weeks; ++$week) {
                try {
                    $result = $applicationService->apply($user, $template, $monday->modify('+' . $week . ' weeks'));
                    $created += count($result['accepted']);
                    $refused += count($result['rejected']);
                } catch (\DomainException $exception) {
                    $this->addFlash('error', sprintf('%s : %s', $template->getName(), $exception->getMessage()));
                }
            }
        }
        $this->addFlash($created > 0 ? 'success' : 'warning', sprintf('%s créée%s sur %s%s.', $created > 1 ? $created . ' gardes' : $created . ' garde', $created > 1 ? 's' : '', $weeks > 1 ? $weeks . ' semaines' : '1 semaine', $refused > 0 ? sprintf(' ; %s laissé%s de côté (déjà occupé, mois soldé ou tarif manquant)', $refused > 1 ? $refused . ' créneaux' : '1 créneau', $refused > 1 ? 's' : '') : ''));

        return $this->redirectToRoute('app_care_index', ['publicId' => $templates[0]->getNanny()->getPublicId(), 'currentDate' => $monday->format('Y-m-d')]);
    }

    #[Route('/new', name: 'new', methods: ['GET', 'POST'])]
    public function new(
        Request $request,
        CareTemplateRepository $templateRepository,
        NannyRepository $nannyRepository,
        EntityManagerInterface $entityManager,
        ActivityLogger $activityLogger,
        ApplicationSettings $settings,
    ): Response {
        $template = new CareTemplate();
        $template->setUser($this->getUser());
        // Une seule nounou: elle est deja choisie (un clic de moins).
        $assigned = $nannyRepository->findAssignedToUser($this->getUser());
        if (count($assigned) === 1) {
            $template->setNanny($assigned[0]);
        }

        $form = $this->createForm(CareTemplateType::class, $template, [
            'nannies' => $assigned,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted()) {
            $template->setWeekSchedule($this->formatSchedule($request));
        }

        if ($form->isSubmitted() && $form->isValid()) {
            if (!$template->getNanny()?->isAssignedTo($this->getUser())) {
                throw $this->createAccessDeniedException();
            }

            if ($this->hasDuplicateName($templateRepository, $template)) {
                return $this->formView('care_template/new.html.twig', $template, $form);
            }

            if (!$this->validateTemplate($template)) {
                return $this->formView('care_template/new.html.twig', $template, $form);
            }

            $entityManager->persist($template);
            $activityLogger->record($this->getUser(), 'template.create', 'Template créé.', [
                'template' => $template->getName(),
                'nanny' => $template->getNanny()?->getFullName(),
            ]);
            $entityManager->flush();
            $this->addFlash('success', 'La semaine type a été créée.');

            return $this->redirectToRoute('app_care_template_index', ['tab' => 'semaines']);
        }

        return $this->formView('care_template/new.html.twig', $template, $form);
    }

    #[Route('/{publicId}/edit', name: 'edit', methods: ['GET', 'POST'])]
    public function edit(
        string $publicId,
        Request $request,
        CareTemplateRepository $templateRepository,
        NannyRepository $nannyRepository,
        EntityManagerInterface $entityManager,
        ActivityLogger $activityLogger,
        ApplicationSettings $settings,
    ): Response {
        $template = $templateRepository->findOneForUserByPublicId($this->getUser(), $publicId);
        if (!$template instanceof CareTemplate) {
            throw $this->createNotFoundException();
        }

        $form = $this->createForm(CareTemplateType::class, $template, [
            'nannies' => $nannyRepository->findAssignedToUser($this->getUser()),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted()) {
            $template->setWeekSchedule($this->formatSchedule($request));
        }

        if ($form->isSubmitted() && $form->isValid()) {
            if (!$template->getNanny()?->isAssignedTo($this->getUser())) {
                throw $this->createAccessDeniedException();
            }

            if ($this->hasDuplicateName($templateRepository, $template)) {
                return $this->formView('care_template/edit.html.twig', $template, $form);
            }

            if (!$this->validateTemplate($template)) {
                return $this->formView('care_template/edit.html.twig', $template, $form);
            }

            $activityLogger->record($this->getUser(), 'template.update', 'Template modifié.', [
                'template' => $template->getName(),
                'nanny' => $template->getNanny()?->getFullName(),
            ]);
            $entityManager->flush();
            $this->addFlash('success', 'La semaine type a été modifiée.');

            return $this->redirectToRoute('app_care_template_show', ['publicId' => $template->getPublicId()]);
        }

        return $this->formView('care_template/edit.html.twig', $template, $form);
    }

    #[Route('/show/{publicId}', name: 'show', methods: ['GET'])]
    public function show(string $publicId, CareTemplateRepository $templateRepository): Response
    {
        $template = $templateRepository->findOneForUserByPublicId($this->getUser(), $publicId);
        if (!$template instanceof CareTemplate) {
            throw $this->createNotFoundException();
        }

        return $this->render('care_template/show.html.twig', [
            'template' => $template,
            'days' => CareTemplate::DAYS,
            'figures' => $this->figures($template),
            'currency' => $this->settings->currency(),
        ]);
    }

    #[Route('/delete/{publicId}', name: 'delete', methods: ['POST'])]
    public function delete(
        string $publicId,
        Request $request,
        CareTemplateRepository $templateRepository,
        EntityManagerInterface $entityManager,
        ActivityLogger $activityLogger,
    ): Response {
        if (!$this->isCsrfTokenValid('delete_template_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }

        $template = $templateRepository->findOneForUserByPublicId($this->getUser(), $publicId);
        if (!$template instanceof CareTemplate) {
            throw $this->createNotFoundException();
        }

        $activityLogger->record($this->getUser(), 'template.delete', 'Template supprimé.', [
            'template' => $template->getName(),
            'nanny' => $template->getNanny()?->getFullName(),
        ]);
        $template->archive();
        $entityManager->flush();
        $this->addFlash('success', 'La semaine type a été supprimée (conservée pour mémoire dans les archives). Les gardes déjà créées ne changent pas.');

        return $this->redirectToRoute('app_care_template_index', ['tab' => 'semaines']);
    }

    #[Route('/duplicate/{publicId}', name: 'duplicate', methods: ['POST'])]
    public function duplicate(
        string $publicId,
        Request $request,
        CareTemplateRepository $templateRepository,
        EntityManagerInterface $entityManager,
        ActivityLogger $activityLogger,
    ): Response {
        if (!$this->isCsrfTokenValid('duplicate_template_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }

        $template = $templateRepository->findOneForUserByPublicId($this->getUser(), $publicId);
        if (!$template instanceof CareTemplate || !$template->getNanny() instanceof Nanny) {
            throw $this->createNotFoundException();
        }

        $copy = new CareTemplate();
        $copy
            ->setUser($this->getUser())
            ->setNanny($template->getNanny())
            ->setName($this->uniqueCopyName($templateRepository, $template))
            ->setWeekSchedule($template->getWeekSchedule());

        $entityManager->persist($copy);
        $activityLogger->record($this->getUser(), 'template.duplicate', 'Template dupliqué.', [
            'source' => $template->getPublicId(),
            'copy' => $copy->getName(),
        ]);
        $entityManager->flush();
        $this->addFlash('success', 'La semaine type a été dupliquée.');

        return $this->redirectToRoute('app_care_template_edit', ['publicId' => $copy->getPublicId()]);
    }

    #[Route('/preview/{publicId}', name: 'preview', methods: ['POST'])]
    public function preview(
        string $publicId,
        Request $request,
        CareTemplateRepository $templateRepository,
        TemplateApplicationService $applicationService,
        \Psr\Log\LoggerInterface $logger,
    ): JsonResponse {
        if (!$this->isCsrfTokenValid('apply_template_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }

        $template = $templateRepository->findOneForUserByPublicId($this->getUser(), $publicId);
        if (!$template instanceof CareTemplate || !$template->getNanny() instanceof Nanny) {
            throw $this->createNotFoundException();
        }

        try {
            $result = $applicationService->preview($this->getUser(), $template, $this->weekStartFromRequest($request));
        } catch (\DomainException|\InvalidArgumentException|\Symfony\Component\HttpKernel\Exception\BadRequestHttpException $exception) {
            return $this->json(['error' => $exception->getMessage()], 400);
        } catch (\Throwable $exception) {
            $logger->error('Apercu d\'une semaine type impossible.', ['exception' => $exception]);

            return $this->json(['error' => 'Une erreur inattendue est survenue : l\'aperçu n\'a pas pu être préparé.'], 500);
        }

        return $this->json($this->applicationPayload($result));
    }

    #[Route('/apply/{publicId}', name: 'apply', methods: ['POST'])]
    public function apply(
        string $publicId,
        Request $request,
        CareTemplateRepository $templateRepository,
        TemplateApplicationService $applicationService,
    ): Response {
        if (!$this->isCsrfTokenValid('apply_template_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }

        $template = $templateRepository->findOneForUserByPublicId($this->getUser(), $publicId);
        if (!$template instanceof CareTemplate || !$template->getNanny() instanceof Nanny) {
            throw $this->createNotFoundException();
        }

        $weekStart = $this->weekStartFromRequest($request);

        try {
            $result = $applicationService->apply($this->getUser(), $template, $weekStart);
        } catch (\DomainException|\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('app_care_index', [
                'publicId' => $template->getNanny()->getPublicId(),
                'currentDate' => $weekStart->format('Y-m-d'),
            ]);
        }

        if (count($result['accepted']) > 0) {
            $this->addFlash('success', sprintf('%s.', self::plural(count($result['accepted']), 'créneau appliqué', 'créneaux appliqués')));
        }
        if (count($result['rejected']) > 0) {
            $this->addFlash('warning', sprintf('%s.', self::plural(count($result['rejected']), 'créneau refusé', 'créneaux refusés')));
        }
        if (count($result['conflicts'] ?? []) > 0) {
            $this->addFlash('warning', sprintf('%s.', self::plural(count($result['conflicts']), 'conflit enregistré volontairement', 'conflits enregistrés volontairement')));
        }
        if (count($result['accepted']) === 0 && count($result['rejected']) === 0) {
            $this->addFlash('warning', 'Aucun créneau dans cette semaine type.');
        }

        return $this->redirectToRoute('app_care_index', [
            'publicId' => $template->getNanny()->getPublicId(),
            'currentDate' => $weekStart->format('Y-m-d'),
        ]);
    }

    /**
     * Formulaire d'une semaine type: la semaine en une grille, les vignettes a poser et les tarifs pour l'estimation.
     */
    private function formView(string $view, CareTemplate $template, FormInterface $form): Response
    {
        $user = $this->getUser();
        $week = [];
        foreach (CareTemplate::DAYS as $day => $label) {
            $config = $template->getWeekSchedule()[$day] ?? [];
            $week[$day] = [];
            foreach (($config['isActive'] ?? false) ? ($config['slots'] ?? []) : [] as $slot) {
                $week[$day][] = [
                    'startTime' => self::normalizeTime(RequestText::of($slot['startTime'] ?? null)),
                    'endTime' => self::normalizeTime(RequestText::of($slot['endTime'] ?? null)),
                    'mealsCount' => max(0, (int) ($slot['mealsCount'] ?? 0)),
                ];
            }
        }
        $rates = [];
        $today = new \DateTimeImmutable('today');
        foreach ($this->nannies->findAssignedToUser($user) as $nanny) {
            $rate = $this->rates->findApplicableRate($user, $nanny, $today);
            if ($rate !== null) {
                $rates[(string) $nanny->getId()] = ['hourly' => (float) $rate->getHourlyRate(), 'meal' => (float) $rate->getMealRate()];
            }
        }
        $presets = [];
        foreach ($this->presets->findActive($user) as $preset) {
            $presets[] = [
                'start' => $preset->getStartTime(),
                'end' => $preset->getEndTime(),
                'meals' => $preset->getMealsCount(),
                'label' => $preset->getLabel(),
                'nanny' => $preset->getNanny() !== null ? (string) $preset->getNanny()->getId() : null,
            ];
        }
        $days = [];
        foreach (CareTemplate::DAYS as $day => $label) {
            $days[] = ['key' => $day, 'label' => $label];
        }

        return $this->render($view, [
            'template' => $template,
            'form' => $form,
            'week_config' => [
                'days' => $days,
                'week' => $week,
                'presets' => $presets,
                'rates' => $rates === [] ? new \stdClass() : $rates,
                'nanny' => $template->getNanny() !== null ? (string) $template->getNanny()->getId() : '',
                'defaults' => ['start' => $this->settings->defaultCareStart(), 'end' => $this->settings->defaultCareEnd(), 'meals' => $this->settings->defaultCareMeals()],
                'currency' => $this->settings->currency(),
            ],
        ]);
    }

    /**
     * Chiffres d'une semaine type: creneaux et heures par jour, total de la semaine, cout au tarif en vigueur
     * aujourd'hui. Les heures sont arrondies au centieme par creneau, comme pour une garde.
     *
     * @return array{days: array<string, array{slots: list<array{start: string, end: string, meals: int, hours: float}>, hours: float}>, active_days: int, slots: int, hours: float, meals: int, cost: ?float}
     */
    private function figures(CareTemplate $template): array
    {
        $days = [];
        $hours = 0.0;
        $meals = 0;
        $slots = 0;
        $activeDays = 0;
        foreach (CareTemplate::DAYS as $day => $label) {
            $config = $template->getWeekSchedule()[$day] ?? [];
            $days[$day] = ['slots' => [], 'hours' => 0.0];
            foreach (($config['isActive'] ?? false) ? ($config['slots'] ?? []) : [] as $slot) {
                $startTime = self::normalizeTime(RequestText::of($slot['startTime'] ?? null));
                $endTime = self::normalizeTime(RequestText::of($slot['endTime'] ?? null));
                $start = \DateTimeImmutable::createFromFormat('!H:i', $startTime);
                $end = \DateTimeImmutable::createFromFormat('!H:i', $endTime);
                if ($start === false || $end === false) {
                    continue;
                }
                $minutes = intdiv($end->getTimestamp() - $start->getTimestamp(), 60);
                $slotHours = round(($minutes <= 0 ? $minutes + 1440 : $minutes) / 60, 2);
                $slotMeals = max(0, (int) ($slot['mealsCount'] ?? 0));
                $days[$day]['slots'][] = ['start' => $startTime, 'end' => $endTime, 'meals' => $slotMeals, 'hours' => $slotHours];
                $days[$day]['hours'] = round($days[$day]['hours'] + $slotHours, 2);
                $hours += $slotHours;
                $meals += $slotMeals;
                ++$slots;
            }
            usort($days[$day]['slots'], static fn (array $a, array $b): int => [$a['start'], $a['end']] <=> [$b['start'], $b['end']]);
            if ($days[$day]['slots'] !== []) {
                ++$activeDays;
            }
        }
        $user = $this->getUser();
        $rate = $template->getNanny() instanceof Nanny ? $this->rates->findApplicableRate($user, $template->getNanny(), new \DateTimeImmutable('today')) : null;

        return [
            'days' => $days,
            'active_days' => $activeDays,
            'slots' => $slots,
            'hours' => round($hours, 2),
            'meals' => $meals,
            'cost' => $rate !== null ? round($hours * $rate->getHourlyRate() + $meals * $rate->getMealRate(), 2) : null,
        ];
    }

    /** "07:00:00" comme "07:00" donnent "07:00"; une autre ecriture est rendue telle quelle (elle sera refusee). */
    private static function normalizeTime(string $time): string
    {
        $time = trim($time);

        return preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $time) === 1 ? substr($time, 0, 5) : $time;
    }

    private function formatSchedule(Request $request): array
    {
        $weekSchedule = $request->request->all('weekSchedule');
        $formatted = CareTemplate::emptyWeekSchedule();

        foreach (CareTemplate::DAYS as $day => $label) {
            $config = is_array($weekSchedule[$day] ?? null) ? $weekSchedule[$day] : [];
            $slots = array_values(array_filter(is_array($config['slots'] ?? null) ? $config['slots'] : [], 'is_array'));
            // Un jour est actif des qu'il porte un creneau.
            $isActive = filter_var($config['isActive'] ?? false, FILTER_VALIDATE_BOOLEAN) && $slots !== [];
            $formatted[$day] = [
                'isActive' => $isActive,
                'slots' => !$isActive ? [] : array_map(static fn (array $slot): array => [
                    'startTime' => self::normalizeTime(RequestText::of($slot['startTime'] ?? null)),
                    'endTime' => self::normalizeTime(RequestText::of($slot['endTime'] ?? null)),
                    'mealsCount' => max(0, (int) ($slot['mealsCount'] ?? 0)),
                ], $slots),
            ];
        }

        return $formatted;
    }

    private function validateTemplate(CareTemplate $template): bool
    {
        foreach ($template->getWeekSchedule() as $day => $config) {
            if (!($config['isActive'] ?? false)) {
                continue;
            }

            $label = CareTemplate::DAYS[$day] ?? $day;
            $intervals = [];
            foreach ($config['slots'] as $slot) {
                $start = \DateTimeImmutable::createFromFormat('!H:i', RequestText::of($slot['startTime'] ?? null));
                $end = \DateTimeImmutable::createFromFormat('!H:i', RequestText::of($slot['endTime'] ?? null));
                if ($start === false || $end === false || preg_match('/^\d{2}:\d{2}$/', (string) $slot['startTime']) !== 1 || preg_match('/^\d{2}:\d{2}$/', (string) $slot['endTime']) !== 1) {
                    $this->addFlash('error', sprintf('%s contient un horaire incomplet ou illisible : saisissez par exemple 06:45.', $label));

                    return false;
                }
                if ($start == $end) {
                    $this->addFlash('error', sprintf('%s contient un créneau dont la fin est égale au début.', $label));

                    return false;
                }
                if ($end < $start) {
                    $end = $end->modify('+1 day');
                }

                $intervals[] = [$start, $end];
            }

            usort($intervals, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
            for ($i = 0; $i < count($intervals) - 1; $i++) {
                if ($intervals[$i][1] > $intervals[$i + 1][0]) {
                    $this->addFlash('error', sprintf('%s contient des créneaux qui se chevauchent.', $label));

                    return false;
                }
            }
        }

        return true;
    }

    private function hasDuplicateName(CareTemplateRepository $templateRepository, CareTemplate $template): bool
    {
        $nanny = $template->getNanny();
        if (!$nanny instanceof Nanny) {
            return false;
        }

        if (!$templateRepository->existsForUserNannyAndName($this->getUser(), $nanny, (string) $template->getName(), $template)) {
            return false;
        }

        $this->addFlash('error', 'Une semaine type de ce nom existe déjà pour cette nounou.');

        return true;
    }

    private function weekStartFromRequest(Request $request): \DateTimeImmutable
    {
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $request->request->get('start'));
        if ($start === false) {
            throw new \Symfony\Component\HttpKernel\Exception\BadRequestHttpException('Semaine invalide.');
        }

        return $start->modify('monday this week')->setTime(0, 0);
    }

    private static function plural(int $count, string $one, string $many): string
    {
        return $count . ' ' . ($count > 1 ? $many : $one);
    }

    private function applicationPayload(array $result): array
    {
        return [
            'week_start' => $result['weekStart'],
            'accepted_count' => count($result['accepted']),
            'rejected_count' => count($result['rejected']),
            'conflicts' => $result['conflicts'] ?? [],
            // Chaque creneau refuse avec son motif (mois solde, tarif absent, garde deja la...).
            'rejected' => array_map(static fn (array $item): array => ['label' => (string) ($item['label'] ?? ''), 'reason' => (string) ($item['reason'] ?? '')], $result['rejected']),
        ];
    }

    private function uniqueCopyName(CareTemplateRepository $templateRepository, CareTemplate $template): string
    {
        $base = (string) $template->getName() . ' copie';
        $name = $base;
        $index = 2;

        while ($templateRepository->existsForUserNannyAndName($this->getUser(), $template->getNanny(), $name)) {
            $name = $base . ' ' . $index;
            $index++;
        }

        return $name;
    }
}
