<?php

namespace App\Controller\Bank;

use App\Entity\BankAccount;
use App\Entity\BankImportProfile;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Repository\BankCategoryRepository;
use App\Repository\BankImportBatchRepository;
use App\Repository\BankImportProfileRepository;
use App\Service\BankAccountManager;
use App\Service\BankBalanceCheckService;
use App\Service\BankChoiceProvider;
use App\Service\BankCsvAnalyzer;
use App\Service\BankExportService;
use App\Service\BankImportUndoService;
use App\Service\BankIncomingChoiceException;
use App\Service\BankIncomingService;
use App\Service\BankIncomingStore;
use App\Service\BankOperationsWrite;
use App\Service\BankRequestResolver;
use App\Service\BankTransactionManager;
use App\Service\FrenchCount;
use App\Service\FrenchNumber;
use App\Service\RequestText;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Import d'un fichier de la banque, export, et controle du solde.
 *
 * L'import se fait en trois temps: depot du fichier (sa structure est reconnue automatiquement),
 * verification du reglage et apercu ligne a ligne, puis integration. Rien n'est ecrit avant la confirmation.
 */
#[Route('/bank', name: 'app_bank_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ImportController extends AbstractController
{
    use BankControllerTrait;

    public function __construct(
        private readonly BankRequestResolver $resolver,
        private readonly BankChoiceProvider $choices,
        private readonly BankAccountManager $accountManager,
        private readonly BankIncomingService $incoming,
        private readonly BankIncomingStore $store,
        private readonly BankCsvAnalyzer $analyzer,
        private readonly BankTransactionManager $transactionManager,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('/import', name: 'import', methods: ['GET', 'POST'])]
    public function import(Request $request, BankImportBatchRepository $batchRepository, BankImportProfileRepository $profileRepository): Response
    {
        $user = $this->currentUser();
        if ($request->isMethod('POST')) {
            $this->requireCsrf($request, 'bank_import');
            try {
                $account = $this->resolver->account($user, (string) $request->request->get('account'));
                $file = $request->files->get('file');
                if (!$file instanceof UploadedFile || !$file->isValid() || $file->getSize() > BankCsvAnalyzer::MAX_SIZE) {
                    throw new \InvalidArgumentException('Choisissez un fichier d\'opérations (CSV) de 5 Mo maximum.');
                }
                $content = (string) file_get_contents($file->getPathname());
                $config = $this->analyzer->detect($content);
                // Le reglage memorise pour ce compte est repris tant que le fichier a la meme en-tete.
                $remembered = false;
                foreach ($profileRepository->findForAccount($user, $account) as $profile) {
                    if (($profile->getMapping()['signature'] ?? null) === $config['signature']) {
                        $config = array_merge($config, array_intersect_key($profile->getMapping(), $config));
                        $remembered = true;
                        break;
                    }
                }
                $token = $this->store->put($user, [], [
                    'kind' => 'file',
                    'account' => $account->getPublicId(),
                    'origin' => $file->getClientOriginalName(),
                    'content' => base64_encode($content),
                    'config' => $config,
                    'remembered' => $remembered,
                ]);

                return $this->redirectToRoute('app_bank_incoming', ['token' => $token]);
            } catch (\InvalidArgumentException $exception) {
                $this->addFlash('error', $exception->getMessage());
            }
        }

        return $this->render('bank/import.html.twig', [
            'accounts' => $this->choices->accounts($user),
            'chosenAccount' => RequestText::of($request->query->all()['account'] ?? null),
            'batches' => $batchRepository->findRecentForUser($user),
            'accountManager' => $this->accountManager,
        ]);
    }

    /**
     * Apercu des lignes recues (fichier ou synchronisation) et integration apres confirmation.
     */
    #[Route('/incoming/{token}', name: 'incoming', requirements: ['token' => '[a-f0-9]{32}'], methods: ['GET', 'POST'])]
    #[BankOperationsWrite]
    public function incoming(string $token, Request $request, BankCategoryRepository $categoryRepository, BankImportProfileRepository $profileRepository): Response
    {
        $user = $this->currentUser();
        $staged = $this->store->get($user, $token);
        if ($staged === null) {
            $this->addFlash('error', 'Cet aperçu a expiré : recommencez l\'import.');

            return $this->redirectToRoute('app_bank_import');
        }
        $meta = $staged['meta'];
        $account = $this->resolver->account($user, (string) ($meta['account'] ?? ''));
        $isFile = ($meta['kind'] ?? 'file') === 'file';
        $config = is_array($meta['config'] ?? null) ? $meta['config'] : [];
        $errors = [];
        $lines = $staged['lines'];
        $step = (string) $request->request->get('step', '');
        $choices = [];

        try {
            if ($isFile) {
                $content = (string) base64_decode((string) ($meta['content'] ?? ''), true);
                if ($request->isMethod('POST') && $step === 'config') {
                    $this->requireCsrf($request, 'bank_incoming_' . $token);
                    // Reglage modifie manuellement: il remplace la detection pour ce fichier.
                    foreach (['delimiter', 'date_format', 'amount_mode'] as $name) {
                        $config[$name] = (string) $request->request->get($name, (string) ($config[$name] ?? ''));
                    }
                    foreach (['date_column', 'label_column', 'amount_column', 'debit_column', 'credit_column'] as $name) {
                        $value = (string) $request->request->get($name, '');
                        $config[$name] = $value !== '' ? (int) $value : null;
                    }
                    $config['delimiter'] = $config['delimiter'] === 'tab' ? "\t" : $config['delimiter'];
                    $config['invert'] = $request->request->getBoolean('invert');
                    if ($config['delimiter'] !== ($meta['config']['delimiter'] ?? null)) {
                        // Autre separateur: les colonnes changent, la detection repart de zero avec lui.
                        $config = array_merge($this->analyzer->detect($content), ['delimiter' => $config['delimiter']]);
                    }
                    $this->store->discard($user, $token);
                    $token = $this->store->put($user, [], ['config' => $config, 'remembered' => false] + $meta);

                    return $this->redirectToRoute('app_bank_incoming', ['token' => $token]);
                }
                $parsed = $this->analyzer->parse($content, $config);
                $lines = $parsed['lines'];
                $errors = $parsed['errors'];
            }

            if ($request->isMethod('POST') && $step === 'apply') {
                $this->requireCsrf($request, 'bank_incoming_' . $token);
                $actions = $request->request->all('action');
                $operations = $request->request->all('operation');
                $categories = $request->request->all('category');
                $anticipated = $request->request->all('anticipated');
                foreach ($lines as $index => $line) {
                    $choice = [];
                    if (isset($actions[$index])) {
                        $choice['action'] = RequestText::of($actions[$index]);
                    }
                    if (isset($operations[$index])) {
                        $choice['operation'] = RequestText::of($operations[$index]);
                    }
                    if (isset($categories[$index])) {
                        $choice['category'] = $categories[$index] !== '' ? $categoryRepository->findOneForUserByPublicId($user, RequestText::of($categories[$index])) : null;
                    }
                    // Case « Rattacher à la charge anticipée » cochee dans l'apercu.
                    $choice['anticipated'] = isset($anticipated[$index]);
                    $choices[$index] = $choice;
                }
                $result = $this->incoming->apply($user, $account, $lines, $choices, (string) ($meta['origin'] ?? 'Import'), $isFile ? BankTransaction::SOURCE_IMPORT : BankTransaction::SOURCE_SYNC);
                if ($isFile) {
                    $this->rememberProfile($user, $account, $config, $profileRepository);
                }
                $this->entityManager->flush();
                $this->store->discard($user, $token);
                $this->addFlash('success', FrenchCount::format(
                    '%d opération(s) créée(s), %d rapprochée(s) avec une opération existante, %d ignorée(s), %d déjà intégrée(s).%s',
                    $result['created'],
                    $result['matched'],
                    $result['ignored'],
                    $result['duplicates'],
                    $result['anticipated'] > 0 ? FrenchCount::format(' %d rattachée(s) à une charge anticipée.', $result['anticipated']) : '',
                ));

                return $this->redirectToRoute('app_bank_account_show', ['publicId' => $account->getPublicId()]);
            }
            if ($request->isMethod('POST') && $step === 'review') {
                // Lignes choisies a la main dans l'apercu: les autres propositions sont refaites. Rien n'est ecrit.
                $this->requireCsrf($request, 'bank_incoming_' . $token);
                foreach ((array) json_decode((string) $request->request->get('chosen', ''), true) as $index => $chosen) {
                    if (is_array($chosen)) {
                        $choices[(int) $index] = ['action' => RequestText::of($chosen['action'] ?? ''), 'operation' => RequestText::of($chosen['operation'] ?? '')];
                    }
                }
            }
            $plan = $this->incoming->plan($user, $account, $lines, $choices, false);
        } catch (BankIncomingChoiceException $exception) {
            $this->addFlash('error', $exception->getMessage());
            $plan = $this->incoming->plan($user, $account, $lines, $choices, false);
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
            $plan = [];
        }

        return $this->render('bank/incoming.html.twig', [
            'token' => $token,
            'account' => $account,
            'accountManager' => $this->accountManager,
            'isFile' => $isFile,
            'origin' => (string) ($meta['origin'] ?? ''),
            'config' => $config,
            'remembered' => (bool) ($meta['remembered'] ?? false),
            'dateFormats' => BankCsvAnalyzer::DATE_FORMATS,
            'errors' => $errors,
            'plan' => $plan,
            'transactionManager' => $this->transactionManager,
            'categoryGroups' => $this->choices->groupedCategories($user),
        ]);
    }

    #[Route('/imports/{publicId}/undo', name: 'import_undo', methods: ['POST'])]
    #[BankOperationsWrite]
    public function importUndo(string $publicId, Request $request, BankImportBatchRepository $batchRepository, BankImportUndoService $undoService): Response
    {
        $this->requireCsrf($request, 'bank_import_undo_' . $publicId);
        $user = $this->currentUser();
        $batch = $batchRepository->findOneForUser($user, $publicId);
        if ($batch === null || $batch->isUndone()) {
            throw $this->createNotFoundException();
        }
        $result = $undoService->undo($user, $batch);
        $this->entityManager->flush();
        $this->addFlash('warning', FrenchCount::format(
            '%d opération(s) créée(s) par cet import archivée(s) ; %d opération(s) conservée(s), car modifiée(s), ventilée(s), attribuée(s) à une personne ou convertie(s) en virement interne depuis, vérifiée(s) à la main après l\'import, avec une pièce jointe, ou rattachée(s) à un ticket de courses ou à une charge anticipée. Les opérations rapprochées ne sont pas touchées.',
            $result['archived'],
            $result['protected'],
        ));

        return $this->redirectToRoute('app_bank_import');
    }

    #[Route('/export/{format}', name: 'export', requirements: ['format' => 'csv|xlsx|pdf'], methods: ['GET'])]
    public function export(string $format, Request $request, BankExportService $exportService): Response
    {
        $user = $this->currentUser();
        $from = $this->resolver->date($request, 'from', new \DateTimeImmutable('first day of this month'));
        $to = $this->resolver->date($request, 'to', new \DateTimeImmutable('last day of this month'));
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        $account = $this->resolver->accountFromQuery($user, $request, 'account');

        return match ($format) {
            'csv' => $exportService->csv($user, $from, $to, $account),
            'xlsx' => $exportService->xlsx($user, $from, $to, $account),
            default => $this->download($exportService->pdf($user, $from, $to, $account), 'application/pdf', sprintf('bank-%s-%s.pdf', $from->format('Ymd'), $to->format('Ymd'))),
        };
    }

    /**
     * Controle du solde: le solde lu a la banque contre le solde calcule. S'ils sont egaux, toutes les
     * operations du compte jusqu'a la date peuvent etre verifiees d'un coup.
     */
    #[Route('/balance-check', name: 'balance_check', methods: ['GET', 'POST'])]
    #[BankOperationsWrite]
    public function balanceCheck(Request $request, BankBalanceCheckService $service): Response
    {
        $user = $this->currentUser();
        $account = $this->resolver->accountFromQuery($user, $request, 'account');
        $date = $this->resolver->nullableDate($request, 'date') ?? new \DateTimeImmutable('today');
        $comparison = null;
        $bank = null;

        if ($request->isMethod('POST')) {
            $this->requireCsrf($request, 'bank_balance_check');
            try {
                $account = $this->resolver->account($user, (string) $request->request->get('account'));
                $date = BankRequestResolver::parseDate((string) $request->request->get('date')) ?? throw new \InvalidArgumentException('Indiquez la date du solde.');
                $bank = FrenchNumber::typed($request->request->get('balance')) ?? throw new \InvalidArgumentException('Indiquez le solde affiché par votre banque.');
                $result = $service->record($user, $account, $date, $bank, $request->request->getBoolean('verify'));
                $this->entityManager->flush();
                $comparison = $result['comparison'];
                if ($comparison['matched']) {
                    $this->addFlash('success', $result['verified'] > 0
                        ? FrenchCount::format('Les soldes sont égaux : %d opération(s) vérifiée(s) jusqu\'au %s.', $result['verified'], $date->format('d/m/Y'))
                        : 'Les soldes sont égaux.');

                    return $this->redirectToRoute('app_bank_balance_check', ['account' => $account->getPublicId()]);
                }
                // Avec un ecart, rien n'est verifie: la liste reste affichee pour chercher l'explication.
                $comparison = $service->compare($account, $date, $bank);
            } catch (\InvalidArgumentException $exception) {
                $this->addFlash('error', $exception->getMessage());
            }
        }

        return $this->render('bank/balance_check.html.twig', [
            'accounts' => $this->choices->accounts($user),
            'account' => $account,
            'date' => $date,
            'bank' => $bank,
            // Apres un refus, la saisie reste dans la page.
            'typedBalance' => $request->isMethod('POST') && $bank === null ? RequestText::of($request->request->all()['balance'] ?? null) : null,
            'verify' => !$request->isMethod('POST') || $request->request->getBoolean('verify'),
            'computed' => $account !== null && !$account->isLoan() ? $service->balanceAt($account, $date) : null,
            'comparison' => $comparison,
            'history' => $service->history($user),
            'accountManager' => $this->accountManager,
            'transactionManager' => $this->transactionManager,
        ]);
    }

    /** Redirige vers le controle du solde. */
    #[Route('/reconciliation', name: 'reconciliation', methods: ['GET'])]
    public function reconciliation(): Response
    {
        return $this->redirectToRoute('app_bank_balance_check');
    }

    /**
     * Memorise le reglage de lecture pour le compte: le prochain fichier de la meme banque sera lu sans question.
     *
     * @param array<string, mixed> $config
     */
    private function rememberProfile(User $user, BankAccount $account, array $config, BankImportProfileRepository $profileRepository): void
    {
        $mapping = array_diff_key($config, ['preview' => true, 'columns' => true]);
        $profile = null;
        foreach ($profileRepository->findForAccount($user, $account) as $candidate) {
            if (($candidate->getMapping()['signature'] ?? null) === ($config['signature'] ?? '')) {
                $profile = $candidate;
                break;
            }
        }
        if ($profile === null) {
            $profile = (new BankImportProfile())->setUser($user)->setAccount($account);
            $this->entityManager->persist($profile);
        }
        $profile
            ->setDelimiter($config['delimiter'] === "\t" ? 'tab' : (string) $config['delimiter'])
            ->setDateFormat((string) $config['date_format'])
            ->setMapping($mapping);
    }
}
