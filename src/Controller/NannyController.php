<?php

namespace App\Controller;

use App\Service\FrenchCount;
use App\Service\KidCareContext;
use App\Service\CareCycleGenerator;
use App\Service\BankAccountManager;
use App\Repository\MonthlyPaymentRepository;
use App\Repository\BankAccountRepository;
use App\Repository\BankHouseholdMemberRepository;
use App\Repository\CareTemplateRepository;
use App\Repository\NannyAssignmentRepository;
use App\Entity\NannyAssignment;
use App\Entity\Nanny;
use App\Entity\NannyRate;
use App\Form\NannyRateType;
use App\Form\NannyType;
use App\Repository\NannyRepository;
use App\Repository\NannyRateRepository;
use App\Service\ActivityLogger;
use App\Service\ApplicationSettings;
use App\Service\NannyManager;
use App\Service\NannyRateManager;
use App\Service\RequestText;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/nanny', name: 'app_nanny_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
class NannyController extends AbstractController
{
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(
        Request $request,
        NannyRepository $nannyRepository,
        NannyRateRepository $rateRepository,
        ApplicationSettings $settings,
        NannyAssignmentRepository $assignments,
    ): Response {
        $user = $this->getUser();
        $nannies = $nannyRepository->findAssignedToUser($user);
        // Une seule nounou, aucune detachee, ni recherche ni demande de liste: la fiche s'ouvre directement.
        // "?liste=1" (lien « Toutes les nounous ») garde l'acces a la liste, a la recherche et au rattachement.
        if (count($nannies) === 1 && !$request->query->has('liste') && !$request->query->has('q') && $assignments->findDetachedForUser($user) === []) {
            return $this->redirectToRoute('app_nanny_show', ['publicId' => $nannies[0]->getPublicId()]);
        }
        $ratesByNanny = [];

        foreach ($nannies as $nanny) {
            $ratesByNanny[$nanny->getPublicId()] = $rateRepository->findForUserAndNanny($user, $nanny);
        }

        return $this->render('nanny/index.html.twig', [
            'nannies' => $nannies,
            'rates_by_nanny' => $ratesByNanny,
            'search_results' => $nannyRepository->searchAttachable($user, $request->query->get('q')),
            'detached' => $assignments->findDetachedForUser($user),
            'query' => $request->query->get('q', ''),
            'currency' => $settings->currency(),
        ]);
    }

    #[Route('/new', name: 'new', methods: ['GET', 'POST'])]
    public function new(
        Request $request,
        NannyManager $nannyManager,
        EntityManagerInterface $entityManager,
    ): Response {
        $nanny = new Nanny();
        $form = $this->createForm(NannyType::class, $nanny);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $nannyManager->createAndAttach($this->getUser(), $nanny);
                $entityManager->flush();
            } catch (\DomainException $exception) {
                $this->addFlash('error', $exception->getMessage());

                return $this->render('nanny/new.html.twig', ['form' => $form]);
            }

            $this->addFlash('success', 'La nounou a été créée et rattachée à votre compte.');

            return $this->redirectToRoute('app_nanny_index');
        }

        return $this->render('nanny/new.html.twig', ['form' => $form]);
    }

    #[Route('/{publicId}/edit', name: 'edit', methods: ['GET', 'POST'])]
    public function edit(
        string $publicId,
        Request $request,
        NannyRepository $nannyRepository,
        EntityManagerInterface $entityManager,
        ActivityLogger $activityLogger,
    ): Response {
        $nanny = $this->getEditableNanny($publicId, $nannyRepository);
        $form = $this->createForm(NannyType::class, $nanny);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if ($nannyRepository->findDuplicateIdentity($nanny) !== null) {
                $this->addFlash('error', 'Une nounou avec la même identité et adresse existe déjà.');

                return $this->render('nanny/edit.html.twig', ['nanny' => $nanny, 'form' => $form]);
            }

            $activityLogger->record($this->getUser(), 'nanny.update', 'Informations nounou modifiées.', [
                'nanny' => $nanny->getFullName(),
            ]);
            $entityManager->flush();
            $this->addFlash('success', 'Les informations ont été mises à jour.');

            return $this->redirectToRoute('app_nanny_show', ['publicId' => $nanny->getPublicId()]);
        }

        return $this->render('nanny/edit.html.twig', ['nanny' => $nanny, 'form' => $form]);
    }

    /**
     * Fiche d'une nounou: coordonnees, tarifs, reglages (enfant, paiement, semaines) et totaux par annee.
     */
    #[Route('/{publicId}', name: 'show', requirements: ['publicId' => '[0-9A-HJKMNP-TV-Z]{26}'], methods: ['GET'])]
    public function show(
        string $publicId,
        NannyRepository $nannyRepository,
        NannyRateRepository $rateRepository,
        NannyAssignmentRepository $assignments,
        CareTemplateRepository $templates,
        BankHouseholdMemberRepository $members,
        BankAccountRepository $accounts,
        BankAccountManager $accountManager,
        MonthlyPaymentRepository $payments,
        CareCycleGenerator $cycles,
        KidCareContext $context,
        ApplicationSettings $settings,
    ): Response {
        $user = $this->getUser();
        $nanny = $this->getAssignedNanny($publicId, $nannyRepository);
        $context->remember($nanny);
        $assignment = $assignments->findActive($user, $nanny);
        $years = [];
        foreach ($payments->findFiltered($user, $nanny->getPublicId()) as $payment) {
            $year = substr((string) $payment->getMonth(), 0, 4);
            $years[$year] ??= ['year' => $year, 'months' => 0, 'hours' => 0.0, 'meals' => 0, 'amount' => 0.0, 'paid' => 0.0];
            ++$years[$year]['months'];
            $years[$year]['hours'] += $payment->getTotalsHours();
            $years[$year]['meals'] += $payment->getTotalMeals();
            $years[$year]['amount'] += $payment->getCareAmount();
            $years[$year]['paid'] += $payment->getPaidAmount();
        }
        krsort($years);

        return $this->render('nanny/show.html.twig', [
            'nanny' => $nanny,
            'assignment' => $assignment,
            'rates' => $rateRepository->findForUserAndNanny($user, $nanny),
            'templates' => $templates->findByUserAndNanny($user, $nanny),
            'children' => array_values(array_filter($members->findActiveForUser($user), static fn ($member): bool => $member->isCaredChild())),
            'accounts' => array_values(array_filter($accounts->findActiveForUser($user), static fn ($account): bool => !$account->isLoan())),
            'accountManager' => $accountManager,
            'years' => array_values($years),
            'cycleWeek' => $assignment !== null ? $cycles->weekNumber($assignment, new \DateTimeImmutable('today')) : null,
            'currency' => $settings->currency(),
            'editable' => $nanny->getCreatedBy() === $user,
        ]);
    }

    /**
     * Reglages propres a ce rattachement: enfant par defaut, compte et jour de paiement, organisation des semaines.
     */
    #[Route('/{publicId}/settings', name: 'settings', requirements: ['publicId' => '[0-9A-HJKMNP-TV-Z]{26}'], methods: ['POST'])]
    public function settings(
        string $publicId,
        Request $request,
        NannyRepository $nannyRepository,
        NannyAssignmentRepository $assignments,
        CareTemplateRepository $templates,
        BankHouseholdMemberRepository $members,
        BankAccountRepository $accounts,
        CareCycleGenerator $cycles,
        EntityManagerInterface $entityManager,
    ): Response {
        if (!$this->isCsrfTokenValid('nanny_settings_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $user = $this->getUser();
        $nanny = $this->getAssignedNanny($publicId, $nannyRepository);
        $assignment = $assignments->findActive($user, $nanny);
        if ($assignment === null) {
            throw $this->createNotFoundException();
        }

        $child = $members->findOneForUser($user, (string) $request->request->get('default_child'));
        $assignment->setDefaultChild($child !== null && $child->isCaredChild() ? $child : null);
        $account = $accounts->findOneForUserByPublicId($user, (string) $request->request->get('payment_account'));
        $assignment->setPaymentAccount($account !== null && !$account->isLoan() && !$account->isArchived() ? $account : null);
        $day = trim((string) $request->request->get('payment_day'));
        $assignment->setPaymentDay($day !== '' ? (int) $day : null);

        // Cycle: seules les semaines qui portent au moins un template de cette nounou sont gardees.
        $allowed = [];
        foreach ($templates->findByUserAndNanny($user, $nanny) as $template) {
            $allowed[$template->getPublicId()] = true;
        }
        $weeks = [];
        foreach ($request->request->all('cycle') as $week) {
            $ids = array_values(array_filter(RequestText::all((array) $week), static fn (string $id): bool => isset($allowed[$id])));
            if ($ids !== []) {
                $weeks[] = $ids;
            }
        }
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $request->request->get('cycle_start'));
        $before = [$assignment->getWeekMode(), $assignment->getCycle(), $assignment->getCycleStart()?->format('Y-m-d'), $assignment->isCycleSkipHolidays()];
        $assignment
            ->setWeekMode((string) $request->request->get('week_mode'))
            ->setCycle($weeks)
            ->setCycleStart($start !== false ? \DateTime::createFromImmutable($start->modify('monday this week')) : null)
            ->setCycleWeeksAhead((int) $request->request->get('cycle_weeks_ahead', 4))
            ->setCycleSkipHolidays($request->request->getBoolean('cycle_skip_holidays'));
        if ($assignment->getWeekMode() === NannyAssignment::WEEK_CYCLE && !$assignment->usesCycle()) {
            $assignment->setWeekMode(NannyAssignment::WEEK_FLEXIBLE);
            $this->addFlash('warning', 'Le cycle demande au moins une semaine avec une semaine type et une date de début : les semaines restent flexibles.');
        }
        // Un cycle redefini repart de la semaine en cours; les gardes deja presentes ne sont pas doublees.
        if ($before !== [$assignment->getWeekMode(), $assignment->getCycle(), $assignment->getCycleStart()?->format('Y-m-d'), $assignment->isCycleSkipHolidays()]) {
            $assignment->setCycleGeneratedUntil(null);
        }
        $entityManager->flush();
        $created = 0;
        try {
            $created = $cycles->generate($user, $assignment);
        } catch (\DomainException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }
        $this->addFlash('success', $created > 0 ? FrenchCount::format('Réglages enregistrés. %d garde(s) créée(s) par le cycle.', $created) : 'Réglages enregistrés.');

        return $this->redirectToRoute('app_nanny_show', ['publicId' => $publicId]);
    }

    #[Route('/reattach/{assignmentId}', name: 'reattach', methods: ['POST'])]
    public function reattach(string $assignmentId, Request $request, NannyAssignmentRepository $assignments, NannyManager $nannyManager, EntityManagerInterface $entityManager): Response
    {
        if (!$this->isCsrfTokenValid('reattach_nanny_' . $assignmentId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $assignment = $assignments->findOneForUser($this->getUser(), $assignmentId);
        if ($assignment === null || $assignment->getDetachedAt() === null) {
            throw $this->createNotFoundException();
        }
        $nannyManager->reattach($this->getUser(), $assignment);
        $entityManager->flush();
        $this->addFlash('success', sprintf('%s est de nouveau rattachée : ses gardes, ses tarifs et ses paiements sont retrouvés.', $assignment->getNanny()?->getFullName()));

        return $this->redirectToRoute('app_nanny_show', ['publicId' => $assignment->getNanny()?->getPublicId()]);
    }

    #[Route('/attach/{publicId}', name: 'attach', methods: ['POST'])]
    public function attach(
        string $publicId,
        Request $request,
        NannyRepository $nannyRepository,
        NannyManager $nannyManager,
        EntityManagerInterface $entityManager,
    ): Response {
        if (!$this->isCsrfTokenValid('attach_nanny_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }

        $nanny = $nannyRepository->findOneByPublicId($publicId);
        if (!$nanny instanceof Nanny) {
            throw $this->createNotFoundException();
        }

        try {
            $nannyManager->attach($this->getUser(), $nanny);
            $entityManager->flush();
        } catch (\DomainException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('app_nanny_index');
        }
        $this->addFlash('success', 'La nounou a été rattachée à votre compte.');

        return $this->redirectToRoute('app_nanny_index');
    }

    #[Route('/attach-by-code', name: 'attach_by_code', methods: ['POST'])]
    public function attachByCode(
        Request $request,
        NannyRepository $nannyRepository,
        NannyManager $nannyManager,
        EntityManagerInterface $entityManager,
    ): Response {
        if (!$this->isCsrfTokenValid('attach_nanny_by_code', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }

        $nanny = $nannyRepository->findOneByInviteCode((string) $request->request->get('invite_code'));
        if (!$nanny instanceof Nanny) {
            $this->addFlash('error', 'Code de rattachement introuvable.');

            return $this->redirectToRoute('app_nanny_index');
        }

        try {
            $nannyManager->attach($this->getUser(), $nanny);
            $entityManager->flush();
        } catch (\DomainException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('app_nanny_index');
        }
        $this->addFlash('success', 'La nounou a été rattachée via le code.');

        return $this->redirectToRoute('app_nanny_index');
    }

    #[Route('/{publicId}/rate/new', name: 'rate_new', methods: ['GET', 'POST'])]
    public function newRate(
        string $publicId,
        Request $request,
        NannyRepository $nannyRepository,
        NannyRateManager $rateManager,
    ): Response {
        $nanny = $this->getAssignedNanny($publicId, $nannyRepository);
        $rate = new NannyRate();
        $rate->setUser($this->getUser())->setNanny($nanny);

        $form = $this->createForm(NannyRateType::class, $rate);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $rateManager->add($this->getUser(), $nanny, $rate);
            } catch (\DomainException $exception) {
                $this->addFlash('error', $exception->getMessage());

                return $this->render('nanny/rate_new.html.twig', ['nanny' => $nanny, 'form' => $form]);
            }

            $this->addFlash('success', 'Le tarif a été ajouté.');

            return $this->redirectToRoute('app_nanny_show', ['publicId' => $nanny->getPublicId()]);
        }

        return $this->render('nanny/rate_new.html.twig', ['nanny' => $nanny, 'form' => $form]);
    }

    #[Route('/{publicId}/rate/{ratePublicId}/edit', name: 'rate_edit', methods: ['GET', 'POST'])]
    public function editRate(
        string $publicId,
        string $ratePublicId,
        Request $request,
        NannyRepository $nannyRepository,
        NannyRateRepository $rateRepository,
        NannyRateManager $rateManager,
    ): Response {
        $nanny = $this->getAssignedNanny($publicId, $nannyRepository);
        $rate = $this->getRateForNanny($ratePublicId, $nanny, $rateRepository);
        $previousEffectiveFrom = \DateTimeImmutable::createFromInterface($rate->getEffectiveFrom());
        $rate->setNanny($nanny)->setUser($this->getUser());

        $form = $this->createForm(NannyRateType::class, $rate);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $rateManager->update($this->getUser(), $nanny, $rate, $previousEffectiveFrom);
            } catch (\DomainException $exception) {
                $this->addFlash('error', $exception->getMessage());

                return $this->render('nanny/rate_edit.html.twig', ['nanny' => $nanny, 'rate' => $rate, 'form' => $form]);
            }

            $this->addFlash('success', 'Le tarif a été modifié.');

            return $this->redirectToRoute('app_nanny_show', ['publicId' => $nanny->getPublicId()]);
        }

        return $this->render('nanny/rate_edit.html.twig', ['nanny' => $nanny, 'rate' => $rate, 'form' => $form]);
    }

    #[Route('/{publicId}/rate/{ratePublicId}/delete', name: 'rate_delete', methods: ['POST'])]
    public function deleteRate(
        string $publicId,
        string $ratePublicId,
        Request $request,
        NannyRepository $nannyRepository,
        NannyRateRepository $rateRepository,
        NannyRateManager $rateManager,
    ): Response {
        if (!$this->isCsrfTokenValid('delete_rate_' . $ratePublicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }

        $nanny = $this->getAssignedNanny($publicId, $nannyRepository);
        $rate = $this->getRateForNanny($ratePublicId, $nanny, $rateRepository);
        $rate->setNanny($nanny)->setUser($this->getUser());

        try {
            $rateManager->delete($this->getUser(), $nanny, $rate);
            $this->addFlash('success', 'Le tarif a été supprimé.');
        } catch (\DomainException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_nanny_show', ['publicId' => $nanny->getPublicId()]);
    }

    #[Route('/{publicId}/detach', name: 'detach', methods: ['POST'])]
    public function detach(
        string $publicId,
        Request $request,
        NannyRepository $nannyRepository,
        NannyManager $nannyManager,
        EntityManagerInterface $entityManager,
    ): Response {
        if (!$this->isCsrfTokenValid('detach_nanny_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }

        $nanny = $this->getAssignedNanny($publicId, $nannyRepository);

        try {
            $nannyManager->detach($this->getUser(), $nanny);
            $entityManager->flush();
            $this->addFlash('success', 'La nounou a été détachée. L\'historique payé reste consultable.');
        } catch (\DomainException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_nanny_index');
    }

    private function getAssignedNanny(string $publicId, NannyRepository $nannyRepository): Nanny
    {
        $nanny = $nannyRepository->findOneByPublicId($publicId);
        if (!$nanny instanceof Nanny || !$nanny->isAssignedTo($this->getUser())) {
            throw $this->createNotFoundException();
        }

        return $nanny;
    }

    private function getEditableNanny(string $publicId, NannyRepository $nannyRepository): Nanny
    {
        $nanny = $this->getAssignedNanny($publicId, $nannyRepository);
        if ($nanny->getCreatedBy() !== $this->getUser()) {
            throw $this->createAccessDeniedException('Seul le créateur initial peut modifier les données communes.');
        }

        return $nanny;
    }

    private function getRateForNanny(string $ratePublicId, Nanny $nanny, NannyRateRepository $rateRepository): NannyRate
    {
        $rate = $rateRepository->findOneForUserByPublicId($this->getUser(), $ratePublicId);
        if (!$rate instanceof NannyRate || $rate->getNannySnapshotKey() !== $nanny->getPublicId()) {
            throw $this->createNotFoundException();
        }

        return $rate;
    }
}
