<?php

namespace App\Controller;

use App\Service\FrenchNumber;
use App\Service\RequestText;
use Psr\Log\LoggerInterface;
use App\Twig\KidCareExtension;
use App\Service\KidCarePaymentLedger;
use App\Service\SchoolHolidayProvider;
use App\Service\FrenchHolidayCalendar;
use App\Repository\MonthlyPaymentRepository;
use App\Repository\NannyAssignmentRepository;
use App\Repository\CareSlotPresetRepository;
use App\Entity\BankHouseholdMember;
use App\Exception\CareConfirmationRequired;
use App\Repository\BankHouseholdMemberRepository;
use App\Service\KidCareContext;
use App\Entity\Care;
use App\Entity\Nanny;
use App\Entity\User;
use App\Repository\CareRepository;
use App\Repository\CareAbsenceRepository;
use App\Repository\CareTemplateRepository;
use App\Repository\NannyRepository;
use App\Service\ApplicationSettings;
use App\Service\CareManager;
use App\Service\CareStatusSynchronizer;
use App\Service\MonthlyPaymentCalculator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/care', name: 'app_care_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
class CareController extends AbstractController
{
    public function __construct(private readonly ?LoggerInterface $logger = null, private readonly ?BankHouseholdMemberRepository $members = null)
    {
    }

    #[Route('/planning/{publicId?}/{currentDate?}', name: 'index', methods: ['GET'])]
    public function index(
        CareRepository $careRepository,
        CareTemplateRepository $careTemplateRepository,
        NannyRepository $nannyRepository,
        ApplicationSettings $settings,
        KidCareContext $context,
        CareSlotPresetRepository $presets,
        NannyAssignmentRepository $assignments,
        ?string $publicId = null,
        ?string $currentDate = null,
    ): Response {
        $user = $this->getUser();
        $nanny = null;
        // Sans nounou dans l'adresse: la derniere ouverte, sinon la premiere.
        if ($publicId === null) {
            $nanny = $context->current($user);
            $publicId = $nanny?->getPublicId();
        }
        if ($publicId !== null && !$nanny instanceof Nanny) {
            $nanny = $nannyRepository->findOneByPublicId($publicId);
            if (!$nanny instanceof Nanny || !$nanny->isAssignedTo($user)) {
                $this->addFlash('warning', 'Vous n\'avez pas accès à cette nounou.');

                return $this->redirectToRoute('app_care_index');
            }
        }
        if ($nanny instanceof Nanny) {
            $context->remember($nanny);
        }
        $date = $this->isValidDate($currentDate) ? new \DateTime($currentDate) : new \DateTime();
        $assignment = $nanny instanceof Nanny ? $assignments->findActive($user, $nanny) : null;

        return $this->render('care/index.html.twig', [
            'selected_nanny' => $nanny,
            'assignment' => $assignment,
            'currentDate' => $date->format('Y-m-d'),
            'templates' => $nanny instanceof Nanny ? $careTemplateRepository->findByUserAndNanny($user, $nanny) : [],
            'presets' => $nanny instanceof Nanny ? $presets->findActive($user, $nanny) : [],
            'children' => $this->caredChildren(),
            'default_child' => $assignment?->getDefaultChild(),
            'time_suggestions' => $careRepository->frequentTimes($user, $nanny),
            'csrf_token' => $this->container->get('security.csrf.token_manager')->getToken('care_mutation')->getValue(),
            'default_start' => $settings->defaultCareStart(),
            'default_end' => $settings->defaultCareEnd(),
            'default_meals' => $settings->defaultCareMeals(),
        ]);
    }

    /**
     * Evenements du planning pour la periode affichee: gardes, indisponibilites, jours feries et
     * vacances scolaires. Le calendrier ne recoit jamais plus que ce qu'il montre.
     */
    #[Route('/events/{publicId}', name: 'events', methods: ['GET'])]
    public function events(
        string $publicId,
        Request $request,
        CareRepository $careRepository,
        NannyRepository $nannyRepository,
        CareAbsenceRepository $absenceRepository,
        CareStatusSynchronizer $statusSynchronizer,
        FrenchHolidayCalendar $holidays,
        SchoolHolidayProvider $schoolHolidays,
    ): JsonResponse {
        $user = $this->getUser();
        $nanny = $nannyRepository->findOneByPublicId($publicId);
        if (!$user instanceof User || !$nanny instanceof Nanny || !$nanny->isAssignedTo($user)) {
            return $this->json(['error' => 'La nounou n\'est pas valide.'], 404);
        }
        $from = \DateTimeImmutable::createFromFormat('!Y-m-d', substr((string) $request->query->get('start'), 0, 10));
        $to = \DateTimeImmutable::createFromFormat('!Y-m-d', substr((string) $request->query->get('end'), 0, 10));
        if ($from === false || $to === false || $to < $from || $from->diff($to)->days > 100) {
            return $this->json(['error' => 'Période invalide.'], 400);
        }
        $statusSynchronizer->synchronize($user, $nanny);
        $absences = $absenceRepository->findActiveFor($user, $nanny);
        $conflictingIds = $careRepository->conflictingCareIds($nanny);
        $events = [];
        // Un jour de marge: une garde de nuit commencee la veille deborde sur la periode.
        foreach ($careRepository->findBetween($user, $nanny, $from->modify('-1 day'), $to) as $care) {
            $absenceConflict = array_filter($absences, static fn ($absence): bool => $care->getStartDateTime() < $absence->getEndsAt() && $care->getEndDateTime() > $absence->getStartsAt());
            $events[] = $this->eventPayload($care, !$care->isCancelled() && ($absenceConflict !== [] || isset($conflictingIds[$care->getId()])));
        }
        foreach ($absences as $absence) {
            if ($absence->getEndsAt() < $from || $absence->getStartsAt() > $to) {
                continue;
            }
            $events[] = [
                'id' => 'absence-' . $absence->getPublicId(), 'title' => $absence->getTypeLabel(),
                'start' => $this->formatCalendarDateTime($absence->getStartsAt()), 'end' => $this->formatCalendarDateTime($absence->getEndsAt()),
                'editable' => false, 'displayOnly' => true, 'status' => 'absence', 'notes' => $absence->getNotes(),
                'backgroundColor' => '#7c3aed', 'borderColor' => '#6d28d9',
            ];
        }
        foreach ($holidays->between($from, $to, $user->isAlsaceMoselle()) as $day => $label) {
            $events[] = ['id' => 'holiday-' . $day, 'title' => $label, 'start' => $day, 'allDay' => true, 'display' => 'background', 'kind' => 'holiday', 'backgroundColor' => '#f43f5e'];
            $events[] = ['id' => 'holiday-time-' . $day, 'title' => $label, 'start' => $day . 'T00:00:00', 'end' => (new \DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d') . 'T00:00:00', 'display' => 'background', 'kind' => 'holiday', 'timed' => true, 'backgroundColor' => '#f43f5e'];
        }
        foreach ($schoolHolidays->between($user->getSchoolZone(), $from, $to) as $period) {
            $events[] = [
                'id' => 'school-' . $period->getId(), 'title' => $period->getLabel(),
                'start' => $period->getStartsOn()->format('Y-m-d'), 'end' => \DateTimeImmutable::createFromInterface($period->getEndsOn())->modify('+1 day')->format('Y-m-d'),
                'allDay' => true, 'display' => 'background', 'kind' => 'school', 'backgroundColor' => '#0ea5e9',
            ];
            $events[] = [
                'id' => 'school-time-' . $period->getId(), 'title' => $period->getLabel(),
                'start' => $period->getStartsOn()->format('Y-m-d') . 'T00:00:00', 'end' => \DateTimeImmutable::createFromInterface($period->getEndsOn())->modify('+1 day')->format('Y-m-d') . 'T00:00:00',
                'display' => 'background', 'kind' => 'school', 'timed' => true, 'backgroundColor' => '#0ea5e9',
            ];
        }

        return $this->json($events);
    }

    /**
     * Resume d'un mois pour le bandeau du planning: realise, prevu, et etat du paiement.
     */
    #[Route('/summary/{publicId}', name: 'summary', methods: ['GET'])]
    public function summary(string $publicId, Request $request, NannyRepository $nannyRepository, \App\Service\KidCareOutlook $outlook, ApplicationSettings $settings): JsonResponse
    {
        $user = $this->getUser();
        $nanny = $nannyRepository->findOneByPublicId($publicId);
        $month = \DateTimeImmutable::createFromFormat('!Y-m', (string) $request->query->get('month'));
        if (!$user instanceof User || !$nanny instanceof Nanny || !$nanny->isAssignedTo($user) || $month === false) {
            return $this->json(['error' => 'Demande invalide.'], 400);
        }
        $figures = $outlook->month($user, $nanny, $month->format('Y-m'));
        $payment = $figures['payment'];

        return $this->json([
            'month' => KidCareExtension::monthLabel($month->format('Y-m')),
            'realized' => $figures['realized'],
            'planned' => $figures['planned'],
            'expected' => $figures['expected'],
            'payment' => $payment === null ? null : [
                'url' => $this->generateUrl('app_monthly_payment_show', ['publicId' => $payment->getPublicId()]),
                'settled' => $payment->isPaid(),
                'due' => $payment->getTotalAmount(),
                'paid' => $payment->getPaidAmount(),
                'adjustment' => $payment->getAdjustmentAmount(),
            ],
            // Vrai quand le mois est termine: avant, il n'est pas encore a solder.
            'monthEnded' => $month->format('Y-m') < (new \DateTimeImmutable('today'))->format('Y-m'),
            'currency' => $settings->currency(),
        ]);
    }

    #[Route('/create', name: 'create', methods: ['POST'])]
    public function create(
        Request $request,
        NannyRepository $nannyRepository,
        CareManager $careManager,
        CareRepository $careRepository,
    ): JsonResponse {
        $this->assertValidCareCsrf($request);
        $payload = $this->jsonPayload($request);

        $nanny = $nannyRepository->findOneByPublicId(RequestText::of($payload['nanny'] ?? null));
        if (!$nanny instanceof Nanny || !$nanny->isAssignedTo($this->getUser())) {
            return $this->json(['error' => 'La nounou n\'est pas valide.'], 400);
        }

        try {
            $segments = $careManager->create(
                $this->getUser(),
                $nanny,
                $this->localDateTimeFromPayload($payload, 'start'),
                $this->localDateTimeFromPayload($payload, 'end'),
                $this->mealsFromPayload($payload),
                $this->childFromPayload($payload),
                $this->confirmedFromPayload($payload),
            );
        } catch (\Throwable $exception) {
            return $this->failure($exception);
        }

        return $this->json(['events' => array_map(
            fn (Care $care): array => $this->eventPayload($care, $this->hasScheduleConflict($care, $careRepository)),
            $segments,
        )], 201);
    }

    #[Route('/update/{publicId}', name: 'update', methods: ['PATCH'])]
    public function update(
        string $publicId,
        Request $request,
        CareRepository $careRepository,
        CareManager $careManager,
    ): JsonResponse {
        $this->assertValidCareCsrf($request);
        $care = $careRepository->findOneForUserByPublicId($this->getUser(), $publicId);
        if (!$care instanceof Care) {
            return $this->json(['error' => 'La garde est introuvable.'], 404);
        }

        $payload = $this->jsonPayload($request);
        try {
            $segments = $careManager->replace(
                $care,
                $this->localDateTimeFromPayload($payload, 'start'),
                $this->localDateTimeFromPayload($payload, 'end'),
                $this->mealsFromPayload($payload),
                $this->confirmedFromPayload($payload),
                $this->childFromPayload($payload),
                array_key_exists('member', $payload),
            );
        } catch (\Throwable $exception) {
            return $this->failure($exception);
        }

        return $this->json([
            'removed' => [$publicId],
            'events' => array_map(
                fn (Care $segment): array => $this->eventPayload($segment, $this->hasScheduleConflict($segment, $careRepository)),
                $segments,
            ),
        ]);
    }

    #[Route('/delete/{publicId}', name: 'delete', methods: ['DELETE'])]
    public function delete(
        string $publicId,
        Request $request,
        CareRepository $careRepository,
        CareManager $careManager,
    ): JsonResponse {
        $this->assertValidCareCsrf($request);
        $care = $careRepository->findOneForUserByPublicId($this->getUser(), $publicId);
        if (!$care instanceof Care) {
            return $this->json(['error' => 'La garde est introuvable.'], 404);
        }

        try {
            $careManager->delete($care, $this->confirmedFromPayload($this->jsonPayload($request)));
        } catch (\Throwable $exception) {
            return $this->failure($exception);
        }

        return $this->json(['success' => true]);
    }

    #[Route('/status/{publicId}', name: 'status', methods: ['PATCH'])]
    public function status(string $publicId, Request $request, CareRepository $careRepository, CareManager $careManager): JsonResponse
    {
        $this->assertValidCareCsrf($request);
        $care = $careRepository->findOneForUserByPublicId($this->getUser(), $publicId);
        if (!$care instanceof Care || !$care->getNanny() instanceof Nanny) {
            return $this->json(['error' => 'La garde est introuvable.'], 404);
        }
        $payload = $this->jsonPayload($request);
        try {
            $careManager->changeStatus(
                $care,
                RequestText::of($payload['status'] ?? null, Care::STATUS_PLANNED),
                isset($payload['reason']) ? RequestText::of($payload['reason']) : null,
                (bool) ($payload['remunerated'] ?? false),
                isset($payload['notes']) ? RequestText::of($payload['notes']) : null,
                $this->confirmedFromPayload($payload),
            );
        } catch (\Throwable $exception) {
            return $this->failure($exception);
        }

        return $this->json(['event' => $this->eventPayload($care, $this->hasScheduleConflict($care, $careRepository))]);
    }

    /**
     * Une regle metier refusee s'explique a l'utilisateur; toute autre erreur est journalisee et reste
     * generique, pour ne pas exposer de detail technique dans le navigateur.
     */
    private function failure(\Throwable $exception): JsonResponse
    {
        if ($exception instanceof CareConfirmationRequired) {
            return $this->json(['confirm' => $exception->reason, 'error' => $exception->getMessage()], 409);
        }
        if ($exception instanceof \DomainException || $exception instanceof \InvalidArgumentException) {
            return $this->json(['error' => $exception->getMessage()], 400);
        }
        $this->logger?->error('Erreur inattendue sur une garde.', ['exception' => $exception]);

        return $this->json(['error' => 'Une erreur inattendue est survenue. La garde n\'a pas été modifiée.'], 500);
    }

    private function eventPayload(Care $care, bool $conflict = false): array
    {
        $description = sprintf(
            'De %s à %s%s',
            $care->getStartDateTime()->format('H:i'),
            $care->getEndDateTime()->format('H:i'),
            $care->getMealsCount() > 0 ? sprintf('<br>%d repas', $care->getMealsCount()) : ''
        );

        return [
            'id' => $care->getPublicId(),
            'title' => FrenchNumber::decimal($care->getHoursCount()) . ' h',
            'hours' => $care->getHoursCount(),
            'start' => $this->formatCalendarDateTime($care->getStartDateTime()),
            'end' => $this->formatCalendarDateTime($care->getEndDateTime()),
            'meals' => $care->getMealsCount(),
            'description' => $description,
            'segment' => $care->isMultiSegment() ? sprintf('%d/%d', $care->getSegmentIndex(), $care->getSegmentTotal()) : null,
            'status' => $care->getStatus(),
            'statusLabel' => $care->isCancelled() ? 'Annulée' : ($care->isRealized() ? 'Réalisée' : 'Prévue'),
            'reason' => $care->getNonRealizationReason(),
            'remunerated' => $care->isBillable(),
            'notes' => $care->getNotes(),
            'member' => $care->getMember()?->getPublicId(),
            'memberName' => $care->getMember()?->getName(),
            'conflict' => $conflict,
            'backgroundColor' => $conflict ? '#dc2626' : ($care->isCancelled() ? '#64748b' : ($care->isRealized() ? '#0f766e' : '#2563eb')),
            'borderColor' => $conflict ? '#991b1b' : ($care->isCancelled() ? '#475569' : ($care->isRealized() ? '#115e59' : '#1d4ed8')),
        ];
    }

    private function hasScheduleConflict(Care $care, CareRepository $repository): bool
    {
        $nanny = $care->getNanny();

        return !$care->isCancelled()
            && $nanny instanceof Nanny
            && $repository->overlapsNannySchedule($nanny, $care->getStartDateTime(), $care->getEndDateTime(), $care);
    }

    private function localDateTimeFromPayload(array $payload, string $key): \DateTimeImmutable
    {
        $value = trim(RequestText::of($payload[$key] ?? null));
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $value) === 1) {
            $value .= ':00';
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/', $value) !== 1) {
            throw new \InvalidArgumentException('Horaire invalide.');
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $value);
        $errors = \DateTimeImmutable::getLastErrors();
        if (!$date || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new \InvalidArgumentException('Horaire invalide.');
        }

        return $date;
    }

    private function formatCalendarDateTime(\DateTimeInterface $dateTime): string
    {
        return $dateTime->format('Y-m-d\TH:i:s');
    }

    private function assertValidCareCsrf(Request $request): void
    {
        if (!$this->isCsrfTokenValid('care_mutation', (string) $request->headers->get('X-CSRF-Token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
    }

    private function jsonPayload(Request $request): array
    {
        $payload = json_decode($request->getContent(), true);

        return is_array($payload) ? $payload : [];
    }

    /** @return list<string> accords deja donnes par l'utilisateur pour cette modification */
    private function confirmedFromPayload(array $payload): array
    {
        return array_values(array_intersect([CareConfirmationRequired::OVERLAP, CareConfirmationRequired::SETTLED], RequestText::all((array) ($payload['confirm'] ?? []))));
    }

    private function childFromPayload(array $payload): ?BankHouseholdMember
    {
        $publicId = trim(RequestText::of($payload['member'] ?? null));
        if ($publicId === '' || $this->members === null) {
            return null;
        }
        $member = $this->members->findOneForUser($this->getUser(), $publicId);

        return $member !== null && $member->isCaredChild() && !$member->isArchived() ? $member : null;
    }

    /** @return list<BankHouseholdMember> enfants gardes, par ordre alphabetique */
    private function caredChildren(): array
    {
        if ($this->members === null) {
            return [];
        }

        return array_values(array_filter($this->members->findActiveForUser($this->getUser()), static fn (BankHouseholdMember $member): bool => $member->isCaredChild()));
    }

    private function mealsFromPayload(array $payload): int
    {
        return max(0, (int) ($payload['meals'] ?? 0));
    }

    private function isValidDate(?string $currentDate): bool
    {
        if ($currentDate === null || trim($currentDate) === '') {
            return false;
        }

        try {
            $date = new \DateTime($currentDate);

            return $date->format('Y-m-d') === $currentDate;
        } catch (\Throwable) {
            return false;
        }
    }
}
