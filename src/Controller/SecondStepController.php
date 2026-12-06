<?php

namespace App\Controller;

use App\Entity\User;
use App\Security\PasswordCheck;
use App\Security\SecondStep;
use App\Service\ActivityLogger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Seconde etape de connexion, dans « Compte et securite »: l'activer (QR code, puis un premier code pour prouver que
 * l'application d'authentification est bien reglee), voir une fois ses dix codes de secours, en demander de
 * nouveaux, la retirer. Chaque geste redemande le mot de passe; le retrait et les nouveaux codes demandent
 * en plus un code valide.
 */
#[Route('/account/second-step', name: 'app_account_second_step_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class SecondStepController extends AbstractController
{
    private const PENDING = 'second_step.pending_secret';
    private const FRESH = 'second_step.fresh_codes';

    public function __construct(
        private readonly SecondStep $secondStep,
        private readonly PasswordCheck $passwordCheck,
        private readonly EntityManagerInterface $entityManager,
        private readonly ActivityLogger $activityLogger,
    ) {
    }

    /** Prepare un secret (garde dans la session, pas encore dans le compte) et mene a l'ecran du QR code. */
    #[Route('/start', name: 'start', methods: ['POST'])]
    public function start(Request $request): Response
    {
        $user = $this->account($request, 'second_step_start');
        if ($this->secondStep->isEnabled($user)) {
            $this->addFlash('error', 'La seconde étape est déjà activée.');

            return $this->redirectToRoute('app_account_profile');
        }
        $request->getSession()->set(self::PENDING, $this->secondStep->newSecret());

        return $this->redirectToRoute('app_account_second_step_setup');
    }

    #[Route('/setup', name: 'setup', methods: ['GET'])]
    public function setup(Request $request): Response
    {
        $user = $this->account();
        $secret = (string) $request->getSession()->get(self::PENDING, '');
        if ($secret === '' || $this->secondStep->isEnabled($user)) {
            return $this->redirectToRoute('app_account_profile');
        }

        return $this->secret($this->render('account/second_step_setup.html.twig', [
            'secret' => trim(chunk_split($secret, 4, ' ')),
            'qr' => $this->secondStep->qrSvg($this->secondStep->uri($user, $secret)),
        ]));
    }

    /** Mot de passe et premier code justes: le secret est enregistre (chiffre), les codes de secours sont crees. */
    #[Route('/enable', name: 'enable', methods: ['POST'])]
    public function enable(Request $request): Response
    {
        $user = $this->account($request, 'second_step_enable');
        $secret = (string) $request->getSession()->get(self::PENDING, '');
        if ($secret === '' || $this->secondStep->isEnabled($user)) {
            return $this->redirectToRoute('app_account_profile');
        }
        // Les mots de passe faux sont comptes: au-dela de la limite, plus aucun n'est examine pendant un moment.
        $password = $this->passwordCheck->check($user, (string) $request->request->get('password'));
        if ($password !== PasswordCheck::OK) {
            $this->addFlash('error', $password === PasswordCheck::BLOCKED ? $this->passwordCheck->blockedMessage($user) : 'Mot de passe incorrect : la seconde étape n\'est pas activée.');

            return $this->redirectToRoute('app_account_second_step_setup');
        }
        if (($minutes = $this->secondStep->blockedMinutes($user)) > 0) {
            $this->addFlash('error', SecondStep::blockedMessage($minutes));

            return $this->redirectToRoute('app_account_second_step_setup');
        }
        if (!$this->secondStep->checkSecret($user, $secret, (string) $request->request->get('code'))) {
            $this->secondStep->recordFailure($user);
            $this->addFlash('error', 'Ce code n\'est pas le bon. Vérifiez que l\'heure de votre téléphone est juste, puis donnez le code affiché en ce moment.');

            return $this->redirectToRoute('app_account_second_step_setup');
        }
        $codes = $this->secondStep->enable($user, $secret);
        $this->secondStep->clearFailures($user);
        $this->activityLogger->record($user, 'account.second_step_enable', 'Seconde étape de connexion activée.');
        $this->entityManager->flush();
        $request->getSession()->remove(self::PENDING);
        $request->getSession()->set(self::FRESH, $codes);

        return $this->redirectToRoute('app_account_second_step_codes');
    }

    /** Les codes de secours, montres une seule fois: juste apres l'activation ou apres en avoir demande de nouveaux. */
    #[Route('/codes', name: 'codes', methods: ['GET'])]
    public function codes(Request $request): Response
    {
        $this->account();
        $codes = $request->getSession()->remove(self::FRESH);
        if (!is_array($codes) || $codes === []) {
            return $this->redirectToRoute('app_account_profile');
        }

        return $this->secret($this->render('account/second_step_codes.html.twig', ['codes' => $codes]));
    }

    #[Route('/codes', name: 'regenerate', methods: ['POST'])]
    public function regenerate(Request $request): Response
    {
        $user = $this->account($request, 'second_step_regenerate');
        if (!$this->confirmed($user, $request, 'les codes de secours ne sont pas changés')) {
            return $this->redirectToRoute('app_account_profile');
        }
        $codes = $this->secondStep->regenerate($user);
        $this->activityLogger->record($user, 'account.second_step_codes', 'Nouveaux codes de secours de la seconde étape.');
        $this->entityManager->flush();
        $request->getSession()->set(self::FRESH, $codes);

        return $this->redirectToRoute('app_account_second_step_codes');
    }

    #[Route('/disable', name: 'disable', methods: ['POST'])]
    public function disable(Request $request): Response
    {
        $user = $this->account($request, 'second_step_disable');
        if (!$this->confirmed($user, $request, 'la seconde étape reste activée')) {
            return $this->redirectToRoute('app_account_profile');
        }
        $this->secondStep->disable($user);
        $this->activityLogger->record($user, 'account.second_step_disable', 'Seconde étape de connexion retirée.');
        $this->entityManager->flush();
        $this->addFlash('success', 'Seconde étape de connexion retirée : votre mot de passe suffit de nouveau.');

        return $this->redirectToRoute('app_account_profile');
    }

    /** Mot de passe et code valide (six chiffres ou code de secours) redonnes pour un geste sensible. */
    private function confirmed(User $user, Request $request, string $otherwise): bool
    {
        if (!$this->secondStep->isEnabled($user)) {
            $this->addFlash('error', 'La seconde étape n\'est pas activée.');

            return false;
        }
        // Les mots de passe faux sont comptes: au-dela de la limite, plus aucun n'est examine pendant un moment.
        $password = $this->passwordCheck->check($user, (string) $request->request->get('password'));
        if ($password !== PasswordCheck::OK) {
            $this->addFlash('error', $password === PasswordCheck::BLOCKED ? $this->passwordCheck->blockedMessage($user) : sprintf('Mot de passe incorrect : %s.', $otherwise));

            return false;
        }
        $result = $this->secondStep->confirm($user, (string) $request->request->get('code'));
        // Un code de secours consomme, ou un essai compte, s'enregistre quelle que soit l'issue.
        $this->entityManager->flush();
        if ($result === SecondStep::BLOCKED) {
            $this->addFlash('error', SecondStep::blockedMessage($this->secondStep->blockedMinutes($user)));

            return false;
        }
        if ($result !== SecondStep::OK) {
            $this->addFlash('error', sprintf('Ce code n\'est pas le bon : %s.', $otherwise));

            return false;
        }
        $this->secondStep->clearFailures($user);

        return true;
    }

    private function account(?Request $request = null, ?string $csrf = null): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }
        if ($request !== null && $csrf !== null && !$this->isCsrfTokenValid($csrf, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide.');
        }

        return $user;
    }

    /** Une page qui montre un secret ne doit rester dans aucun cache. */
    private function secret(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
