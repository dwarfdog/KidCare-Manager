<?php

namespace App\Controller;

use App\Entity\BankAccount;
use App\Service\Course\CoursePriceObservationWriter;
use App\Service\Course\CourseReceiptPriceCheck;
use App\Service\Course\CourseReceiptViewer;
use App\Service\Course\CourseProductOrganizer;
use App\Service\Course\Ai\CourseProductResearchLauncher;
use App\Service\Course\Ai\CourseProductResearcher;
use App\Repository\CourseProductMergeSuggestionRepository;
use App\Service\Course\CourseReceiptAutoConfirmer;
use App\Repository\CourseReceiptPaymentRepository;
use App\Entity\BankTransaction;
use App\Entity\CourseProduct;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseReceiptPayment;
use App\Entity\CourseShoppingList;
use App\Entity\CourseStore;
use App\Model\CourseParsedPayment;
use App\Form\CourseProductType;
use App\Form\CourseReceiptUploadType;
use App\Form\CourseShoppingListType;
use App\Form\CourseStoreType;
use App\Repository\BankAccountRepository;
use App\Repository\CourseAttachmentRepository;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseImportProfileRepository;
use App\Repository\CourseProductRepository;
use App\Repository\CourseReceiptLineRepository;
use App\Repository\CourseReceiptRepository;
use App\Repository\CourseShoppingListRepository;
use App\Repository\CourseStoreRepository;
use App\Service\BankAccountManager;
use App\Service\BankEncryptionService;
use App\Service\BankNaturalSorter;
use App\Service\Course\Ai\CourseAiException;
use App\Service\Course\Ai\CourseAiReader;
use App\Service\Course\CourseQueue;
use App\Service\Course\CourseBankBridge;
use App\Service\Course\CourseProductManager;
use App\Service\Course\CourseProductPriceAnalyticsService;
use App\Service\Course\CourseReceiptImportService;
use App\Service\Course\CourseReceiptReviewService;
use App\Service\Course\CourseStatisticsService;
use App\Service\Course\CourseStoreManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/courses', name: 'app_courses_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
class CourseController extends AbstractController
{
    public function __construct(
        private readonly BankNaturalSorter $sorter,
        private readonly CourseProductManager $productNames,
        private readonly CourseStoreManager $storeNames,
    ) {
    }

    #[Route('/dashboard', name: 'dashboard', methods: ['GET'])]
    public function index(CourseStatisticsService $statistics): Response
    {
        return $this->render('courses/index.html.twig', [
            'dashboard' => $statistics->dashboard($this->getUser()),
        ]);
    }

    #[Route('/upload', name: 'receipt_upload', methods: ['GET', 'POST'])]
    public function receiptUpload(
        Request $request,
        CourseReceiptImportService $importService,
        BankAccountRepository $accountRepository,
        BankAccountManager $accountManager,
        CourseImportProfileRepository $profileRepository,
        CourseQueue $queue,
        CourseAiReader $aiReader,
        EntityManagerInterface $entityManager,
        \App\Service\Course\CoursePendingUploadStore $pendingUploads,
        \App\Service\Course\CourseStoreManager $storeManager,
    ): Response {
        // Dit sur la page ce qui peut partir a l'exterieur: la relecture automatique par Claude, si elle est permise.
        $aiAuto = $aiReader->canReadAutomatically($this->getUser());
        $form = $this->createForm(CourseReceiptUploadType::class, [], [
            'account_choices' => $this->accountChoices($accountRepository, $accountManager),
            'profile_choices' => $this->profileChoices($profileRepository),
        ]);
        $form->handleRequest($request);

        // Le fichier a traiter: celui du formulaire, ou celui garde en attente quand l'utilisateur a
        // choisi « Envoyer quand meme » apres l'avertissement « deja envoye ».
        $file = null;
        $account = null;
        $profile = null;
        $kept = null;
        if ($request->isMethod('POST') && $request->request->has('pending')) {
            if (!$this->isCsrfTokenValid('courses_upload_anyway', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException('Token CSRF invalide.');
            }
            $pending = $pendingUploads->take($this->getUser(), (string) $request->request->get('pending'));
            if ($pending === null) {
                $this->addFlash('error', 'Ce fichier n\'est plus en attente (il est gardé une heure). Choisissez-le à nouveau.');

                return $this->redirectToRoute('app_courses_receipt_upload');
            }
            $file = $pending['file'];
            $kept = $file->getPathname();
            $account = ($pending['context']['account'] ?? null) !== null ? $accountRepository->findOneForUserByPublicId($this->getUser(), $pending['context']['account']) : null;
            $profile = ($pending['context']['profile'] ?? null) !== null ? $profileRepository->findOneForUserByPublicId($this->getUser(), $pending['context']['profile']) : null;
        } elseif ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            $file = $data['file'];
            $account = $data['account'] ?? null;
            $profile = $data['importProfile'] ?? null;
            // Le meme fichier, octet pour octet, est deja porte par un ticket: rien n'est enregistre sans
            // que l'utilisateur le demande, sinon le meme achat compterait deux fois.
            $previous = $importService->sentBefore($this->getUser(), $file);
            if ($previous !== null && $previous->getReceipt() !== null) {
                $first = $previous->getReceipt();

                return $this->render('courses/upload.html.twig', ['form' => $form, 'aiAuto' => $aiAuto, 'duplicate' => [
                    'name' => $file->getClientOriginalName(),
                    'sentAt' => $previous->getCreatedAt(),
                    'receipt' => $first,
                    'store' => $first->getStore() !== null ? $storeManager->name($first->getStore()) : null,
                    'token' => $pendingUploads->keep($this->getUser(), $file, ['account' => $account?->getPublicId(), 'profile' => $profile?->getPublicId()]),
                ]]);
            }
        }

        if ($file !== null) {
            try {
                // Une image ou un PDF scanne est seulement enregistre ici: sa lecture se fait a part.
                $receipt = $importService->import($this->getUser(), $file, $account, $profile, true);
            } catch (\RuntimeException|\InvalidArgumentException $exception) {
                $this->addFlash('error', $exception->getMessage());

                return $this->render('courses/upload.html.twig', ['form' => $form, 'aiAuto' => $aiAuto]);
            } finally {
                if ($kept !== null) {
                    // Copie temporaire en clair du fichier garde en attente.
                    @unlink($kept);
                }
            }
            $entityManager->flush();

            if ($receipt->getStatus() === CourseReceipt::STATUS_PROCESSING) {
                if ($queue->read($receipt)) {
                    $this->addFlash('info', 'Ticket reçu : il est dans la file de lecture. Il apparaîtra dans « À relire » dès qu\'il sera lu.');

                    return $this->redirectToRoute('app_courses_receipts');
                }
                // Le lancement a part n'est pas possible sur cette machine: le ticket est lu tout de suite.
                $importService->readPending($receipt);
                $entityManager->flush();
            }
            // L'image du ticket et la position de ses lignes se preparent a part, pour la relecture.
            $queue->prepareView($receipt);

            $siblings = $importService->siblings();
            if ($siblings !== []) {
                // Une bande de plusieurs tickets: chacun a le sien dans la liste.
                $confirmed = count(array_filter([$receipt, ...$siblings], static fn (CourseReceipt $one): bool => $one->isConfirmed()));
                $this->addFlash('info', sprintf('Ce fichier portait %d tickets, chacun avec son paiement : %d ticket(s) créé(s)%s.', count($siblings) + 1, count($siblings) + 1, $confirmed > 0 ? sprintf(', dont %d confirmé(s) sans relecture', $confirmed) : ''));

                return $this->redirectToRoute('app_courses_receipts');
            }
            if ($receipt->isConfirmed()) {
                $this->addFlash('success', 'Ticket lu et confirmé sans relecture : ses lignes tombent juste avec le total' . ($receipt->getBankedAmount() > 0 ? ' et son opération a été retrouvée dans la Banque.' : '.') . ' « Corriger » permet de tout revoir.');

                return $this->redirectToRoute('app_courses_receipt_show', ['publicId' => $receipt->getPublicId()]);
            }

            if ($receipt->getStatus() === CourseReceipt::STATUS_FAILED) {
                $this->addFlash('error', "La lecture automatique a échoué : " . implode(' ', $receipt->getProcessingErrors()) . ' Vous pouvez saisir les lignes à la main ci-dessous.');
            } elseif ($receipt->getLines()->count() === 0) {
                $this->addFlash('warning', 'Le fichier a été lu, mais aucune ligne de produit n\'a été reconnue. Saisissez les lignes à la main ci-dessous.');
            } else {
                $this->addFlash('success', 'Ticket lu. Comparez les lignes au ticket avant de confirmer.');
            }

            return $this->redirectToRoute('app_courses_receipt_review', ['publicId' => $receipt->getPublicId()]);
        }

        return $this->render('courses/upload.html.twig', ['form' => $form, 'aiAuto' => $aiAuto]);
    }

    #[Route('/receipts', name: 'receipts', methods: ['GET'])]
    public function receipts(Request $request, CourseReceiptRepository $receiptRepository, CourseStoreManager $storeManager, CourseQueue $queue): Response
    {
        $pending = $receiptRepository->findPendingReviewForUser($this->getUser());
        $reading = $queue->receiptStates($pending);
        // Des tickets attendent et aucun ouvrier ne tourne (poste redemarre pendant une lecture): la file est relancee.
        if ($reading['waiting'] > 0 && !$reading['worker']) {
            $reading['worker'] = $queue->wake();
        }
        // L'historique s'affiche par pages: le nombre annonce est celui de tous les tickets confirmes.
        $perPage = 100;
        $total = $receiptRepository->countConfirmedForUser($this->getUser());
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($pages, max(1, $request->query->getInt('page', 1)));

        return $this->render('courses/receipts.html.twig', [
            'pending' => $pending,
            'reading' => $reading,
            'confirmed' => $receiptRepository->findConfirmedForUser($this->getUser(), $perPage, ($page - 1) * $perPage),
            'confirmedTotal' => $total,
            'page' => $page,
            'pages' => $pages,
            'storeManager' => $storeManager,
        ]);
    }

    /**
     * Retente la confirmation sans relecture de tous les tickets a relire: utile apres avoir ajoute des
     * operations dans la Banque, archive un doublon, ou recu le second ticket d'une operation partagee.
     */
    #[Route('/receipts/recheck', name: 'receipts_recheck', methods: ['POST'])]
    public function receiptsRecheck(Request $request, CourseReceiptRepository $receiptRepository, CourseReceiptAutoConfirmer $autoConfirmer, EntityManagerInterface $entityManager): Response
    {
        if (!$this->isCsrfTokenValid('courses_receipts_recheck', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        // Les tickets a relire avant la verification: ceux d'entre eux qui sont confirmes apres sont le compte exact
        // (un ticket peut etre confirme par la tentative d'un autre, quand ils partagent une operation).
        $before = array_reverse($receiptRepository->findPendingReviewForUser($this->getUser()));
        foreach ($before as $receipt) {
            if (!$receipt->isPendingReview()) {
                continue;
            }
            $autoConfirmer->attemptAndNote($this->getUser(), $receipt);
            $entityManager->flush();
        }
        $confirmed = count(array_filter($before, static fn (CourseReceipt $receipt): bool => $receipt->isConfirmed()));
        $pending = count($receiptRepository->findPendingReviewForUser($this->getUser()));
        $this->addFlash($confirmed > 0 ? 'success' : 'info', sprintf('%d ticket(s) confirmé(s) sans relecture ; %d restent à relire, avec la raison sous chacun.', $confirmed, $pending));

        return $this->redirectToRoute('app_courses_receipts');
    }

    #[Route('/receipts/new', name: 'receipt_new', methods: ['POST'])]
    public function receiptNew(Request $request, EntityManagerInterface $entityManager): Response
    {
        if (!$this->isCsrfTokenValid('courses_receipt_new', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }

        // Saisie a la main: un ticket vide, sans fichier, qui passe par le meme ecran de relecture.
        $receipt = (new CourseReceipt())
            ->setUser($this->getUser())
            ->setSourceFormat(CourseReceipt::SOURCE_MANUAL)
            ->setStatus(CourseReceipt::STATUS_PENDING_REVIEW);
        $entityManager->persist($receipt);
        $entityManager->flush();

        return $this->redirectToRoute('app_courses_receipt_review', ['publicId' => $receipt->getPublicId()]);
    }

    /**
     * Relecture d'un ticket importe ou saisi, et correction d'un ticket deja confirme: meme ecran.
     * A la correction, les operations de la Banque suivent (voir CourseReceiptReviewService::confirm()).
     */
    #[Route('/receipts/{publicId}/review', name: 'receipt_review', methods: ['GET', 'POST'])]
    #[Route('/receipts/{publicId}/edit', name: 'receipt_edit', methods: ['GET', 'POST'])]
    public function receiptReview(
        string $publicId,
        Request $request,
        CourseReceiptRepository $receiptRepository,
        CourseReceiptReviewService $reviewService,
        BankAccountRepository $accountRepository,
        BankAccountManager $accountManager,
        CourseStoreRepository $storeRepository,
        CourseStoreManager $storeManager,
        CourseProductRepository $productRepository,
        CourseProductManager $productManager,
        CourseCategoryRepository $categoryRepository,
        BankEncryptionService $encryption,
        CourseAiReader $aiReader,
        CourseBankBridge $bankBridge,
        EntityManagerInterface $entityManager,
        CourseReceiptViewer $viewer,
        CourseReceiptPriceCheck $priceCheck,
    ): Response {
        $editing = $request->attributes->get('_route') === 'app_courses_receipt_edit';
        $receipt = $this->receiptOr404($publicId, $receiptRepository);
        if ($receipt->isArchived()) {
            $this->addFlash('warning', 'Ce ticket est archivé : il n\'est plus modifiable.');

            return $this->redirectToRoute('app_courses_receipts');
        }
        if ($receipt->getStatus() === CourseReceipt::STATUS_PROCESSING) {
            $this->addFlash('info', 'La lecture de ce ticket est encore en cours.');

            return $this->redirectToRoute('app_courses_receipts');
        }
        if ($editing !== $receipt->isConfirmed()) {
            if ($request->isMethod('POST')) {
                // L'etat du ticket a change pendant la saisie (confirme sans relecture entre-temps, par exemple):
                // ce qui vient d'etre envoye n'est pas applique, et il faut le dire.
                $this->addFlash('warning', $receipt->isConfirmed()
                    ? 'Ce ticket a été confirmé entre-temps : votre saisie n\'a pas été enregistrée. Vérifiez-le ci-dessous, et utilisez « Modifier » si besoin.'
                    : 'Ce ticket n\'est plus confirmé : votre saisie n\'a pas été enregistrée. Relisez-le ci-dessous.');
            }

            return $this->redirectToRoute($receipt->isConfirmed() ? 'app_courses_receipt_show' : 'app_courses_receipt_review', ['publicId' => $receipt->getPublicId()]);
        }
        $submitted = $request->isMethod('POST');


        if ($submitted) {
            if (!$this->isCsrfTokenValid('courses_receipt_confirm_' . $publicId, (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException('Token CSRF invalide.');
            }

            // Une date absente ou illisible n'est jamais remplacee en silence par la date du jour.
            $purchaseDate = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $request->request->get('purchaseDate'));
            $totalRaw = trim(str_replace(',', '.', (string) $request->request->get('totalToPay', '')));
            if ($purchaseDate === false) {
                $this->addFlash('error', 'Indiquez la date d\'achat du ticket.');
            } else {
                try {
                    $reviewService->confirm(
                        $this->getUser(),
                        $receipt,
                        (string) $request->request->get('store'),
                        (string) $request->request->get('newStoreName'),
                        $purchaseDate,
                        (array) $request->request->all('lines'),
                        (array) $request->request->all('payments'),
                        is_numeric($totalRaw) ? (float) $totalRaw : null,
                    );
                    $entityManager->flush();
                    $banked = $receipt->getBankedAmount();
                    $this->addFlash('success', $banked > 0
                        ? sprintf('Ticket %s : %s € écrits dans la Banque.', $editing ? 'corrigé' : 'confirmé', number_format($banked, 2, ',', ' '))
                        : sprintf('Ticket %s. Rien n\'est écrit dans la Banque : tout le paiement est hors Banque.', $editing ? 'corrigé' : 'confirmé'));
                    foreach ($reviewService->notices() as $notice) {
                        $this->addFlash('info', $notice);
                    }

                    return $this->redirectToRoute('app_courses_receipt_show', ['publicId' => $receipt->getPublicId()]);
                } catch (\InvalidArgumentException|\DomainException $exception) {
                    // Rien n'est enregistre: les saisies sont reaffichees telles quelles.
                    $entityManager->clear();
                    $receipt = $this->receiptOr404($publicId, $receiptRepository);
                    $this->addFlash('error', $exception->getMessage());
                }
            }
        }

        if ($submitted) {
            // La validation a echoue plus haut: on reaffiche exactement ce que l'utilisateur a saisi
            // (et non les donnees de la base), pour ne jamais perdre ses corrections en cours.
            $lineRows = $this->lineRowsFromSubmission((array) $request->request->all('lines'), $productRepository, $categoryRepository);
            $paymentRows = $this->paymentRowsFromSubmission((array) $request->request->all('payments'));
            $selectedPurchaseDate = (string) $request->request->get('purchaseDate', '');
            $selectedStorePublicId = (string) $request->request->get('store', '');
            $selectedNewStoreName = (string) $request->request->get('newStoreName', '');
            $totalToPay = (string) $request->request->get('totalToPay', '');
        } else {
            $lineRows = [];
            foreach ($receipt->getLines() as $line) {
                $lineRows[] = [
                    'rawLabel' => $encryption->decrypt($line->getEncryptedRawLabel()),
                    'kind' => $line->getKind(),
                    'product' => $line->getProduct(),
                    // Sans produit reconnu, le libelle du ticket est propose comme nom du nouveau produit.
                    'newProductName' => $line->getProduct() === null && $line->isProduct() ? $encryption->decrypt($line->getEncryptedRawLabel()) : '',
                    'category' => $line->getCategory(),
                    'quantity' => $line->getQuantity(),
                    'unit' => $line->getUnit(),
                    'unitPrice' => $line->getUnitPrice(),
                    'lineTotal' => $line->getLineTotal(),
                    'discount' => $line->getDiscountAmount(),
                    'barcode' => $line->getBarcode(),
                    'confidence' => $editing ? null : $line->getConfidence(),
                    'box' => null,
                    // Prix qui s'ecarte fort du dernier prix connu du produit (jamais a la correction d'un ticket confirme,
                    // deja dans le releve des prix).
                    'priceAlert' => $editing ? null : $this->priceAlert($priceCheck, $line, (string) $encryption->decrypt($line->getEncryptedRawLabel())),
                ];
            }
            $paymentRows = $this->paymentRowsFromReceipt($receipt, $accountRepository);
            $selectedPurchaseDate = $receipt->getPurchaseDate() ? $receipt->getPurchaseDate()->format('Y-m-d') : '';
            $selectedStorePublicId = $receipt->getStore()?->getPublicId() ?? '';
            $selectedNewStoreName = $receipt->getStore() === null ? $encryption->decrypt($receipt->getEncryptedStoreNameGuess()) : '';
            $total = $editing ? $receipt->getTotalAmount() : $receipt->getDetectedTotal();
            $totalToPay = $total !== null ? number_format($total, 2, '.', '') : '';
        }

        // Le ticket sous les yeux: nombre de pages a montrer, et position de chaque ligne sur l'image.
        // (Apres un envoi refuse, les positions reviennent avec le formulaire: seul le nombre de pages est repris.)
        $layout = $viewer->layoutOf($receipt);
        if (!$submitted) {
            foreach ($layout['boxes'] as $index => $box) {
                $lineRows[$index]['box'] = $box;
            }
        }

        return $this->render('courses/review.html.twig', [
            'receipt' => $receipt,
            'editing' => $editing,
            'viewer' => [
                'pages' => $layout['pages'],
                'imageUrl' => str_replace('999', '__PAGE__', $this->generateUrl('app_courses_receipt_image', ['publicId' => $receipt->getPublicId(), 'page' => 999])),
                'priceCheckUrl' => $this->generateUrl('app_courses_receipt_price_check', ['publicId' => $receipt->getPublicId()]),
            ],
            'lineRows' => $lineRows,
            'paymentRows' => $paymentRows,
            'paymentKinds' => CourseReceiptPayment::KIND_LABELS,
            'totalToPay' => $totalToPay,
            'selectedPurchaseDate' => $selectedPurchaseDate,
            'selectedStorePublicId' => $selectedStorePublicId,
            'selectedNewStoreName' => $selectedNewStoreName,
            'accountChoices' => $this->accountChoices($accountRepository, $accountManager),
            'detectedTotal' => $receipt->getDetectedTotal(),
            'aiConfigured' => $aiReader->isConfigured(),
            'readingLabel' => $aiReader->modelLabel((string) $receipt->getReadingFormat()),
            'duplicates' => $editing ? [] : $this->possibleDuplicates($receipt, $receiptRepository, $bankBridge),
            'stores' => $this->sortedStores($storeRepository),
            'storeManager' => $storeManager,
            'products' => $this->sortedProducts($productRepository),
            'productManager' => $productManager,
            'categories' => $categoryRepository->findActiveForUser($this->getUser()),
        ]);
    }

    /**
     * Operations de la Banque qui peuvent porter une partie du paiement d'un ticket: meme montant, sur
     * tous les comptes (ou sur le compte demande). Appele par l'ecran de relecture a chaque changement de
     * montant ou de date. Sans operation du montant exact, renvoie aussi les operations d'un montant
     * proche: le total lu sur le ticket est alors peut-etre faux.
     */
    #[Route('/receipts/{publicId}/bank-candidates', name: 'receipt_bank_candidates', methods: ['GET'])]
    public function receiptBankCandidates(
        string $publicId,
        Request $request,
        CourseReceiptRepository $receiptRepository,
        BankAccountRepository $accountRepository,
        BankAccountManager $accountManager,
        CourseBankBridge $bankBridge,
        BankEncryptionService $encryption,
        CourseReceiptPaymentRepository $paymentRepository,
        CourseStoreManager $storeManager,
    ): JsonResponse {
        $receipt = $this->receiptOr404($publicId, $receiptRepository);
        $accountValue = (string) $request->query->get('account', '');
        $account = $accountValue !== '' ? $accountRepository->findOneForUserByPublicId($this->getUser(), $accountValue) : null;
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $request->query->get('date'));
        $amount = (float) str_replace(',', '.', (string) $request->query->get('amount'));
        if (($account !== null && $account->isLoan()) || $date === false || $amount < 0.005) {
            return $this->json(['candidates' => [], 'near' => [], 'taken' => []]);
        }
        $name = static fn (CourseReceipt $other): string => sprintf(
            'ticket de %s € du %s%s',
            number_format($other->getTotalAmount(), 2, ',', ' '),
            $other->getPurchaseDate()?->format('d/m/Y') ?? '?',
            $other->getStore() !== null ? ' (' . $storeManager->name($other->getStore()) . ')' : '',
        );

        $describe = static function (BankTransaction $transaction) use ($bankBridge, $accountManager): array {
            $account = $transaction->getAccount();

            return [
                'id' => $transaction->getPublicId(),
                'date' => $transaction->getDate()->format('d/m/Y'),
                'label' => $bankBridge->label($transaction),
                'amount' => number_format($transaction->getAbsoluteAmount(), 2, ',', ' '),
                'account' => $account?->getPublicId(),
                'accountName' => $account !== null ? $accountManager->displayName($account) : '',
                'verified' => $transaction->isVerified(),
                'planned' => !$transaction->isReal(),
            ];
        };

        $candidates = [];
        // "current": l'operation que ce paiement porte deja. Elle reste proposee meme si le montant a change.
        $keep = trim((string) $request->query->get('current', ''));
        foreach ($bankBridge->candidates($this->getUser(), $account, $amount, $date, $receipt, $keep !== '' ? $keep : null) as $candidate) {
            // Operation deja portee en partie par d'autres tickets: ce paiement en prend le reste.
            $with = $candidate['shared'] ? array_map(static fn ($payment): string => $name($payment->getReceipt()), $paymentRepository->findForTransaction($this->getUser(), $candidate['transaction'], $receipt)) : [];
            $candidates[] = $describe($candidate['transaction']) + [
                'proposed' => $candidate['proposed'],
                'current' => $candidate['current'],
                'sharedWith' => $with,
                'waiting' => false,
                // Ecart entre l'operation et ce paiement (operation actuelle dont le montant ne suit plus).
                'difference' => abs($candidate['difference']) >= 0.005 ? ($candidate['difference'] > 0 ? '+' : '−') . number_format(abs($candidate['difference']), 2, ',', ' ') : null,
                'editable' => $candidate['editable'],
            ];
        }
        $proposed = static fn (array $list): array => array_filter($list, static fn (array $candidate): bool => $candidate['proposed'] || $candidate['current']);
        $taken = [];
        if ($proposed($candidates) === []) {
            // L'operation de ce montant existe mais un autre ticket la porte deja: doublon probable.
            foreach ($bankBridge->takenBy($this->getUser(), $amount, $date, $receipt) as $entry) {
                foreach ($entry['receipts'] as $other) {
                    $taken[] = ['operation' => $describe($entry['transaction']), 'receipt' => $name($other), 'url' => $this->generateUrl('app_courses_receipt_show', ['publicId' => $other->getPublicId()])];
                }
            }
            // Seconde possibilite: une operation qui regle en une fois ce ticket et d'autres tickets a relire.
            foreach ($bankBridge->sharedCandidates($this->getUser(), $amount, $date, $receipt, $bankBridge->sharingPartners($this->getUser(), $receipt, $date)) as $option) {
                if ($account !== null && $option['transaction']->getAccount() !== $account) {
                    continue;
                }
                $candidates[] = $describe($option['transaction']) + ['proposed' => true, 'current' => false, 'sharedWith' => array_map($name, $option['partners']), 'waiting' => true];
            }
        }
        $near = [];
        if ($proposed($candidates) === [] && $taken === []) {
            $store = $receipt->getStore() !== null ? $encryption->decrypt($receipt->getStore()->getEncryptedName()) : $encryption->decrypt($receipt->getEncryptedStoreNameGuess());
            $words = array_filter([(string) $receipt->getStoreChainGuess(), (string) $receipt->getStore()?->getChain(), (string) strtok($store, ' ')]);
            foreach ($bankBridge->nearMisses($this->getUser(), $amount, $date, $receipt, $words) as $miss) {
                $near[] = $describe($miss['transaction']) + ['named' => $miss['named']];
            }
        }

        return $this->json(['candidates' => $candidates, 'near' => $near, 'taken' => $taken]);
    }

    /** Lit tout de suite un ticket reste en attente de lecture (lecture a part non lancee ou interrompue). */
    #[Route('/receipts/{publicId}/read-now', name: 'receipt_read_now', methods: ['POST'])]
    public function receiptReadNow(string $publicId, Request $request, CourseReceiptRepository $receiptRepository, CourseReceiptImportService $importService, EntityManagerInterface $entityManager, CourseQueue $queue): Response
    {
        if (!$this->isCsrfTokenValid('courses_receipt_read_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $receipt = $this->receiptOr404($publicId, $receiptRepository);
        // Le meme verrou que la file: un ticket n'est jamais lu deux fois en meme temps.
        $lock = $queue->receiptLock($publicId);
        if (!$lock->acquire()) {
            $this->addFlash('info', 'Ce ticket est en train d\'être lu : il apparaîtra dans « À relire » dès que ce sera fini.');

            return $this->redirectToRoute('app_courses_receipts');
        }
        try {
            // La file l'a peut-etre lu entre-temps.
            $entityManager->refresh($receipt);
            if ($receipt->getStatus() === CourseReceipt::STATUS_PROCESSING) {
                @set_time_limit(300);
                $importService->readPending($receipt);
                $entityManager->flush();
            }
        } finally {
            $lock->release();
        }
        $queue->prepareView($receipt);

        return $this->redirectToRoute('app_courses_receipt_review', ['publicId' => $publicId]);
    }

    /**
     * Relecture par Claude, a la demande: les lignes affichees sont remplacees par sa lecture. Ce qui
     * part: l'image du ticket, lignes personnelles blanchies, et le texte lu sans ces lignes.
     */
    #[Route('/receipts/{publicId}/ai-read', name: 'receipt_ai_read', methods: ['POST'])]
    public function receiptAiRead(string $publicId, Request $request, CourseReceiptRepository $receiptRepository, CourseReceiptImportService $importService, CourseAiReader $aiReader, EntityManagerInterface $entityManager): Response
    {
        if (!$this->isCsrfTokenValid('courses_receipt_ai_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $receipt = $this->receiptOr404($publicId, $receiptRepository);
        // Aucun appel payant pour un ticket archive ou dont la lecture est encore en cours.
        if ($receipt->isArchived()) {
            $this->addFlash('warning', 'Ce ticket est archivé : il n\'est plus modifiable.');

            return $this->redirectToRoute('app_courses_receipts');
        }
        if ($receipt->getStatus() === CourseReceipt::STATUS_PROCESSING) {
            $this->addFlash('info', 'La lecture de ce ticket est encore en cours.');

            return $this->redirectToRoute('app_courses_receipts');
        }
        @set_time_limit(360);
        try {
            $importService->rereadWithAiFromAttachment($this->getUser(), $receipt);
            $entityManager->flush();
            $this->addFlash('success', sprintf('Ticket relu par %s : comparez les lignes au ticket avant de confirmer.', $aiReader->modelLabel((string) $receipt->getReadingFormat()) ?? 'Claude'));
        } catch (CourseAiException $exception) {
            // L'appel est compte meme s'il a echoue.
            $entityManager->flush();
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_courses_receipt_review', ['publicId' => $publicId]);
    }

    #[Route('/receipts/{publicId}', name: 'receipt_show', methods: ['GET'])]
    public function receiptShow(
        string $publicId,
        CourseReceiptRepository $receiptRepository,
        CourseAttachmentRepository $attachmentRepository,
        CourseProductRepository $productRepository,
        CourseStoreManager $storeManager,
        CourseProductManager $productManager,
        BankAccountManager $accountManager,
        BankEncryptionService $encryption,
        CourseBankBridge $bankBridge,
    ): Response {
        $receipt = $this->receiptOr404($publicId, $receiptRepository);

        $lineRows = [];
        foreach ($receipt->getLines() as $line) {
            $lineRows[] = [
                'publicId' => $line->getPublicId(),
                'kind' => $line->getKind(),
                'rawLabel' => $encryption->decrypt($line->getEncryptedRawLabel()),
                'product' => $line->getProduct(),
                'productName' => $line->getProduct() !== null ? $productManager->name($line->getProduct()) : null,
                'categoryName' => $line->getCategory()?->getName(),
                'quantity' => $line->getQuantity(),
                'unit' => $line->getUnit(),
                'unitPrice' => $line->getUnitPrice(),
                'lineTotal' => $line->getLineTotal(),
                'discount' => $line->getDiscountAmount(),
                'paid' => $line->getPaidAmount(),
            ];
        }

        $paymentRows = [];
        foreach ($receipt->getPayments() as $payment) {
            $transaction = $payment->getBankTransaction();
            $paymentRows[] = [
                'kindLabel' => $payment->getKindLabel(),
                'amount' => $payment->getAmount(),
                'accountName' => $payment->getAccount() !== null ? $accountManager->displayName($payment->getAccount()) : null,
                'transaction' => $transaction,
                'transactionLabel' => $transaction !== null ? $bankBridge->label($transaction) : null,
                'attachedExisting' => $payment->isAttachedExisting(),
            ];
        }

        return $this->render('courses/receipt_show.html.twig', [
            'receipt' => $receipt,
            'lineRows' => $lineRows,
            'paymentRows' => $paymentRows,
            'attachments' => $attachmentRepository->findActiveForReceipt($receipt),
            'productChoices' => $this->productChoices($productRepository, $productManager),
            'storeManager' => $storeManager,
            'productManager' => $productManager,
        ]);
    }

    #[Route('/receipts/{publicId}/lines/{linePublicId}/product', name: 'receipt_line_reassign_product', methods: ['POST'])]
    public function receiptLineReassignProduct(
        string $publicId,
        string $linePublicId,
        Request $request,
        CourseReceiptRepository $receiptRepository,
        CourseReceiptLineRepository $lineRepository,
        CourseProductRepository $productRepository,
        CourseReceiptReviewService $reviewService,
        EntityManagerInterface $entityManager,
    ): Response {
        if (!$this->isCsrfTokenValid('courses_line_product_' . $linePublicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }

        $receipt = $this->receiptOr404($publicId, $receiptRepository);
        $line = $lineRepository->findOneForUserByPublicId($this->getUser(), $linePublicId);
        $product = $productRepository->findOneForUserByPublicId($this->getUser(), (string) $request->request->get('product'));

        if ($line === null || $line->getReceipt() !== $receipt || $product === null) {
            throw $this->createNotFoundException();
        }

        try {
            $reviewService->reassignLineProduct($this->getUser(), $line, $product);
            $entityManager->flush();
            $this->addFlash('success', 'Le produit de cette ligne a été corrigé.');
        } catch (\DomainException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_courses_receipt_show', ['publicId' => $publicId]);
    }

    #[Route('/receipts/{publicId}/archive', name: 'receipt_archive', methods: ['POST'])]
    public function receiptArchive(string $publicId, Request $request, CourseReceiptRepository $receiptRepository, CourseReceiptReviewService $reviewService, EntityManagerInterface $entityManager): Response
    {
        if (!$this->isCsrfTokenValid('courses_receipt_archive_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }

        $receipt = $this->receiptOr404($publicId, $receiptRepository);
        if ($receipt->isArchived()) {
            // Deja archive (double clic, autre onglet): rien n'est refait.
            $this->addFlash('info', 'Ce ticket est déjà archivé.');

            return $this->redirectToRoute('app_courses_receipts');
        }
        $reviewService->archive($this->getUser(), $receipt);
        $entityManager->flush();
        $this->addFlash('warning', 'Le ticket a été archivé.');
        foreach ($reviewService->notices() as $notice) {
            $this->addFlash('info', $notice);
        }

        return $this->redirectToRoute('app_courses_receipts');
    }

    #[Route('/stores', name: 'stores', methods: ['GET'])]
    public function stores(CourseStoreRepository $storeRepository, CourseStoreManager $storeManager, \App\Service\Course\CourseChainRegistry $chainRegistry, \App\Service\Course\CourseStoreDeduplicator $deduplicator): Response
    {
        $stores = $this->sortedStores($storeRepository);
        // L'enseigne de chaque magasin (celle qui porte le logo): "Auchan" pour l'hypermarche comme pour son Drive.
        $chains = $chainRegistry->sync($this->getUser());
        $storeChains = [];
        $chainStores = [];
        foreach ($stores as $store) {
            $key = \App\Service\Course\CourseChains::fold(\App\Service\Course\CourseChains::of($store, $storeManager->name($store)));
            $storeChains[$store->getId()] = $chains[$key] ?? null;
            $chainStores[$key] = ($chainStores[$key] ?? 0) + 1;
        }

        return $this->render('courses/stores.html.twig', [
            'stores' => $stores,
            'storeManager' => $storeManager,
            'chains' => array_filter($chains, static fn (string $key): bool => isset($chainStores[$key]), ARRAY_FILTER_USE_KEY),
            'chainStores' => $chainStores,
            'storeChains' => $storeChains,
            'duplicates' => $deduplicator->plan($this->getUser()),
        ]);
    }

    /** Tout ce qui a ete achete dans un magasin: dernier prix de chaque produit, et comparaison avec les autres magasins. */
    #[Route('/stores/{publicId}', name: 'store_show', requirements: ['publicId' => '[0-9A-HJKMNP-TV-Z]{26}'], methods: ['GET'])]
    public function storeShow(string $publicId, CourseStoreRepository $storeRepository, CourseStoreManager $storeManager, CourseProductPriceAnalyticsService $analytics): Response
    {
        $store = $this->storeOr404($publicId, $storeRepository);

        return $this->render('courses/store_show.html.twig', [
            'store' => $store,
            'storeName' => $storeManager->name($store),
            'rows' => $analytics->storeCatalog($this->getUser(), $store),
        ]);
    }

    #[Route('/stores/new', name: 'store_new', methods: ['GET', 'POST'])]
    public function storeNew(Request $request, CourseStoreManager $storeManager, EntityManagerInterface $entityManager): Response
    {
        $form = $this->createForm(CourseStoreType::class, ['country' => 'FR', 'usual' => true]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $storeManager->save($this->getUser(), new CourseStore(), $form->getData());
            $entityManager->flush();
            $this->addFlash('success', 'Le magasin a été créé.');

            return $this->redirectToRoute('app_courses_stores');
        }

        return $this->render('courses/store_form.html.twig', ['title' => 'Nouveau magasin', 'form' => $form]);
    }

    #[Route('/stores/{publicId}/edit', name: 'store_edit', methods: ['GET', 'POST'])]
    public function storeEdit(string $publicId, Request $request, CourseStoreRepository $storeRepository, CourseStoreManager $storeManager, EntityManagerInterface $entityManager): Response
    {
        $store = $this->storeOr404($publicId, $storeRepository);
        $form = $this->createForm(CourseStoreType::class, [
            'name' => $storeManager->name($store),
            'chain' => $store->getChain(),
            'address' => $storeManager->address($store),
            'country' => $store->getCountry(),
            'usual' => $store->isUsual(),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $storeManager->save($this->getUser(), $store, $form->getData());
            $entityManager->flush();
            $this->addFlash('success', 'Le magasin a été modifié.');

            return $this->redirectToRoute('app_courses_stores');
        }

        return $this->render('courses/store_form.html.twig', [
            'title' => 'Modifier le magasin',
            'form' => $form,
            'store' => $store,
            'others' => array_values(array_filter($this->sortedStores($storeRepository), static fn (CourseStore $other): bool => $other !== $store)),
            'storeManager' => $storeManager,
        ]);
    }

    /** Fusionne ce magasin dans un autre: ses tickets, ses offres et ses libelles appris passent a l'autre. */
    #[Route('/stores/{publicId}/merge', name: 'store_merge', methods: ['POST'])]
    public function storeMerge(string $publicId, Request $request, CourseStoreRepository $storeRepository, CourseStoreManager $storeManager, EntityManagerInterface $entityManager): Response
    {
        $store = $this->storeOr404($publicId, $storeRepository);
        if (!$this->isCsrfTokenValid('courses_store_merge_' . $store->getPublicId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $target = $storeRepository->findOneForUserByPublicId($this->getUser(), (string) $request->request->get('target'));
        if ($target === null || $target === $store || $target->isArchived()) {
            $this->addFlash('error', 'Choisissez le magasin à garder.');

            return $this->redirectToRoute('app_courses_store_edit', ['publicId' => $store->getPublicId()]);
        }
        $moved = $storeManager->merge($this->getUser(), $store, $target);
        $entityManager->flush();
        $this->addFlash('success', sprintf('« %s » est fusionné dans « %s » : %d ticket(s) repris. Les prochains tickets portant cet en-tête iront au magasin gardé.', $storeManager->name($store), $storeManager->name($target), $moved));

        return $this->redirectToRoute('app_courses_store_show', ['publicId' => $target->getPublicId()]);
    }

    /** Bascule "magasin d'habitude": seuls ceux-la entrent dans le calcul des listes de courses. */
    #[Route('/stores/{publicId}/usual', name: 'store_usual', methods: ['POST'])]
    public function storeUsual(string $publicId, Request $request, CourseStoreRepository $storeRepository, EntityManagerInterface $entityManager): Response
    {
        if (!$this->isCsrfTokenValid('courses_store_usual_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $store = $this->storeOr404($publicId, $storeRepository);
        $store->setUsual(!$store->isUsual());
        $entityManager->flush();

        return $this->redirectToRoute('app_courses_stores');
    }

    #[Route('/stores/{publicId}/archive', name: 'store_archive', methods: ['POST'])]
    public function storeArchive(string $publicId, Request $request, CourseStoreRepository $storeRepository, CourseStoreManager $storeManager, EntityManagerInterface $entityManager): Response
    {
        if (!$this->isCsrfTokenValid('courses_store_archive_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }

        $storeManager->archive($this->getUser(), $this->storeOr404($publicId, $storeRepository));
        $entityManager->flush();
        $this->addFlash('warning', 'Le magasin a été archivé.');

        return $this->redirectToRoute('app_courses_stores');
    }

    /** Vue detaillee: un produit par ligne, tel que les tickets l'ont cree. */
    #[Route('/products/detail', name: 'products_detail', methods: ['GET'])]
    public function productsDetail(CourseProductRepository $productRepository, CourseProductManager $productManager, CourseReceiptLineRepository $lineRepository, CourseProductOrganizer $organizer): Response
    {
        return $this->render('courses/products_detail.html.twig', [
            'products' => $this->sortedProducts($productRepository),
            'productManager' => $productManager,
            'organizer' => $organizer,
            'purchases' => $lineRepository->countConfirmedByProduct($this->getUser()),
        ]);
    }

    /** Rapprochements proposes: deux fiches qui semblent etre le meme article, a accepter ou a refuser. */
    #[Route('/products/suggestions', name: 'product_suggestions', methods: ['GET'])]
    public function productSuggestions(CourseProductMergeSuggestionRepository $suggestionRepository, CourseProductManager $productManager, CourseProductOrganizer $organizer, CourseReceiptLineRepository $lineRepository): Response
    {
        return $this->render('courses/product_suggestions.html.twig', [
            'suggestions' => $suggestionRepository->findPendingForUser($this->getUser()),
            'productManager' => $productManager,
            'organizer' => $organizer,
            'purchases' => $lineRepository->countConfirmedByProduct($this->getUser()),
        ]);
    }

    #[Route('/products/suggestions/{publicId}/{decision}', name: 'product_suggestion_decide', requirements: ['decision' => 'accept|refuse'], methods: ['POST'])]
    public function productSuggestionDecide(string $publicId, string $decision, Request $request, CourseProductMergeSuggestionRepository $suggestionRepository, CourseProductOrganizer $organizer, EntityManagerInterface $entityManager): Response
    {
        $suggestion = $suggestionRepository->findOneForUserByPublicId($this->getUser(), $publicId);
        if ($suggestion === null) {
            throw $this->createNotFoundException();
        }
        if (!$this->isCsrfTokenValid('courses_suggestion_' . $suggestion->getPublicId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        if ($decision === 'accept') {
            $organizer->accept($this->getUser(), $suggestion);
            $this->addFlash('success', 'Les deux fiches sont réunies : les achats de la première sont repris par la seconde.');
        } else {
            $organizer->refuse($suggestion);
            $this->addFlash('info', 'Proposition refusée : ces deux fiches restent séparées et ne seront plus proposées.');
        }
        $entityManager->flush();

        return $this->redirectToRoute('app_courses_product_suggestions');
    }

    /** Lance a part la recherche par Claude de tous les produits jamais recherches. */
    #[Route('/products/research', name: 'products_research', methods: ['POST'])]
    public function productsResearch(Request $request, CourseProductResearcher $researcher, CourseProductResearchLauncher $launcher): Response
    {
        if (!$this->isCsrfTokenValid('courses_products_research', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        if (!$researcher->isConfigured()) {
            $this->addFlash('error', 'La clé de l\'API Claude n\'est pas posée : la recherche est éteinte.');
        } elseif ($launcher->launchAll($this->getUser())) {
            $this->addFlash('info', 'Recherche lancée : les produits reçoivent leur nom usuel au fur et à mesure. Rechargez cette page dans quelques minutes.');
        } else {
            $this->addFlash('error', 'La recherche n\'a pas pu être lancée à part sur cette machine. Lancez la commande app:courses:research-products.');
        }

        return $this->redirectToRoute('app_courses_products');
    }

    /** Recherche tout de suite un produit avec Claude (la page attend le resultat). */
    #[Route('/products/{publicId}/research', name: 'product_research', methods: ['POST'])]
    public function productResearch(string $publicId, Request $request, CourseProductRepository $productRepository, CourseProductResearcher $researcher): Response
    {
        $product = $this->productOr404($publicId, $productRepository);
        if (!$this->isCsrfTokenValid('courses_product_research_' . $product->getPublicId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        if (!$researcher->isConfigured()) {
            $this->addFlash('error', 'La clé de l\'API Claude n\'est pas posée : la recherche est éteinte.');
        } else {
            $summary = $researcher->research($this->getUser(), [$product]);
            foreach ($researcher->errors() as $error) {
                $this->addFlash('error', $error);
            }
            if ($summary['named'] > 0) {
                $this->addFlash('success', sprintf('Produit recherché. Coût estimé : %s $.', number_format($summary['cost'], 2, ',', ' ')));
            } elseif ($summary['products'] > 0) {
                $this->addFlash('warning', 'Claude n\'a pas su dire avec assez d\'assurance ce qu\'est ce produit : rien n\'a été changé. Donnez-lui un nom usuel vous-même.');
            }
        }

        return $this->redirectToRoute($product->isArchived() ? 'app_courses_products' : 'app_courses_product_edit', $product->isArchived() ? [] : ['publicId' => $product->getPublicId()]);
    }

    /**
     * Classer d'un coup les produits ranges dans "Autres" (ou sans categorie). Les tickets confirmes
     * suivent, et la repartition de leurs operations dans la Banque est refaite.
     */
    #[Route('/products/classify', name: 'products_classify', methods: ['GET', 'POST'])]
    public function productsClassify(
        Request $request,
        CourseProductRepository $productRepository,
        CourseProductManager $productManager,
        CourseCategoryRepository $categoryRepository,
        CourseReceiptReviewService $reviewService,
        CourseReceiptLineRepository $lineRepository,
        EntityManagerInterface $entityManager,
    ): Response {
        $pending = array_values(array_filter($this->sortedProducts($productRepository), static fn (CourseProduct $product): bool => $product->getCategory() === null || mb_strtolower($product->getCategory()->getName()) === 'autres'));

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('courses_products_classify', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException('Token CSRF invalide.');
            }
            $chosen = (array) $request->request->all('category');
            $changes = [];
            foreach ($pending as $product) {
                $category = isset($chosen[$product->getPublicId()]) && $chosen[$product->getPublicId()] !== '' ? $categoryRepository->findOneForUserByPublicId($this->getUser(), (string) $chosen[$product->getPublicId()]) : null;
                if ($category !== null && $category !== $product->getCategory()) {
                    $changes[] = ['product' => $product, 'from' => $product->getCategory()];
                    // Une categorie choisie ici est celle de l'utilisateur: la recherche ne la remplacera pas.
                    $product->setCategory($category)->setCategoryByUser(true);
                }
            }
            $followed = $reviewService->followProductCategories($this->getUser(), $changes);
            $entityManager->flush();
            $this->addFlash($changes !== [] ? 'success' : 'info', $changes !== []
                ? sprintf('%d produit(s) classé(s). %d ligne(s) de ticket ont suivi ; la répartition des opérations de %d ticket(s) a été refaite dans la Banque.', count($changes), $followed['lines'], $followed['receipts'])
                : 'Aucune catégorie choisie : rien n\'a changé.');

            return $this->redirectToRoute('app_courses_products_classify');
        }

        return $this->render('courses/products_classify.html.twig', [
            'products' => $pending,
            'productManager' => $productManager,
            'categories' => $categoryRepository->findActiveForUser($this->getUser()),
            'purchases' => $lineRepository->countConfirmedByProduct($this->getUser()),
        ]);
    }

    #[Route('/products/new', name: 'product_new', methods: ['GET', 'POST'])]
    public function productNew(Request $request, CourseProductManager $productManager, CourseCategoryRepository $categoryRepository, CourseProductOrganizer $organizer, BankEncryptionService $encryption, EntityManagerInterface $entityManager): Response
    {
        // « Créer la fiche du produit » depuis le lecteur de code-barres: le code lu est deja dans le formulaire.
        $initial = ['defaultUnit' => CourseProduct::UNIT_PIECE];
        $barcode = preg_replace('/\D+/', '', (string) $request->query->get('barcode', '')) ?? '';
        if (\App\Service\Course\CourseBarcodeLookup::valid($barcode)) {
            $initial['barcode'] = $barcode;
        }
        $form = $this->createForm(CourseProductType::class, $initial, [
            'category_choices' => $this->categoryChoices($categoryRepository),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $product = $productManager->save($this->getUser(), new CourseProduct(), $form->getData());
            $organizer->assign($this->getUser(), $product, (string) ($form->get('usualName')->getData() ?? ''));
            $brand = trim((string) ($form->get('brand')->getData() ?? ''));
            $product->setEncryptedBrand($brand !== '' ? $encryption->encrypt($brand) : null);
            // Un produit cree a la main porte la categorie choisie par l'utilisateur.
            $product->setCategoryByUser($product->getCategory() !== null);
            $entityManager->flush();
            $this->addFlash('success', 'Le produit a été créé.');

            return $this->redirectToRoute('app_courses_products');
        }

        return $this->render('courses/product_form.html.twig', ['title' => 'Nouveau produit', 'form' => $form]);
    }

    #[Route('/products/{publicId}/edit', name: 'product_edit', methods: ['GET', 'POST'])]
    public function productEdit(string $publicId, Request $request, CourseProductRepository $productRepository, CourseProductManager $productManager, CourseCategoryRepository $categoryRepository, CourseReceiptReviewService $reviewService, CourseProductOrganizer $organizer, CourseProductResearcher $researcher, BankEncryptionService $encryption, EntityManagerInterface $entityManager): Response
    {
        $product = $this->productOr404($publicId, $productRepository);
        $previousCategory = $product->getCategory();
        $form = $this->createForm(CourseProductType::class, [
            'name' => $productManager->name($product),
            'usualName' => $organizer->usualName($product),
            'brand' => $organizer->brand($product),
            'category' => $product->getCategory(),
            'defaultUnit' => $product->getDefaultUnit(),
            'packageQuantity' => $product->getPackageQuantity(),
            'contentUnit' => $product->getContentUnit(),
            'barcode' => $product->getBarcode(),
            'germanName' => $productManager->germanName($product),
        ], [
            'category_choices' => $this->categoryChoices($categoryRepository),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $productManager->save($this->getUser(), $product, $form->getData());
            $organizer->assign($this->getUser(), $product, (string) ($form->get('usualName')->getData() ?? ''));
            $brand = trim((string) ($form->get('brand')->getData() ?? ''));
            $product->setEncryptedBrand($brand !== '' ? $encryption->encrypt($brand) : null);
            if ($product->getCategory() !== $previousCategory) {
                // Une categorie choisie ici est celle de l'utilisateur: la recherche ne la remplacera pas.
                $product->setCategoryByUser(true);
            }
            $entityManager->flush();
            $organizer->organize($this->getUser());
            // La nouvelle categorie est reportee sur les tickets confirmes et sur leurs operations.
            $followed = $reviewService->followProductCategories($this->getUser(), [['product' => $product, 'from' => $previousCategory]]);
            $entityManager->flush();
            $this->addFlash('success', 'Le produit a été modifié.' . ($followed['lines'] > 0 ? sprintf(' %d ligne(s) de ticket ont suivi sa nouvelle catégorie ; la répartition des opérations de %d ticket(s) a été refaite dans la Banque.', $followed['lines'], $followed['receipts']) : ''));

            return $this->redirectToRoute('app_courses_products');
        }

        return $this->render('courses/product_form.html.twig', [
            'title' => 'Modifier le produit',
            'form' => $form,
            'product' => $product,
            'others' => array_values(array_filter($this->sortedProducts($productRepository), static fn (CourseProduct $other): bool => $other !== $product)),
            'productManager' => $productManager,
            'researchConfigured' => $researcher->isConfigured(),
        ]);
    }

    /** Fusionne ce produit dans un autre: ses achats, ses libelles de ticket et ses offres passent a l'autre. */
    #[Route('/products/{publicId}/merge', name: 'product_merge', methods: ['POST'])]
    public function productMerge(string $publicId, Request $request, CourseProductRepository $productRepository, CourseProductManager $productManager, EntityManagerInterface $entityManager): Response
    {
        $product = $this->productOr404($publicId, $productRepository);
        if (!$this->isCsrfTokenValid('courses_product_merge_' . $product->getPublicId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $target = $productRepository->findOneForUserByPublicId($this->getUser(), (string) $request->request->get('target'));
        if ($target === null || $target === $product || $target->isArchived()) {
            $this->addFlash('error', 'Choisissez le produit à garder.');

            return $this->redirectToRoute('app_courses_product_edit', ['publicId' => $product->getPublicId()]);
        }
        $moved = $productManager->merge($this->getUser(), $product, $target);
        $entityManager->flush();
        $this->addFlash('success', sprintf('« %s » est fusionné dans « %s » : %d achat(s) repris. Les prochains tickets portant ses libellés iront au produit gardé.', $productManager->name($product), $productManager->name($target), $moved));

        return $this->redirectToRoute('app_courses_analytics', ['product' => $target->getPublicId()]);
    }

    #[Route('/products/{publicId}/archive', name: 'product_archive', methods: ['POST'])]
    public function productArchive(string $publicId, Request $request, CourseProductRepository $productRepository, CourseProductManager $productManager, EntityManagerInterface $entityManager): Response
    {
        if (!$this->isCsrfTokenValid('courses_product_archive_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }

        $productManager->archive($this->getUser(), $this->productOr404($publicId, $productRepository));
        $entityManager->flush();
        $this->addFlash('warning', 'Le produit a été archivé.');

        return $this->redirectToRoute('app_courses_products');
    }

    #[Route('/shopping-lists', name: 'shopping_lists', methods: ['GET'])]
    public function shoppingLists(CourseShoppingListRepository $shoppingListRepository): Response
    {
        return $this->render('courses/shopping_lists.html.twig', [
            'lists' => $shoppingListRepository->findActiveForUser($this->getUser()),
        ]);
    }

    #[Route('/shopping-lists/new', name: 'shopping_list_new', methods: ['GET', 'POST'])]
    public function shoppingListNew(Request $request, EntityManagerInterface $entityManager): Response
    {
        $list = new CourseShoppingList();
        $form = $this->createForm(CourseShoppingListType::class, $list);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $list->setUser($this->getUser());
            $entityManager->persist($list);
            $entityManager->flush();
            $this->addFlash('success', 'La liste de courses a été créée.');

            return $this->redirectToRoute('app_courses_shopping_list_show', ['publicId' => $list->getPublicId()]);
        }

        return $this->render('courses/shopping_list_form.html.twig', ['form' => $form]);
    }

    #[Route('/shopping-lists/{publicId}/archive', name: 'shopping_list_archive', methods: ['POST'])]
    public function shoppingListArchive(string $publicId, Request $request, CourseShoppingListRepository $shoppingListRepository, EntityManagerInterface $entityManager): Response
    {
        if (!$this->isCsrfTokenValid('courses_list_archive_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }

        $this->shoppingListOr404($publicId, $shoppingListRepository)->archive();
        $entityManager->flush();
        $this->addFlash('warning', 'La liste de courses a été archivée.');

        return $this->redirectToRoute('app_courses_shopping_lists');
    }

    /**
     * @param array<int, mixed> $rawLines
     * @return list<array<string, mixed>>
     */
    private function lineRowsFromSubmission(array $rawLines, CourseProductRepository $productRepository, CourseCategoryRepository $categoryRepository): array
    {
        $rows = [];
        foreach ($rawLines as $row) {
            if (!is_array($row)) {
                continue;
            }
            $productPublicId = trim((string) ($row['product'] ?? ''));
            $categoryPublicId = trim((string) ($row['category'] ?? ''));
            $rows[] = [
                'rawLabel' => (string) ($row['rawLabel'] ?? ''),
                'kind' => (string) ($row['kind'] ?? CourseReceiptLine::KIND_PRODUCT),
                'product' => $productPublicId !== '' ? $productRepository->findOneForUserByPublicId($this->getUser(), $productPublicId) : null,
                'newProductName' => (string) ($row['newProductName'] ?? ''),
                'category' => $categoryPublicId !== '' ? $categoryRepository->findOneForUserByPublicId($this->getUser(), $categoryPublicId) : null,
                'quantity' => (string) ($row['quantity'] ?? ''),
                'unit' => (string) ($row['unit'] ?? CourseProduct::UNIT_PIECE),
                'unitPrice' => (string) ($row['unitPrice'] ?? ''),
                'lineTotal' => (string) ($row['lineTotal'] ?? ''),
                'discount' => (string) ($row['discount'] ?? ''),
                'barcode' => (string) ($row['barcode'] ?? ''),
                'confidence' => null,
                // Position de la ligne sur l'image, renvoyee telle quelle par le formulaire (« page:x,y,w,h »).
                'box' => preg_match('/^\d{1,3}:[0-9.]{1,8}(,[0-9.]{1,8}){3}$/', (string) ($row['box'] ?? '')) === 1 ? (string) $row['box'] : null,
                'priceAlert' => null,
            ];
        }

        return $rows;
    }

    /**
     * @param array<int, mixed> $rawPayments
     * @return list<array{kind:string, amount:string, account:string, operation:string}>
     */
    private function paymentRowsFromSubmission(array $rawPayments): array
    {
        $rows = [];
        foreach ($rawPayments as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rows[] = [
                'kind' => (string) ($row['kind'] ?? CourseParsedPayment::KIND_CARD),
                'amount' => (string) ($row['amount'] ?? ''),
                'account' => (string) ($row['account'] ?? ''),
                'operation' => (string) ($row['operation'] ?? ''),
            ];
        }

        return $rows;
    }

    /**
     * Parties du paiement a afficher: celles du ticket deja confirme, sinon celles lues sur le ticket,
     * sinon une seule partie pour le total. Un moyen qui ne passe pas par un compte (bon d'achat,
     * cagnotte, especes, titres-restaurant) est propose "hors Banque"; pour une carte, le compte n'est
     * pre-rempli que s'il a ete choisi a l'import ou s'il n'existe qu'un compte possible.
     *
     * @return list<array{kind:string, amount:string, account:string, operation:string}>
     */
    private function paymentRowsFromReceipt(CourseReceipt $receipt, BankAccountRepository $accountRepository): array
    {
        $rows = [];
        if ($receipt->getPayments()->count() > 0) {
            foreach ($receipt->getPayments() as $payment) {
                $rows[] = [
                    'kind' => $payment->getKind(),
                    'amount' => number_format($payment->getAmount(), 2, '.', ''),
                    'account' => $payment->getAccount()?->getPublicId() ?? CourseReceiptReviewService::ACCOUNT_OUTSIDE,
                    'operation' => $payment->getBankTransaction()?->getPublicId() ?? ($payment->getAccount() !== null ? CourseReceiptReviewService::OPERATION_NEW : ''),
                ];
            }

            return $rows;
        }

        $paying = array_values(array_filter($accountRepository->findActiveForUser($this->getUser()), static fn (BankAccount $account): bool => !$account->isLoan()));
        $default = $receipt->getAccount()?->getPublicId() ?? (count($paying) === 1 ? $paying[0]->getPublicId() : '');
        foreach ($receipt->getDetectedPayments() as $detected) {
            $kind = (string) ($detected['kind'] ?? CourseParsedPayment::KIND_OTHER);
            $rows[] = [
                'kind' => $kind,
                'amount' => number_format((float) ($detected['amount'] ?? 0), 2, '.', ''),
                'account' => $kind === CourseParsedPayment::KIND_CARD ? $default : ($kind === CourseParsedPayment::KIND_OTHER ? '' : CourseReceiptReviewService::ACCOUNT_OUTSIDE),
                'operation' => '',
            ];
        }
        if ($rows === []) {
            $total = $receipt->getDetectedTotal();
            $rows[] = ['kind' => CourseParsedPayment::KIND_CARD, 'amount' => $total !== null ? number_format($total, 2, '.', '') : '', 'account' => $default, 'operation' => ''];
        }

        return $rows;
    }

    /** @return CourseProduct[] produits actifs, par ordre alphabetique */
    private function sortedProducts(CourseProductRepository $repository): array
    {
        return $this->sorter->sort($repository->findActiveForUser($this->getUser()), fn (CourseProduct $product): string => $this->productNames->name($product));
    }

    /** @return CourseStore[] magasins actifs, par ordre alphabetique */
    private function sortedStores(CourseStoreRepository $repository): array
    {
        return $this->sorter->sort($repository->findActiveForUser($this->getUser()), fn (CourseStore $store): string => $this->storeNames->name($store));
    }

    /** @return array<string, mixed>|null alerte de prix d'une ligne de produit, ou null */
    private function priceAlert(CourseReceiptPriceCheck $priceCheck, CourseReceiptLine $line, string $label): ?array
    {
        $price = $line->getProduct() !== null && $line->isProduct()
            ? CoursePriceObservationWriter::ticketPrice($line->getQuantity(), $line->getUnitPrice(), $line->getLineTotal(), $line->getDiscountAmount())
            : null;
        if ($price === null) {
            return null;
        }
        $result = $priceCheck->check($this->getUser(), $line->getProduct(), (float) $price['unitPrice'], (string) $line->getUnit(), $label);

        return $result['alert'] ? $result : null;
    }

    private function receiptOr404(string $publicId, CourseReceiptRepository $repository): CourseReceipt
    {
        $receipt = $repository->findOneForUserByPublicId($this->getUser(), $publicId);
        if (!$receipt instanceof CourseReceipt) {
            throw $this->createNotFoundException();
        }

        return $receipt;
    }

    /**
     * Tickets dont celui-ci est peut-etre le doublon: meme enseigne et meme total a trois jours pres, ou
     * ticket qui porte deja l'operation que ce ticket chercherait.
     *
     * @return list<CourseReceipt>
     */
    private function possibleDuplicates(CourseReceipt $receipt, CourseReceiptRepository $receiptRepository, CourseBankBridge $bankBridge): array
    {
        $found = [];
        foreach ($receiptRepository->findPossibleDuplicates($this->getUser(), $receipt) as $other) {
            $found[$other->getPublicId()] = $other;
        }
        $date = $receipt->getPurchaseDate();
        $amount = $bankBridge->bankAmount($receipt);
        if ($date !== null && $amount >= 0.005 && $receipt->isPendingReview()) {
            foreach ($bankBridge->takenBy($this->getUser(), $amount, $date, $receipt) as $entry) {
                foreach ($entry['receipts'] as $other) {
                    $found[$other->getPublicId()] = $other;
                }
            }
        }

        return array_values($found);
    }

    private function storeOr404(string $publicId, CourseStoreRepository $repository): CourseStore
    {
        $store = $repository->findOneForUserByPublicId($this->getUser(), $publicId);
        if (!$store instanceof CourseStore) {
            throw $this->createNotFoundException();
        }

        return $store;
    }

    private function productOr404(string $publicId, CourseProductRepository $repository): CourseProduct
    {
        $product = $repository->findOneForUserByPublicId($this->getUser(), $publicId);
        if (!$product instanceof CourseProduct) {
            throw $this->createNotFoundException();
        }

        return $product;
    }

    private function shoppingListOr404(string $publicId, CourseShoppingListRepository $repository): CourseShoppingList
    {
        $list = $repository->findOneForUserByPublicId($this->getUser(), $publicId);
        if (!$list instanceof CourseShoppingList) {
            throw $this->createNotFoundException();
        }

        return $list;
    }

    private function accountChoices(BankAccountRepository $accountRepository, BankAccountManager $accountManager): array
    {
        $choices = [];
        foreach ($accountRepository->findActiveForUser($this->getUser()) as $account) {
            // Un pret ne porte pas d'operation: il ne peut pas payer un ticket.
            if ($account->isLoan()) {
                continue;
            }
            $label = $accountManager->displayName($account);
            $choices[$label !== '' ? $label : 'Compte ' . substr($account->getPublicId(), -6)] = $account;
        }

        return $choices;
    }

    private function categoryChoices(CourseCategoryRepository $categoryRepository): array
    {
        $choices = [];
        foreach ($categoryRepository->findActiveForUser($this->getUser()) as $category) {
            $choices[$category->getName()] = $category;
        }

        return $choices;
    }

    private function productChoices(CourseProductRepository $productRepository, CourseProductManager $productManager): array
    {
        $choices = [];
        foreach ($this->sortedProducts($productRepository) as $product) {
            $choices[$productManager->name($product)] = $product;
        }

        return $choices;
    }

    private function profileChoices(CourseImportProfileRepository $profileRepository): array
    {
        $choices = [];
        foreach ($profileRepository->findAllForUser($this->getUser()) as $profile) {
            $choices[$profile->getName()] = $profile;
        }

        return $choices;
    }

}
