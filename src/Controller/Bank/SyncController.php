<?php

namespace App\Controller\Bank;

use App\Repository\BankSyncConnectionRepository;
use App\Service\BankAccountManager;
use App\Service\BankChoiceProvider;
use App\Service\BankIncomingStore;
use App\Service\BankRequestResolver;
use App\Service\BankSyncException;
use App\Service\BankSyncService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Synchronisation bancaire: reglage de l'application chez le prestataire, connexion aux banques,
 * association des comptes et recuperation des operations.
 */
#[Route('/bank/sync', name: 'app_bank_sync')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class SyncController extends AbstractController
{
    use \App\Controller\FreesSession;

    use BankControllerTrait;

    public function __construct(
        private readonly BankSyncService $sync,
        private readonly BankSyncConnectionRepository $connectionRepository,
        private readonly BankRequestResolver $resolver,
        private readonly BankChoiceProvider $choices,
        private readonly BankAccountManager $accountManager,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** Montre le message prevu pour l'utilisateur; une panne du serveur va au journal. */
    private function sayFailure(\Throwable $exception): void
    {
        if (!$exception instanceof BankSyncException && !$exception instanceof \InvalidArgumentException) {
            $this->logger->error('Synchronisation bancaire arretee.', ['exception' => $exception]);
        }
        $this->addFlash('error', BankSyncException::shown($exception));
    }

    #[Route('', name: '', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $user = $this->currentUser();
        $credential = $this->sync->credential($user);
        $banks = null;
        if ($credential !== null && $request->query->getBoolean('banks')) {
            $this->freeSession($request);
            try {
                $banks = $this->sync->banks($user);
            } catch (\RuntimeException|\InvalidArgumentException $exception) {
                $this->sayFailure($exception);
            }
        }

        return $this->render('bank/sync.html.twig', [
            'credential' => $credential,
            'connections' => $this->connectionRepository->findForUser($user),
            'banks' => $banks,
            'accounts' => $this->choices->sortedAccounts($user),
            'accountManager' => $this->accountManager,
            'redirectUrl' => $this->generateUrl('app_bank_sync_callback', [], UrlGeneratorInterface::ABSOLUTE_URL),
        ]);
    }

    #[Route('/credential', name: '_credential', methods: ['POST'])]
    public function credential(Request $request): Response
    {
        $this->requireCsrf($request, 'bank_sync_credential');
        $user = $this->currentUser();
        try {
            if ($request->request->getBoolean('delete')) {
                $this->sync->deleteCredential($user);
                $this->addFlash('warning', 'Clés et connexions bancaires supprimées de l\'application.');
            } else {
                $this->sync->saveCredential($user, (string) $request->request->get('application_id'), (string) $request->request->get('private_key'));
                $this->addFlash('success', 'Clés enregistrées. Vous pouvez maintenant connecter une banque.');
            }
            $this->entityManager->flush();
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_bank_sync');
    }

    /**
     * Bouton « Confirmer mon identité »: un utilisateur revenu par « se souvenir de moi » passe par le mot de passe (et
     * le code si la seconde etape est activee), puis revient ici (access_control). Deja
     * connecte par mot de passe: retour direct a l'ecran.
     */
    #[Route('/reconnect', name: '_reconnect', methods: ['GET'])]
    public function reconnect(): Response
    {
        return $this->redirectToRoute('app_bank_sync');
    }

    /** Lance la connexion a une banque: l'utilisateur est envoye s'identifier chez elle. */
    #[Route('/connect', name: '_connect', methods: ['POST'])]
    public function connect(Request $request): Response
    {
        $this->requireCsrf($request, 'bank_sync_connect');
        $this->freeSession($request);
        try {
            $validity = $request->request->getInt('validity');
            $url = $this->sync->begin(
                $this->currentUser(),
                (string) $request->request->get('bank'),
                (string) $request->request->get('country', 'FR'),
                $this->generateUrl('app_bank_sync_callback', [], UrlGeneratorInterface::ABSOLUTE_URL),
                $validity > 0 ? $validity : null,
            );
            $this->entityManager->flush();

            return $this->redirect($url);
        } catch (\RuntimeException|\InvalidArgumentException $exception) {
            $this->sayFailure($exception);

            return $this->redirectToRoute('app_bank_sync');
        }
    }

    /** Retour de la banque apres identification. */
    #[Route('/callback', name: '_callback', methods: ['GET'])]
    public function callback(Request $request): Response
    {
        $user = $this->currentUser();
        $state = (string) $request->query->get('state', '');
        $code = (string) $request->query->get('code', '');
        $this->freeSession($request);
        try {
            if ($request->query->has('error') || $code === '') {
                $this->sync->abandon($user, $state);
                $this->entityManager->flush();
                $this->addFlash('error', 'La banque n\'a pas donné son accord : ' . mb_substr((string) $request->query->get('error_description', $request->query->get('error', 'aucun code reçu')), 0, 160));
            } else {
                $connection = $this->sync->complete($user, $state, $code);
                $this->entityManager->flush();
                $this->addFlash('success', sprintf('%s connectée : associez maintenant ses comptes à ceux de l\'application.', $connection->getBankName()));
            }
        } catch (\RuntimeException|\InvalidArgumentException $exception) {
            $this->sayFailure($exception);
        }

        return $this->redirectToRoute('app_bank_sync');
    }

    #[Route('/link', name: '_link', methods: ['POST'])]
    public function link(Request $request): Response
    {
        $this->requireCsrf($request, 'bank_sync_link');
        $user = $this->currentUser();
        try {
            $account = $this->resolver->account($user, (string) $request->request->get('account'));
            $connection = $this->connectionRepository->findOneForUser($user, (string) $request->request->get('connection'));
            $uid = (string) $request->request->get('uid', '');
            $this->sync->link($account, $uid !== '' ? $connection : null, $uid !== '' ? $uid : null);
            $this->entityManager->flush();
            $this->addFlash('success', $uid !== '' ? 'Compte associé.' : 'Association retirée.');
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_bank_sync');
    }

    #[Route('/connections/{publicId}/delete', name: '_disconnect', methods: ['POST'])]
    public function disconnect(string $publicId, Request $request): Response
    {
        $this->requireCsrf($request, 'bank_sync_disconnect_' . $publicId);
        $connection = $this->connectionRepository->findOneForUser($this->currentUser(), $publicId);
        if ($connection === null) {
            throw $this->createNotFoundException();
        }
        foreach ($this->choices->sortedAccounts($this->currentUser()) as $account) {
            if ($account->getSyncConnection() === $connection) {
                $account->linkSync(null, null);
            }
        }
        $this->entityManager->remove($connection);
        $this->entityManager->flush();
        $this->addFlash('warning', 'Connexion supprimée. Les opérations déjà intégrées sont conservées.');

        return $this->redirectToRoute('app_bank_sync');
    }

    /** Recupere les operations d'un compte associe et ouvre l'apercu avant integration. */
    #[Route('/fetch/{publicId}', name: '_fetch', methods: ['POST'])]
    public function fetch(string $publicId, Request $request, BankIncomingStore $store): Response
    {
        $this->requireCsrf($request, 'bank_sync_fetch_' . $publicId);
        $user = $this->currentUser();
        $account = $this->resolver->account($user, $publicId);
        $this->freeSession($request);
        try {
            $lines = $this->sync->fetch($user, $account);
            $this->entityManager->flush();
            if ($lines === []) {
                $this->addFlash('warning', 'La banque n\'a renvoyé aucune opération comptabilisée sur la période.');

                return $this->redirectToRoute('app_bank_sync');
            }
            $token = $store->put($user, $lines, [
                'kind' => 'sync',
                'account' => $account->getPublicId(),
                'origin' => 'Synchronisation ' . ($account->getSyncConnection()?->getBankName() ?? ''),
            ]);

            return $this->redirectToRoute('app_bank_incoming', ['token' => $token]);
        } catch (\RuntimeException|\InvalidArgumentException $exception) {
            $this->entityManager->flush();
            $this->sayFailure($exception);

            return $this->redirectToRoute('app_bank_sync');
        }
    }
}
