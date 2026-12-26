<?php

namespace App\Controller;

use App\Entity\User;
use App\Repository\CourseSettingsRepository;
use App\Repository\UserRepository;
use App\Security\SecondStep;
use App\Service\Course\Ai\CourseAiBudget;
use App\Service\Course\CourseAuditLogger;
use App\Service\FrenchNumber;
use App\Service\RequestText;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Petit panneau d'administration, ouvert aux seuls comptes de la variable ADMIN_ACCOUNT (role ROLE_ADMIN,
 * App\Security\AdminAccounts). Par compte: le palier de budget Claude choisi, le palier paye, sa date, le
 * consomme du mois, la seconde etape de connexion. Gestes: marquer un palier paye, le retirer, retirer la
 * seconde etape d'un compte (telephone perdu), regler son propre garde-fou. Aucune adresse e-mail n'est
 * montree.
 */
#[Route('/admin', name: 'app_admin')]
#[IsGranted('ROLE_ADMIN')]
final class AdminController extends AbstractController
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly CourseAiBudget $budget,
        private readonly CourseAuditLogger $audit,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('', name: '', methods: ['GET'])]
    public function index(): Response
    {
        $accounts = [];
        foreach ($this->users->findBy([], ['username' => 'ASC']) as $user) {
            $accounts[] = ['user' => $user, 'budget' => $this->budget->status($user), 'secondStep' => $user->getTotpSecret() !== null];
        }

        return $this->render('admin/index.html.twig', [
            'accounts' => $accounts,
            'mine' => $this->budget->status($this->getUser()),
        ]);
    }

    /** Le palier choisi par ce compte est paye: il devient son palier actif. */
    #[Route('/accounts/{id}/plan-paid', name: '_plan_paid', requirements: ['id' => '\\d+'], methods: ['POST'])]
    public function planPaid(int $id, Request $request): Response
    {
        $user = $this->guarded($id, $request);
        $marked = $this->budget->markPaid($user);
        if ($marked === 'already') {
            // Second envoi du meme formulaire: rien n'est reecrit, ni la date du paiement ni le journal d'audit.
            $this->addFlash('info', sprintf('Le palier de %s est déjà marqué payé.', $user->getUsername()));
        } elseif ($marked === 'paid') {
            $plan = $this->budget->status($user)['chosen'];
            $this->audit->record($this->getUser(), 'admin.plan.paid', 'user', (string) $user->getId(), ['plan' => $plan]);
            $this->entityManager->flush();
            $this->addFlash('success', sprintf('Palier de %s par mois marqué payé pour %s : les fonctions de Claude lui sont ouvertes.', FrenchNumber::money($plan, 0, '$'), $user->getUsername()));
        } else {
            $this->addFlash('error', sprintf('%s n\'a choisi aucun palier : rien à marquer payé.', $user->getUsername()));
        }

        return $this->redirectToRoute('app_admin');
    }

    /** Retire le palier paye de ce compte: les fonctions de Claude lui sont refermees, son historique reste. */
    #[Route('/accounts/{id}/plan-withdraw', name: '_plan_withdraw', requirements: ['id' => '\\d+'], methods: ['POST'])]
    public function planWithdraw(int $id, Request $request): Response
    {
        $user = $this->guarded($id, $request);
        $this->budget->withdraw($user);
        $this->audit->record($this->getUser(), 'admin.plan.withdraw', 'user', (string) $user->getId());
        $this->entityManager->flush();
        $this->addFlash('success', sprintf('Palier retiré pour %s : les fonctions de Claude lui sont fermées jusqu\'au prochain paiement.', $user->getUsername()));

        return $this->redirectToRoute('app_admin');
    }

    /** Retire la seconde etape de connexion d'un compte (telephone perdu, plus de codes de secours). */
    #[Route('/accounts/{id}/second-step-reset', name: '_second_step_reset', requirements: ['id' => '\\d+'], methods: ['POST'])]
    public function secondStepReset(int $id, Request $request, SecondStep $secondStep): Response
    {
        $user = $this->guarded($id, $request);
        $secondStep->disable($user);
        $this->audit->record($this->getUser(), 'admin.second_step.reset', 'user', (string) $user->getId());
        $this->entityManager->flush();
        $this->addFlash('success', sprintf('Seconde étape de connexion retirée pour %s : ce compte se connecte de nouveau avec son seul mot de passe, et peut la réactiver dans « Compte et sécurité ».', $user->getUsername()));

        return $this->redirectToRoute('app_admin');
    }

    /** Garde-fou mensuel de l'administrateur connecte, en dollars. */
    #[Route('/cap', name: '_cap', methods: ['POST'])]
    public function cap(Request $request, CourseSettingsRepository $settings): Response
    {
        if (!$this->isCsrfTokenValid('admin_cap', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide.');
        }
        $cap = RequestText::whole($request->request->get('cap'));
        if ($cap === null || $cap > 10000) {
            $this->addFlash('error', 'Le garde-fou est un nombre entier de dollars, de 0 à 10 000.');
        } else {
            $admin = $this->getUser();
            if (!$admin instanceof User) {
                throw $this->createAccessDeniedException();
            }
            $settings->forUser($admin)->setAiAdminCap($cap);
            $this->audit->record($admin, 'admin.cap', 'user', (string) $admin->getId(), ['cap' => $cap]);
            $this->entityManager->flush();
            $this->addFlash('success', sprintf('Garde-fou réglé à %s par mois.', FrenchNumber::money($cap, 0, '$')));
        }

        return $this->redirectToRoute('app_admin');
    }

    private function guarded(int $id, Request $request): User
    {
        if (!$this->isCsrfTokenValid('admin_account_' . $id, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide.');
        }

        return $this->users->find($id) ?? throw $this->createNotFoundException('Compte introuvable.');
    }
}
