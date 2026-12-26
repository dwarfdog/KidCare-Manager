<?php

namespace App\Controller;

use App\Entity\User;
use App\EventSubscriber\BrowserCacheSubscriber;
use App\Form\ChangePasswordType;
use App\Form\DeleteAccountType;
use App\Form\ProfileType;
use App\Security\AdminAccounts;
use App\Security\PasswordCheck;
use App\Service\ActivityLogger;
use App\Service\EmailVerificationService;
use App\Service\UserAccountManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/account', name: 'app_account_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
class AccountController extends AbstractController
{
    use FreesSession;

    #[Route('', name: 'profile', methods: ['GET', 'POST'])]
    public function profile(
        Request $request,
        EntityManagerInterface $entityManager,
        EmailVerificationService $verificationService,
        ActivityLogger $activityLogger,
        AdminAccounts $admins,
    ): Response {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $previousEmail = $user->getEmail();
        $previousUsername = (string) $user->getUsername();
        $form = $this->createForm(ProfileType::class, $user, [
            'email_required' => $verificationService->isRequired(),
        ]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && (string) $user->getUsername() !== $previousUsername && $admins->isListedLogin((string) $user->getUsername())) {
            // Se renommer en l'identifiant d'un administrateur donnerait ses droits a la prochaine connexion.
            $form->get('username')->addError(new FormError('Cet identifiant est réservé. Choisissez-en un autre.'));
            $user->setUsername($previousUsername);
        }

        if ($form->isSubmitted() && $form->isValid()) {
            $token = null;
            if ($verificationService->isRequired() && $previousEmail !== $user->getEmail()) {
                try {
                    $verificationService->assertConfigured();
                } catch (\DomainException $exception) {
                    $form->get('email')->addError(new FormError($exception->getMessage()));

                    return $this->renderAccount($verificationService->isRequired(), $form->createView());
                }
                $user->setEmailVerified(false);
                $token = $verificationService->prepareVerification($user);
            }

            $entityManager->flush();
            if ($token !== null) {
                $verificationService->sendVerificationEmail($user, $token);
            }
            $activityLogger->record($user, 'account.profile_update', 'Profil utilisateur modifié.');
            $entityManager->flush();
            $this->addFlash('success', 'Profil mis à jour.');

            return $this->redirectToRoute('app_account_profile');
        }

        return $this->renderAccount($verificationService->isRequired(), $form->createView());
    }

    /**
     * Region: zone scolaire et jours feries d'Alsace-Moselle. La copie du calendrier scolaire est mise a jour
     * au passage quand elle manque, quand la zone change, ou sur demande.
     */
    #[Route('/region', name: 'region', methods: ['POST'])]
    public function region(Request $request, EntityManagerInterface $entityManager, \App\Service\SchoolHolidayProvider $schoolHolidays): Response
    {
        if (!$this->isCsrfTokenValid('account_region', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }
        $previous = $user->getSchoolZone();
        $user->setSchoolZone((string) $request->request->get('school_zone'))->setAlsaceMoselle($request->request->getBoolean('alsace_moselle'));
        $entityManager->flush();
        $zone = $user->getSchoolZone();
        if ($zone !== null && ($request->request->getBoolean('refresh') || $zone !== $previous || $schoolHolidays->needsRefresh($zone))) {
            $this->freeSession($request);
            try {
                $this->addFlash('success', sprintf('Région enregistrée. Calendrier scolaire de la zone %s mis à jour : %d périodes.', $zone, $schoolHolidays->refresh($zone)));
            } catch (\RuntimeException $exception) {
                $this->addFlash('warning', 'Région enregistrée. ' . $exception->getMessage() . ' La copie déjà enregistrée continue de servir.');
            }
        } else {
            $this->addFlash('success', 'Région enregistrée.');
        }

        return $this->redirectToRoute('app_account_profile');
    }

    #[Route('/password', name: 'password', methods: ['POST'])]
    public function password(
        Request $request,
        UserPasswordHasherInterface $passwordHasher,
        EntityManagerInterface $entityManager,
        ActivityLogger $activityLogger,
        EmailVerificationService $verificationService,
        PasswordCheck $passwordCheck,
    ): Response {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $form = $this->createForm(ChangePasswordType::class, null, [
            'action' => $this->generateUrl('app_account_password'),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $checked = $passwordCheck->check($user, (string) $form->get('currentPassword')->getData());
            if ($checked !== PasswordCheck::OK) {
                $form->get('currentPassword')->addError(new FormError($checked === PasswordCheck::BLOCKED ? $passwordCheck->blockedMessage($user) : 'Mot de passe actuel incorrect.'));

                return $this->renderAccount($verificationService->isRequired(), null, $form->createView());
            }

            $user->setPassword($passwordHasher->hashPassword($user, (string) $form->get('newPassword')->getData()));
            $activityLogger->record($user, 'account.password_update', 'Mot de passe utilisateur modifié.');
            $entityManager->flush();
            $this->addFlash('success', 'Mot de passe mis à jour.');
        }

        return $this->redirectToRoute('app_account_profile');
    }

    #[Route('/delete', name: 'delete', methods: ['POST'])]
    public function delete(
        Request $request,
        UserAccountManager $accountManager,
        TokenStorageInterface $tokenStorage,
        EmailVerificationService $verificationService,
        PasswordCheck $passwordCheck,
    ): Response {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $form = $this->createForm(DeleteAccountType::class);
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid()) {
            return $this->notDeleted($request, $form) ?? $this->renderAccount($verificationService->isRequired(), null, null, $form->createView());
        }

        $checked = $passwordCheck->check($user, (string) $form->get('currentPassword')->getData());
        if ($checked !== PasswordCheck::OK) {
            $form->get('currentPassword')->addError(new FormError($checked === PasswordCheck::BLOCKED ? $passwordCheck->blockedMessage($user) : 'Mot de passe actuel incorrect.'));

            return $this->notDeleted($request, $form) ?? $this->renderAccount($verificationService->isRequired(), null, null, $form->createView());
        }

        $accountManager->deleteAccount($user);
        $tokenStorage->setToken(null);
        $request->getSession()->invalidate();
        $this->addFlash('success', 'Votre compte a été supprimé.');

        // Le script de la page n'efface ce que garde l'appareil qu'avec cette confirmation
        // (assets/controllers/pwa_controller.js).
        $response = $request->isXmlHttpRequest()
            ? $this->json(['deleted' => true, 'redirect' => $this->generateUrl('app_home')], 200, ['Cache-Control' => 'no-store'])
            : $this->redirectToRoute('app_home');
        $response->headers->set(BrowserCacheSubscriber::HEADER, BrowserCacheSubscriber::CACHE);

        return $response;
    }

    /** Suppression refusee, dite au script de la page qui l'a demandee; null pour un envoi ordinaire du formulaire. */
    private function notDeleted(Request $request, FormInterface $form): ?Response
    {
        if (!$request->isXmlHttpRequest()) {
            return null;
        }
        $messages = [];
        foreach ($form->getErrors(true) as $error) {
            $messages[] = $error->getMessage();
        }

        return $this->json(['deleted' => false, 'message' => implode(' ', $messages) ?: 'La demande n\'a pas été comprise.'], 422, ['Cache-Control' => 'no-store']);
    }

    private function renderAccount(bool $emailRequired, mixed $profileForm = null, mixed $passwordForm = null, mixed $deleteForm = null): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $this->render('account/profile.html.twig', [
            'profileForm' => $profileForm ?? $this->createForm(ProfileType::class, $user, ['email_required' => $emailRequired])->createView(),
            'passwordForm' => $passwordForm ?? $this->createForm(ChangePasswordType::class, null, [
                'action' => $this->generateUrl('app_account_password'),
            ])->createView(),
            'deleteForm' => $deleteForm ?? $this->createForm(DeleteAccountType::class, null, [
                'action' => $this->generateUrl('app_account_delete'),
            ])->createView(),
            'emailRequired' => $emailRequired,
        ]);
    }
}
