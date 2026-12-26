<?php

namespace App\Controller;

use App\Entity\BankAccount;
use App\Entity\BankTransaction;
use App\Entity\CourseAttachment;
use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseReceiptPayment;
use App\Form\CourseReceiptUploadType;
use App\Model\CourseParsedPayment;
use App\Repository\BankAccountRepository;
use App\Repository\CourseAttachmentRepository;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseImportProfileRepository;
use App\Repository\CourseProductRepository;
use App\Repository\CourseReceiptLineRepository;
use App\Repository\CourseReceiptPaymentRepository;
use App\Repository\CourseReceiptRepository;
use App\Repository\CourseStoreRepository;
use App\Service\BankAccountManager;
use App\Service\BankAnticipatedChargeReader;
use App\Service\BankChoiceProvider;
use App\Service\BankEncryptionService;
use App\Entity\CourseLineHint;
use App\Model\CourseLineProposal;
use App\Service\Course\Ai\CourseAiBudget;
use App\Service\Course\Ai\CourseAiException;
use App\Service\Course\Ai\CourseAiReader;
use App\Service\Course\CourseArticles;
use App\Service\Course\CourseAttachmentManager;
use App\Service\Course\CourseBankCategoryMissing;
use App\Service\Course\CourseBankDistribution;
use App\Service\Course\CourseBankFallback;
use App\Service\Course\CourseBankMatcher;
use App\Service\Course\CourseBarcodeLookup;
use App\Service\Course\CourseDates;
use App\Service\Course\CoursePriceObservationWriter;
use App\Service\Course\CourseArticlePicker;
use App\Service\Course\CourseLineInsight;
use App\Service\Course\CourseProductManager;
use App\Service\Course\CourseQueue;
use App\Service\Course\CourseReadingException;
use App\Service\Course\CourseReceiptAutoConfirmer;
use App\Service\Course\CourseReceiptImportService;
use App\Service\Course\CourseReceiptLineView;
use App\Service\Course\CourseReceiptOperationLabel;
use App\Service\Course\Recognition\CourseLineHinter;
use App\Service\Course\CourseReceiptPriceCheck;
use App\Service\Course\CourseReceiptRefused;
use App\Service\Course\CourseReceiptReviewService;
use App\Service\Course\CourseReceiptViewer;
use App\Service\Course\CourseReceiptWrite;
use App\Service\Course\CourseStatisticsService;
use App\Service\Course\CourseStoreManager;
use App\Service\Course\CourseTimeLimit;
use App\Service\Course\CourseTypeSuccession;
use App\Service\FrenchCount;
use App\Service\FrenchNumber;
use App\Service\RequestText;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Tickets de courses: envoi d'un fichier, liste « À relire », relecture et correction, lecture relancee,
 * rattachement a la Banque, detail d'un ticket et archivage.
 */
#[Route('/courses', name: 'app_courses_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
class CourseReceiptController extends AbstractCourseController
{
    use FreesSession;

    /**
     * Champs qui decrivent un nouvel article, poses par le choix de l'article (« newTypeLabel »: le nom du type choisi,
     * pour le reafficher).
     */
    private const NEW_ARTICLE_FIELDS = ['newCreate', 'newType', 'newTypeLabel', 'newTypeName', 'newBrand', 'newPrecision', 'newCount', 'newEach', 'newContentUnit'];

    #[Route('/upload', name: 'receipt_upload', methods: ['GET', 'POST'])]
    public function receiptUpload(
        Request $request,
        CourseReceiptImportService $importService,
        BankAccountRepository $accountRepository,
        BankChoiceProvider $bankChoices,
        CourseImportProfileRepository $profileRepository,
        CourseQueue $queue,
        CourseAiReader $aiReader,
        EntityManagerInterface $entityManager,
        \App\Service\Course\CoursePendingUploadStore $pendingUploads,
        \App\Service\Course\CourseStoreManager $storeManager,
        \Psr\Log\LoggerInterface $logger,
    ): Response {
        // Dit sur la page ce qui peut partir a l'exterieur: la relecture automatique par Claude, si elle est permise.
        $aiAuto = $aiReader->canReadAutomatically($this->getUser());
        $form = $this->createForm(CourseReceiptUploadType::class, [], [
            'account_choices' => $bankChoices->accounts($this->getUser()),
            'profile_choices' => $this->profileChoices($profileRepository),
        ]);
        $form->handleRequest($request);

        // Le fichier a traiter: celui du formulaire, ou celui garde en attente quand l'utilisateur a
        // choisi « Envoyer quand même » apres l'avertissement « déjà envoyé ».
        $file = null;
        $account = null;
        $profile = null;
        $asSent = false;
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
            $asSent = ($pending['context']['asSent'] ?? null) === '1';
            $profile = ($pending['context']['profile'] ?? null) !== null ? $profileRepository->findOneForUserByPublicId($this->getUser(), $pending['context']['profile']) : null;
        } elseif ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            $file = $data['file'];
            $account = $data['account'] ?? null;
            $profile = $data['importProfile'] ?? null;
            $asSent = ($data['asSent'] ?? null) === '1';
            // Le meme fichier, octet pour octet, est deja porte par un ticket: rien n'est enregistre sans confirmation,
            // sinon le meme achat compterait deux fois.
            $previous = $importService->sentBefore($this->getUser(), $file);
            if ($previous !== null && $previous->getReceipt() !== null) {
                $first = $previous->getReceipt();

                return $this->render('courses/upload.html.twig', ['form' => $form, 'aiAuto' => $aiAuto, 'duplicate' => [
                    'name' => $file->getClientOriginalName(),
                    'sentAt' => $previous->getCreatedAt(),
                    'receipt' => $first,
                    'store' => $first->getStore() !== null ? $storeManager->name($first->getStore()) : null,
                    'token' => $pendingUploads->keep($this->getUser(), $file, ['account' => $account?->getPublicId(), 'profile' => $profile?->getPublicId(), 'asSent' => $asSent ? '1' : null]),
                ]]);
            }
        }

        if ($file !== null) {
            try {
                // Une image ou un PDF scanne est seulement enregistre ici: sa lecture se fait a part.
                $receipt = $importService->import($this->getUser(), $file, $account, $profile, true, null, null, $asSent);
            } catch (\RuntimeException|\InvalidArgumentException $exception) {
                if (!$exception instanceof CourseReadingException) {
                    $logger->error('Ticket non enregistré.', ['exception' => $exception]);
                }
                $this->addFlash('error', CourseReadingException::shown($exception, 'Le serveur n\'a pas pu enregistrer ce fichier : aucun ticket n\'a été créé. Réessayez dans un instant.'));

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
                $this->freeSession($request);
                CourseTimeLimit::allow(300);
                $importService->readPending($receipt);
                $entityManager->flush();
            }
            // L'image du ticket et la position de ses lignes se preparent a part, pour la relecture.
            $queue->prepareView($receipt);

            $siblings = $importService->siblings();
            if ($siblings !== []) {
                // Une bande de plusieurs tickets: chacun a le sien dans la liste.
                $confirmed = count(array_filter([$receipt, ...$siblings], static fn (CourseReceipt $one): bool => $one->isConfirmed()));
                $this->addFlash('info', FrenchCount::format('Ce fichier portait %d tickets, chacun avec son paiement : %d ticket(s) créé(s)%s.', count($siblings) + 1, count($siblings) + 1, $confirmed > 0 ? FrenchCount::format(', dont %d confirmé(s) sans relecture', $confirmed) : ''));

                return $this->redirectToRoute('app_courses_receipts');
            }
            if ($receipt->isConfirmed()) {
                $this->addFlash('success', 'Ticket lu et confirmé sans relecture : ses lignes tombent juste avec le total' . ($receipt->getBankedAmount() > 0 ? ' et son opération a été retrouvée dans la Banque.' : '.') . ' « Corriger ce ticket » permet de tout revoir.');

                return $this->redirectToRoute('app_courses_receipt_show', ['publicId' => $receipt->getPublicId()]);
            }

            if ($receipt->getStatus() === CourseReceipt::STATUS_FAILED) {
                $this->addFlash('error', "La lecture automatique a échoué : " . implode(' ', $receipt->getProcessingErrors()) . ' Vous pouvez saisir les lignes à la main ci-dessous.');
            } elseif ($receipt->getLines()->count() === 0) {
                $this->addFlash('warning', 'Le fichier a été lu, mais aucune ligne d\'article n\'a été reconnue. Saisissez les lignes à la main ci-dessous.');
            } else {
                $this->addFlash('success', 'Ticket lu. Comparez les lignes au ticket avant de confirmer.');
            }

            return $this->redirectToRoute('app_courses_receipt_review', ['publicId' => $receipt->getPublicId()]);
        }

        return $this->render('courses/upload.html.twig', ['form' => $form, 'aiAuto' => $aiAuto]);
    }

    #[Route('/receipts', name: 'receipts', methods: ['GET'])]
    public function receipts(Request $request, CourseReceiptRepository $receiptRepository, CourseStoreManager $storeManager, CourseQueue $queue, CourseStatisticsService $statistics, CourseBankFallback $bankFallback): Response
    {
        // Une recherche a trouve des tickets d'autres pages: leurs lignes seules.
        if ($request->isXmlHttpRequest() && $request->query->has('ids')) {
            $found = $receiptRepository->findBy(['user' => $this->getUser(), 'publicId' => array_slice(explode(',', (string) $request->query->get('ids')), 0, 40), 'status' => CourseReceipt::STATUS_CONFIRMED, 'archivedAt' => null], ['purchaseDate' => 'DESC', 'id' => 'DESC']);
            $receiptRepository->loadPayments($found);

            return new Response(implode('', array_map(fn (CourseReceipt $receipt): string => $this->renderView('courses/_receipt_row.html.twig', ['receipt' => $receipt, 'storeManager' => $storeManager]), $found)));
        }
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

        $confirmed = $receiptRepository->findConfirmedForUser($this->getUser(), $perPage, ($page - 1) * $perPage);
        $receiptRepository->loadPayments($confirmed);
        // Tous les tickets confirmes, en donnees legeres: la recherche porte sur toutes les pages.
        $all = $pages > 1 ? $receiptRepository->findConfirmedForUser($this->getUser(), $total) : $confirmed;
        $month = new \IntlDateFormatter('fr_FR', \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, null, null, 'LLLL');
        $index = array_map(static fn (CourseReceipt $receipt): array => [
            'key' => $receipt->getPublicId(),
            'name' => $receipt->getStore() !== null ? $storeManager->name($receipt->getStore()) : 'Magasin inconnu',
            'extra' => implode(' ', [(string) $receipt->getStore()?->getChain(), (string) $receipt->getPurchaseDate()?->format('d/m/Y'), $receipt->getPurchaseDate() !== null ? $month->format($receipt->getPurchaseDate()) : '', number_format((float) $receipt->getTotalAmount(), 2, ',', '')]),
        ], $all);

        return $this->render('courses/receipts.html.twig', [
            'bankFallbackQuestion' => $bankFallback->question($this->getUser()),
            'index' => $index,
            'pending' => $pending,
            'reading' => $reading,
            'confirmed' => $confirmed,
            // Le compte et le total d'une periode valent pour toute la periode, meme a cheval sur deux pages.
            'periods' => $statistics->receiptPeriods($this->getUser(), $all),
            'followsSalary' => $statistics->followsSalary($this->getUser()),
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
    public function receiptsRecheck(Request $request, CourseReceiptRepository $receiptRepository, CourseReceiptAutoConfirmer $autoConfirmer): Response
    {
        if (!$this->isCsrfTokenValid('courses_receipts_recheck', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        // Les tickets a relire avant la verification: ceux d'entre eux qui sont confirmes apres sont le compte exact
        // (un ticket peut etre confirme par la tentative d'un autre, quand ils partagent une operation).
        $before = array_reverse($receiptRepository->findPendingReviewForUser($this->getUser()));
        $left = [];
        foreach ($before as $receipt) {
            if (!$receipt->isPendingReview()) {
                continue;
            }
            if ($autoConfirmer->recheck($this->getUser(), $receipt) === null) {
                // Confirme, archive ou en cours de lecture ailleurs: il n'est pas compte parmi ceux de cette
                // verification.
                $left[$receipt->getPublicId()] = true;
            }
        }
        $confirmed = count(array_filter($before, static fn (CourseReceipt $receipt): bool => $receipt->isConfirmed() && !isset($left[$receipt->getPublicId()])));
        // Seuls les tickets lus et non confirmes ont une raison a lire: ni ceux en cours de lecture, ni ceux en echec.
        $pending = count(array_filter($receiptRepository->findPendingReviewForUser($this->getUser()), static fn (CourseReceipt $receipt): bool => $receipt->isPendingReview()));
        $this->addFlash($confirmed > 0 ? 'success' : 'info', FrenchCount::format('%d ticket(s) confirmé(s) sans relecture ; %d {reste|restent} à relire, avec la raison sous chacun.', $confirmed, $pending));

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
    #[CourseReceiptWrite(keepsForm: true)]
    public function receiptReview(
        string $publicId,
        Request $request,
        CourseReceiptRepository $receiptRepository,
        CourseReceiptReviewService $reviewService,
        BankAccountRepository $accountRepository,
        BankChoiceProvider $bankChoices,
        CourseStoreRepository $storeRepository,
        CourseStoreManager $storeManager,
        CourseProductRepository $productRepository,
        CourseProductManager $productManager,
        CourseCategoryRepository $categoryRepository,
        BankEncryptionService $encryption,
        CourseAiReader $aiReader,
        CourseBankMatcher $bankMatcher,
        EntityManagerInterface $entityManager,
        CourseReceiptViewer $viewer,
        CourseReceiptPriceCheck $priceCheck,
        CourseReceiptLineView $lineView,
        CourseLineHinter $lineHinter,
        CourseBarcodeLookup $barcodeLookup,
        CourseArticles $articles,
        CourseAttachmentRepository $attachmentRepository,
        CourseAttachmentManager $attachmentManager,
        CourseBankDistribution $distribution,
        CourseBankFallback $bankFallback,
        CourseTypeSuccession $succession,
        CourseReceiptImportService $importService,
        CourseQueue $queue,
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
                    ? 'Ce ticket a été confirmé entre-temps : votre saisie n\'a pas été enregistrée. Vérifiez-le ci-dessous, et utilisez « Corriger ce ticket » si besoin.'
                    : 'Ce ticket n\'est plus confirmé : votre saisie n\'a pas été enregistrée. Relisez-le ci-dessous.');
            }

            return $this->redirectToRoute($receipt->isConfirmed() ? 'app_courses_receipt_show' : 'app_courses_receipt_review', ['publicId' => $receipt->getPublicId()]);
        }
        $submitted = $request->isMethod('POST');
        $unfiled = null;
        $unfiledRest = 0.0;
        $unfiledArchived = [];
        // Saisie refusee: chaque message, et le nom du champ ou la page revient (vide: aucun champ precis).
        $refusals = [];

        if ($submitted) {
            // Ecrire un ticket de plusieurs centaines de lignes depasse la duree ordinaire d'une page.
            CourseTimeLimit::allow(300);
            if (!$this->isCsrfTokenValid('courses_receipt_confirm_' . $publicId, (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException('Token CSRF invalide.');
            }

            // Une date absente, inexistante ou hors bornes n'est jamais remplacee en silence par une autre.
            $typedDate = trim($request->request->getString('purchaseDate'));
            $purchaseDate = CourseDates::purchase(CourseDates::day($typedDate));
            $busy = $request->attributes->get(CourseReceiptWrite::BUSY);
            if (is_string($busy)) {
                $refusals[] = ['message' => $busy, 'field' => ''];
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
                        \App\Service\Course\CourseNumbers::tryParse((string) $request->request->get('totalToPay', '')),
                        $request->request->all('bankSplit'),
                        $request->request->getString('bankCategory'),
                        $typedDate === ''
                            ? 'Indiquez la date d\'achat du ticket.'
                            : 'La date d\'achat du ticket n\'est pas valable : indiquez un jour qui existe, entre le 01/01/2000 et aujourd\'hui.',
                        ($typedTotal = trim($request->request->getString('totalToPay'))) === '' ? 'Indiquez le total à payer du ticket.' : 'Total à payer du ticket : ' . FrenchNumber::refusal($typedTotal),
                    );
                    $entityManager->flush();
                    $banked = $receipt->getBankedAmount();
                    $this->addFlash('success', $banked > 0
                        // « passés en Banque »: le paiement y est cree ou seulement rattache a une operation qui
                        // existait deja.
                        ? sprintf('Ticket %s : %s passés en Banque.', $editing ? 'corrigé' : 'confirmé', FrenchNumber::money($banked))
                        : sprintf('Ticket %s. Rien n\'est écrit dans la Banque : tout le paiement est hors Banque.', $editing ? 'corrigé' : 'confirmé'));
                    foreach ($reviewService->notices() as $notice) {
                        $this->addFlash('info', $notice);
                    }

                    return $this->redirectToRoute('app_courses_receipt_show', ['publicId' => $receipt->getPublicId()]);
                } catch (\InvalidArgumentException|\DomainException $exception) {
                    // Rien n'est enregistre: les saisies sont reaffichees telles quelles.
                    $entityManager->clear();
                    $receipt = $this->receiptOr404($publicId, $receiptRepository);
                    foreach ($exception instanceof CourseReceiptRefused && $exception->all !== null ? $exception->all : [$exception] as $one) {
                        $refusals[] = ['message' => $one->getMessage(), 'field' => CourseReceiptRefused::fieldOf($one)];
                        if ($one instanceof CourseBankCategoryMissing) {
                            [$unfiled, $unfiledRest, $unfiledArchived] = [$one->amount, $one->rest, $one->archived];
                        }
                    }
                }
            }
        }

        if ($submitted) {
            // Validation echouee: les valeurs saisies sont reaffichees (et non celles de la base), pour ne perdre
            // aucune correction en cours.
            $lineRows = $this->lineRowsFromSubmission((array) $request->request->all('lines'), $productRepository, $categoryRepository);
            foreach ($lineRows as $index => $row) {
                [$count, $quantity, $unit] = $row['product'] !== null ? self::keptOn($receipt, $row['product'], $row['rawLabel'], $encryption) : [null, null, null];
                $lineRows[$index] += ['unitCount' => $count, 'keptQuantity' => $quantity, 'keptUnit' => $unit];
            }
            $paymentRows = $this->paymentRowsFromSubmission((array) $request->request->all('payments'));
            $selectedPurchaseDate = (string) $request->request->get('purchaseDate', '');
            $selectedStorePublicId = (string) $request->request->get('store', '');
            $selectedNewStoreName = (string) $request->request->get('newStoreName', '');
            $totalToPay = (string) $request->request->get('totalToPay', '');
        } else {
            $lineRows = [];
            if (!$editing) {
                // Le dernier prix connu de tous les produits du ticket, lu en une fois pour les alertes de prix.
                $priceCheck->prime($this->getUser(), array_map(static fn (CourseReceiptLine $line): ?CourseProduct => $line->isProduct() ? $line->getProduct() : null, $receipt->getLines()->toArray()));
            }
            foreach ($receipt->getLines() as $index => $line) {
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
                    // Contenu propre a cet achat (facultatif): jamais pre-rempli d'une proposition, seulement de ce qui
                    // a ete saisi.
                    'contentQuantity' => $line->getContentQuantity(),
                    'contentUnit' => $line->getContentUnit(),
                    'keptQuantity' => $line->getKeptQuantity(),
                    'keptUnit' => $line->getKeptUnit(),
                    'unitCount' => $line->getUnitCount(),
                    'confidence' => $editing ? null : $line->getConfidence(),
                    'box' => null,
                    // Prix qui s'ecarte fort du dernier prix connu du produit (jamais a la correction d'un ticket
                    // confirme, deja dans le releve des prix).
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

        // L'article de chaque ligne: a quoi elle est rattachee, le suivi de prix qu'elle nourrit, pourquoi cet article
        // est preselectionne (a la premiere relecture seulement: a la correction d'un ticket confirme et apres un envoi
        // refuse, l'article vient de la saisie) et les meilleurs candidats a lister dans le choix.
        $lineRows = array_values($lineRows);
        // Un article archive n'est garde que par une ligne qui le portait deja (correction d'un ticket confirme); refuse
        // ailleurs, il reste dans la ligne tant qu'un autre n'est pas choisi, avec celui qui l'a repris a cote.
        $refusedFields = array_column($refusals, 'field');
        foreach ($lineRows as $index => $row) {
            if ($row['product'] === null || !$row['product']->isArchived()) {
                continue;
            }
            if (in_array("lines[$index][product]", $refusedFields, true)) {
                $lineRows[$index]['articleRefused'] = ['id' => $row['product']->getPublicId(), 'name' => $articles->label($row['product']), 'heir' => $succession->heir($this->getUser(), $row['product'])];
            } else {
                $lineRows[$index]['articleKept'] = $editing;
            }
        }
        $described = $lineView->describe($this->getUser(), $receipt->getStore(), $receipt->getStoreChainGuess(), array_map(static fn (array $row): array => ['label' => $row['rawLabel'], 'product' => $row['product'] !== null && (!$row['product']->isArchived() || ($row['articleKept'] ?? false)) ? $row['product'] : null] + $row, $lineRows), !$editing && !$submitted);
        foreach ($lineRows as $index => $row) {
            $heir = $row['articleRefused']['heir'] ?? null;
            if ($heir !== null && isset($described[$index])) {
                $described[$index]['candidates'] = [
                    $lineView->candidate($heir, sprintf('article gardé après la fusion avec « %s »', $row['articleRefused']['name'])),
                    ...array_filter($described[$index]['candidates'], static fn (array $candidate): bool => $candidate['id'] !== $heir->getPublicId()),
                ];
            }
        }
        // Candidats et propositions de toutes les lignes: ecrits une seule fois dans la page, lus par le choix de
        // l'article.
        $pickerData = [];
        foreach ($lineRows as $index => $row) {
            $lineRows[$index] += $described[$index] ?? ['article' => null, 'trust' => null, 'candidates' => [], 'hints' => []];
            if ($lineRows[$index]['candidates'] !== [] || $lineRows[$index]['hints'] !== []) {
                $pickerData[$index] = CourseReceiptLineView::pickerData($lineRows[$index]);
            }
        }

        // Le code-barres d'une ligne est deja sur un autre article: la question est posee des que la ligne est
        // rattachee a un article qui n'est pas celui-la. A l'ouverture d'un ticket deja confirme, ses lignes sont deja
        // rattachees: la question ne vient que si l'article d'une ligne est change.
        $holders = $barcodeLookup->holders($this->getUser(), array_map(static fn (array $row): string => (string) $row['barcode'], $lineRows));
        foreach ($lineRows as $index => $row) {
            $holder = $holders[(string) $row['barcode']] ?? null;
            $lineRows[$index]['barcodeHolder'] = $holder !== null ? ['id' => $holder->getPublicId(), 'name' => $articles->label($holder)] : null;
            $lineRows[$index]['barcodeAttached'] = $editing && !$submitted ? (string) $row['product']?->getPublicId() : null;
            $lineRows[$index]['barcodeAsk'] = $holder !== null && $holder !== $row['product'] && ($submitted || !$editing);
        }

        // Lignes qu'aucun article ne reconnait (ni article, ni candidat preselectionne) et pour lesquelles Claude n'a
        // encore rien repondu: le bouton « Demander à Claude » dit leur nombre, a la relecture comme a la correction
        // d'un ticket confirme. Jamais apres un envoi refuse (les corrections en cours seraient perdues au
        // rechargement).
        $unrecognised = [];
        if (!$submitted && $lineHinter->isConfigured()) {
            foreach ($lineRows as $row) {
                if ($row['kind'] === CourseReceiptLine::KIND_PRODUCT && $row['product'] === null && array_filter($row['candidates'], static fn (array $candidate): bool => $candidate['trust'] !== CourseLineProposal::TRUST_SUGGEST) === []) {
                    $unrecognised[] = (string) $row['rawLabel'];
                }
            }
        }

        // Les lignes sans article dont Claude n'a pas su identifier le libelle: la ligne dit depuis quel jour, et
        // propose de redemander ce seul libelle (« Redemander à Claude »).
        if (!$submitted && $lineHinter->isConfigured()) {
            $without = array_filter($lineRows, static fn (array $row): bool => $row['kind'] === CourseReceiptLine::KIND_PRODUCT && $row['product'] === null && trim((string) $row['rawLabel']) !== '');
            $unknown = $without !== [] ? $lineHinter->unknown($this->getUser(), $receipt, array_values(array_map(static fn (array $row): string => (string) $row['rawLabel'], $without))) : [];
            foreach ($unknown !== [] ? $without : [] as $index => $row) {
                $lineRows[$index]['unknownSince'] = $unknown[CourseLineHint::hash((string) $row['rawLabel'])] ?? null;
            }
        }

        // Affichage du ticket: nombre de pages a montrer, et position de chaque ligne sur l'image. (Apres un envoi
        // refuse, les positions reviennent avec le formulaire: seul le nombre de pages est repris.)
        $layout = $viewer->layoutOf($receipt);
        if (!$submitted) {
            foreach ($layout['boxes'] as $index => $box) {
                $lineRows[$index]['box'] = $box;
            }
        }

        // Les lignes restent dans l'ordre du ticket. Celles « à traiter » (pas d'article du catalogue, article, lecture
        // ou prix a verifier, saisie manquante) sont ouvertes; les autres sont repliees sur une rangee. Apres un envoi
        // refuse, chaque ligne revient comme elle etait (ouverte ou repliee), sauf s'il lui manque une saisie.
        foreach ($lineRows as $index => $row) {
            $reasons = CourseReceiptLineView::toHandle($row);
            $folded = $submitted ? ($row['open'] ?? '1') === '0' && array_intersect_key($reasons, array_flip(CourseReceiptLineView::BLOCKING)) === [] : $reasons === [];
            $lineRows[$index]['folded'] = $folded;
            $lineRows[$index]['todo'] = $folded ? [] : $reasons;
            $lineRows[$index]['paid'] = CourseReceiptLineView::paid($row);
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
            'reasonTexts' => CourseReceiptLineView::REASONS,
            'paymentRows' => $paymentRows,
            'paymentKinds' => CourseReceiptPayment::KIND_LABELS,
            // Repartitions retouchees dans la Banque: la page demande, a l'enregistrement, de les garder ou de les
            // refaire. Une operation choisie sur la page apporte la sienne (receiptBankCandidates()).
            'bankSplits' => $distribution->retouchedSplits($this->getUser(), $receipt),
            'bankSplitChoices' => $submitted ? RequestText::all($request->request->all('bankSplit')) : [],
            // Montant sans categorie de la Banque (envoi refuse): affiche avec un champ de choix. La categorie deja
            // enregistree sur le ticket est preselectionnee.
            'refusals' => $refusals,
            'unfiled' => $unfiled,
            'unfiledRest' => $unfiledRest,
            'unfiledArchived' => $unfiledArchived,
            'bankCategory' => $submitted ? $request->request->getString('bankCategory') : (string) $receipt->getFallbackBankCategory()?->getPublicId(),
            'bankCategories' => $bankFallback->choices($this->getUser()),
            'bankFallbackQuestion' => $bankFallback->question($this->getUser()),
            'totalToPay' => $totalToPay,
            'selectedPurchaseDate' => $selectedPurchaseDate,
            'selectedStorePublicId' => $selectedStorePublicId,
            'selectedNewStoreName' => $selectedNewStoreName,
            'accountChoices' => $bankChoices->accounts($this->getUser()),
            'detectedTotal' => $receipt->getDetectedTotal(),
            'aiConfigured' => $aiReader->isConfigured(),
            'claudeRequests' => $aiReader->isConfigured() ? $importService->claudeRequests($receipt) : 1,
            'claudeReading' => $aiReader->isConfigured() && $queue->isReadingWithClaude($receipt),
            // Claude relit l'image: sans le fichier du ticket, il n'y a rien a lui envoyer.
            'fileMissing' => ($file = $attachmentRepository->findActiveForReceipt($receipt)[0] ?? null) !== null && !$attachmentManager->isAvailable($file),
            'readingLabel' => $aiReader->modelLabel((string) $receipt->getReadingFormat()),
            'duplicates' => $editing ? [] : $this->possibleDuplicates($receipt, $receiptRepository, $bankMatcher),
            'stores' => $this->sortedStores($storeRepository),
            'storeManager' => $storeManager,
            'productManager' => $productManager,
            'pickerData' => $pickerData,
            'askableLines' => $unrecognised !== [] ? $lineHinter->unanswered($this->getUser(), $receipt, $unrecognised, $editing) : 0,
            'categories' => $categoryRepository->findActiveForUser($this->getUser()),
        ]);
    }

    /**
     * A la demande, depuis la relecture: Claude dit ce que sont les lignes qu'aucun article ne reconnait (type de
     * produit, marque, precision, contenu, famille). Ses reponses sont gardees et montrees a cote de chaque ligne: rien
     * n'est applique sans « Reprendre ». Une seule demande pour le ticket, comptee sur le budget du compte. Aussi
     * depuis la page qui corrige un ticket confirme, pour ses lignes restees sans article: seules des propositions sont
     * gardees, les lignes, les montants du ticket et la Banque ne changent pas. Jamais un ticket archive.
     */
    #[Route('/receipts/{publicId}/recognize-lines', name: 'receipt_recognize_lines', methods: ['POST'])]
    public function receiptRecognizeLines(string $publicId, Request $request, CourseReceiptRepository $receiptRepository, CourseLineHinter $lineHinter, CourseQueue $queue, EntityManagerInterface $entityManager): Response
    {
        $receipt = $this->receiptOr404($publicId, $receiptRepository);
        if (!$this->isCsrfTokenValid('courses_receipt_recognize_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $confirmed = $receipt->isConfirmed();
        if ($receipt->isArchived() || (!$confirmed && !$receipt->isPendingReview())) {
            $this->addFlash('warning', $receipt->isArchived() ? 'Ce ticket est archivé : rien n\'a été demandé à Claude.' : 'Ce ticket n\'est plus à relire : rien n\'a été demandé à Claude.');

            return $this->redirectToRoute('app_courses_receipts');
        }
        $what = $confirmed ? 'lignes sans article' : 'lignes non reconnues';
        $lock = $this->claudeLock($request, $queue, $entityManager, $receipt);
        if ($lock === null) {
            return $this->redirectToRoute($confirmed ? 'app_courses_receipt_edit' : 'app_courses_receipt_review', ['publicId' => $publicId]);
        }
        try {
            $summary = $lineHinter->ask($this->getUser(), $receipt, confirmed: $confirmed);
        } finally {
            $lock->release();
        }
        foreach ($lineHinter->errors() as $error) {
            $this->addFlash('warning', $error);
        }
        if ($lineHinter->errors() === []) {
            $this->addFlash($summary['identified'] > 0 ? 'success' : 'info', match (true) {
                $summary['lines'] === 0 && $lineHinter->isWithheld($receipt) => 'Aucune ligne envoyée à Claude : ce document, ou une partie, ne ressemble pas à un ticket de caisse.',
                $summary['lines'] === 0 && $lineHinter->heldBack($receipt) > 0 => 'Aucune ligne envoyée à Claude : les lignes sans article portent un nom ou un numéro personnel, ou ont déjà une proposition.',
                $summary['lines'] === 0 => 'Aucune ligne à demander : chaque ligne a déjà un article ou une proposition.',
                $summary['identified'] === 0 => sprintf('Claude n\'a su identifier aucune des %d %s. Elles ne lui seront pas redemandées.', $summary['lines'], $what),
                default => sprintf('Claude propose un type de produit pour %d des %d %s. Ses propositions sont écrites sous chaque ligne : rien n\'est appliqué sans « Reprendre ».', $summary['identified'], $summary['lines'], $what),
            });
        }

        return $this->redirectToRoute($confirmed ? 'app_courses_receipt_edit' : 'app_courses_receipt_review', ['publicId' => $receipt->getPublicId()]);
    }

    /**
     * « Redemander à Claude » sur une ligne dont il n'avait pas su identifier le libelle (relecture, ou correction d'un
     * ticket confirme): une demande pour ce seul libelle, comptee sur le budget; sa reponse remplace l'ancienne. Rien
     * n'est applique sans « Reprendre »; les lignes, les montants du ticket et la Banque ne changent pas.
     */
    #[Route('/receipts/{publicId}/recognize-line', name: 'receipt_recognize_line', methods: ['POST'])]
    public function receiptRecognizeLine(string $publicId, Request $request, CourseReceiptRepository $receiptRepository, CourseLineHinter $lineHinter, CourseQueue $queue, EntityManagerInterface $entityManager): Response
    {
        $receipt = $this->receiptOr404($publicId, $receiptRepository);
        if (!$this->isCsrfTokenValid('courses_receipt_reask_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $confirmed = $receipt->isConfirmed();
        if ($receipt->isArchived() || (!$confirmed && !$receipt->isPendingReview())) {
            $this->addFlash('warning', $receipt->isArchived() ? 'Ce ticket est archivé : rien n\'a été demandé à Claude.' : 'Ce ticket n\'est plus à relire : rien n\'a été demandé à Claude.');

            return $this->redirectToRoute('app_courses_receipts');
        }
        $label = trim((string) $request->request->get('label'));
        $lock = $this->claudeLock($request, $queue, $entityManager, $receipt);
        if ($lock === null) {
            return $this->redirectToRoute($confirmed ? 'app_courses_receipt_edit' : 'app_courses_receipt_review', ['publicId' => $publicId]);
        }
        try {
            $summary = $lineHinter->askAgain($this->getUser(), $receipt, $label);
        } finally {
            $lock->release();
        }
        foreach ($lineHinter->errors() as $error) {
            $this->addFlash('warning', $error);
        }
        if ($lineHinter->errors() === []) {
            $this->addFlash($summary['identified'] > 0 ? 'success' : 'info', $summary['identified'] > 0
                ? sprintf('Claude propose maintenant un type de produit pour « %s ». Sa proposition est écrite sous la ligne : rien n\'est appliqué sans « Reprendre ».', $label)
                : sprintf('Claude n\'a de nouveau pas reconnu « %s ».', $label));
        }

        return $this->redirectToRoute($confirmed ? 'app_courses_receipt_edit' : 'app_courses_receipt_review', ['publicId' => $receipt->getPublicId()]);
    }

    /**
     * Les articles du catalogue pour le choix d'un article (relecture d'un ticket, correction d'une ligne):
     * un seul jeu de donnees, charge par la page a la premiere ouverture du choix.
     */
    #[Route('/receipt-articles', name: 'receipt_articles', methods: ['GET'])]
    public function receiptArticles(Request $request, CourseArticlePicker $picker): Response
    {
        // Appel interne des ecrans de ticket: ouvert dans la barre d'adresse, il renverrait du JSON brut.
        if (!$request->isXmlHttpRequest()) {
            return $this->redirectToRoute('app_courses_receipts');
        }
        $response = $this->json($picker->data($this->getUser()));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * Les meilleurs candidats pour une ligne de ce ticket (son libelle, son code-barres), avec leur raison, et de quoi
     * decrire un nouvel article. Demandes par le choix de l'article quand la page ne les porte pas: ligne reconnue a
     * coup sur, ligne ajoutee a la main, ticket confirme.
     */
    #[Route('/receipts/{publicId}/line-candidates', name: 'receipt_line_candidates', methods: ['GET'])]
    public function receiptLineCandidates(string $publicId, Request $request, CourseReceiptRepository $receiptRepository, CourseReceiptLineView $lineView): Response
    {
        $receipt = $this->receiptOr404($publicId, $receiptRepository);
        if (!$request->isXmlHttpRequest()) {
            return $this->redirectToRoute('app_courses_receipt_show', ['publicId' => $receipt->getPublicId()]);
        }
        $label = mb_substr(trim((string) $request->query->get('label', '')), 0, 255);
        if ($label === '') {
            return $this->json(['c' => [], 'h' => []]);
        }
        $described = $lineView->describe($this->getUser(), $receipt->getStore(), $receipt->getStoreChainGuess(), [[
            'label' => $label,
            'kind' => CourseReceiptLine::KIND_PRODUCT,
            'product' => null,
            'barcode' => preg_replace('/\D/', '', (string) $request->query->get('barcode', '')) ?? '',
        ]], false);

        return $this->json(CourseReceiptLineView::pickerData($described[0]));
    }

    /**
     * Ce qu'une ligne devient avec cet article, ce prix et ce contenu: a quoi elle est rattachee, le suivi de
     * prix qu'elle nourrit, et si le prix correspond plutot a un autre contenu du meme produit (bouteille ou
     * pack). Appele par l'ecran de relecture a chaque changement d'article, de prix ou de contenu.
     */
    #[Route('/receipts/{publicId}/line-insight', name: 'receipt_line_insight', methods: ['GET'])]
    public function receiptLineInsight(string $publicId, Request $request, CourseReceiptRepository $receiptRepository, CourseProductRepository $productRepository, CourseLineInsight $insight, BankEncryptionService $encryption): Response
    {
        $receipt = $this->receiptOr404($publicId, $receiptRepository);
        if (!$request->isXmlHttpRequest()) {
            return $this->redirectToRoute('app_courses_receipt_show', ['publicId' => $receipt->getPublicId()]);
        }
        $product = $productRepository->findOneForUserByPublicId($this->getUser(), (string) $request->query->get('product', ''));
        if ($product === null) {
            return $this->json(['article' => null]);
        }
        $line = RequestText::all($request->query->all());
        $content = \App\Service\Course\CourseNumbers::tryParse((string) ($line['contentQuantity'] ?? ''));

        return $this->json(['article' => ['id' => $product->getPublicId()] + $insight->describe(
            $this->getUser(),
            $product,
            mb_substr((string) ($line['label'] ?? ''), 0, 255),
            in_array($line['unit'] ?? '', CourseProduct::UNITS, true) ? $line['unit'] : CourseProduct::UNIT_PIECE,
            CourseReceiptLineView::price($line),
            $content,
            $content !== null ? (string) ($line['contentUnit'] ?? '') : null,
            ...self::keptOn($receipt, $product, (string) ($line['label'] ?? ''), $encryption),
        )]);
    }

    /**
     * Ce que la ligne enregistree de cet article et de ce libelle garde d'une reunion de deux articles.
     *
     * @return array{0: ?float, 1: ?float, 2: ?string} nombre d'unites, puis poids ou volume et son unite
     */
    public static function keptOn(CourseReceipt $receipt, CourseProduct $product, string $label, BankEncryptionService $encryption): array
    {
        foreach ($receipt->getLines() as $line) {
            if ($line->getProduct() === $product && $encryption->decrypt($line->getEncryptedRawLabel()) === $label) {
                return [$line->getUnitCount(), $line->getKeptQuantity(), $line->getKeptUnit()];
            }
        }

        return [null, null, null];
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
        CourseBankMatcher $bankMatcher,
        BankEncryptionService $encryption,
        CourseReceiptPaymentRepository $paymentRepository,
        CourseStoreManager $storeManager,
        CourseBankDistribution $distribution,
        CourseStoreRepository $storeRepository,
        CourseCategoryRepository $categoryRepository,
        BankAnticipatedChargeReader $chargeReader,
    ): Response {
        $receipt = $this->receiptOr404($publicId, $receiptRepository);
        // Appel interne de l'ecran de relecture: ouvert dans la barre d'adresse, il renverrait du JSON brut.
        if (!$request->isXmlHttpRequest()) {
            return $this->redirectToRoute('app_courses_receipt_show', ['publicId' => $receipt->getPublicId()]);
        }
        $accountValue = (string) $request->query->get('account', '');
        $account = $accountValue !== '' ? $accountRepository->findOneForUserByPublicId($this->getUser(), $accountValue) : null;
        $date = CourseDates::day($request->query->getString('date'));
        $amount = FrenchNumber::parse($request->query->get('amount')) ?? 0.0;
        if (($account !== null && $account->isLoan()) || $date === null || $amount < 0.005) {
            return $this->json(['candidates' => [], 'near' => [], 'taken' => [], 'charge' => null]);
        }
        $name = static fn (CourseReceipt $other): string => sprintf(
            'ticket de %s du %s%s',
            FrenchNumber::money($other->getTotalAmount()),
            $other->getPurchaseDate()?->format('d/m/Y') ?? '?',
            $other->getStore() !== null ? ' (' . $storeManager->name($other->getStore()) . ')' : '',
        );

        $user = $this->getUser();
        $describe = static function (BankTransaction $transaction) use ($bankMatcher, $accountManager, $distribution, $user, $receipt): array {
            $account = $transaction->getAccount();
            // Repartition retouchee dans la Banque: la page demande, a l'enregistrement, de la garder ou de la refaire.
            $split = $distribution->retouchedSplit($user, $transaction, $receipt);

            return [
                'id' => $transaction->getPublicId(),
                'date' => $transaction->getDate()->format('d/m/Y'),
                'label' => $bankMatcher->label($transaction),
                'amount' => FrenchNumber::decimal($transaction->getAbsoluteAmount()),
                'account' => $account?->getPublicId(),
                'accountName' => $account !== null ? $accountManager->displayName($account) : '',
                'verified' => $transaction->isVerified(),
                'planned' => !$transaction->isReal(),
                'split' => $split !== null ? [
                    'own' => $split['own'],
                    'shared' => $split['shared'],
                    'leaving' => $split['leaving'],
                    'made' => $split['made'],
                    'parts' => array_map(static fn (array $part): array => ['name' => $part['category'] . ($part['label'] !== '' ? ' (« ' . $part['label'] . ' »)' : ''), 'amount' => FrenchNumber::decimal($part['amount'])], $split['parts']),
                ] : null,
            ];
        };

        $candidates = [];
        // "current": l'operation que ce paiement porte deja. Elle reste proposee meme si le montant a change.
        $keep = trim((string) $request->query->get('current', ''));
        foreach ($bankMatcher->candidates($this->getUser(), $account, $amount, $date, $receipt, $keep !== '' ? $keep : null) as $candidate) {
            // Part deja enregistree d'une operation plus grande: le paiement ne change pas, il n'y a pas d'ecart a
            // corriger.
            $part = null;
            foreach ($candidate['difference'] > 0.005 ? $receipt->getPayments() : [] as $payment) {
                if ($payment->getBankTransaction() === $candidate['transaction'] && abs($payment->getAmount() - $amount) < 0.005 && !$candidate['editable']) {
                    $part = FrenchNumber::decimal($amount);
                }
            }
            // Operation deja portee en partie par d'autres tickets: ce paiement en prend le reste.
            $with = $candidate['shared'] ? array_map(static fn ($payment): string => $name($payment->getReceipt()), $paymentRepository->findForTransaction($this->getUser(), $candidate['transaction'], $receipt)) : [];
            $candidates[] = $describe($candidate['transaction']) + [
                'proposed' => $candidate['proposed'],
                'current' => $candidate['current'],
                'sharedWith' => $with,
                'waiting' => false,
                'part' => $part,
                // Ecart entre l'operation et ce paiement (operation actuelle dont le montant ne suit plus).
                'difference' => $part === null && abs($candidate['difference']) >= 0.005 ? ($candidate['difference'] > 0 ? '+' : '-') . FrenchNumber::decimal(abs($candidate['difference'])) : null,
                'editable' => $candidate['editable'],
            ];
        }
        $proposed = static fn (array $list): array => array_filter($list, static fn (array $candidate): bool => $candidate['proposed'] || $candidate['current']);
        $taken = [];
        if ($proposed($candidates) === []) {
            // L'operation de ce montant existe mais un autre ticket la porte deja: doublon probable.
            foreach ($bankMatcher->takenBy($this->getUser(), $amount, $date, $receipt) as $entry) {
                foreach ($entry['receipts'] as $other) {
                    $taken[] = ['operation' => $describe($entry['transaction']), 'receipt' => $name($other), 'url' => $this->generateUrl('app_courses_receipt_show', ['publicId' => $other->getPublicId()])];
                }
            }
            // Seconde possibilite: une operation qui regle en une fois ce ticket et d'autres tickets a relire.
            foreach ($bankMatcher->sharedCandidates($this->getUser(), $amount, $date, $receipt, $bankMatcher->sharingPartners($this->getUser(), $receipt, $date)) as $option) {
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
            foreach ($bankMatcher->nearMisses($this->getUser(), $amount, $date, $receipt, $words) as $miss) {
                $near[] = $describe($miss['transaction']) + ['named' => $miss['named']];
            }
        }

        return $this->json(['candidates' => $candidates, 'near' => $near, 'taken' => $taken, 'charge' => $this->proposedCharge($request, $receipt, $date, $accountRepository, $storeRepository, $categoryRepository, $storeManager, $distribution, $chargeReader, $encryption)]);
    }

    /**
     * Charge anticipee proposee pour la depense qu'un paiement creerait sur ce compte: libelle proche d'abord (case
     * cochee d'avance), sinon meme categorie de la Banque que la plus grande part du ticket, comme a l'import d'un
     * releve.
     *
     * @return array{id: string, label: string, amount: string, from: string, to: string, checked: bool}|null
     */
    private function proposedCharge(Request $request, CourseReceipt $receipt, \DateTimeInterface $date, BankAccountRepository $accountRepository, CourseStoreRepository $storeRepository, CourseCategoryRepository $categoryRepository, CourseStoreManager $storeManager, CourseBankDistribution $distribution, BankAnticipatedChargeReader $chargeReader, BankEncryptionService $encryption): ?array
    {
        $user = $this->getUser();
        $account = $accountRepository->findOneForUserByPublicId($user, $request->query->getString('payingAccount'));
        if ($account === null || !$chargeReader->hasActive($user)) {
            return null;
        }
        $store = $storeRepository->findOneForUserByPublicId($user, $request->query->getString('store'));
        $name = $store !== null ? $storeManager->name($store) : trim($request->query->getString('newStore'));
        // Familles des lignes a l'ecran et ce qu'elles coutent, en centimes: « identifiant:centimes,… ».
        $lines = [];
        foreach (array_slice(explode(',', $request->query->getString('families')), 0, 200) as $part) {
            [$id, $cents] = array_pad(explode(':', $part, 2), 2, '0');
            $category = $id !== '' ? $categoryRepository->findOneForUserByPublicId($user, $id) : null;
            if ($category !== null) {
                $lines[] = ['category' => $category, 'paid' => (int) $cents / 100];
            }
        }
        $shares = $distribution->categoryTotals($lines, array_sum(array_column($lines, 'paid')));
        usort($shares, static fn (array $a, array $b): int => $b['cents'] <=> $a['cents']);

        $label = CourseReceiptOperationLabel::named($name !== '' ? $name : $encryption->decrypt($receipt->getEncryptedStoreNameGuess()), $date);
        $suggestions = $chargeReader->suggestions($user, $label, $shares[0]['category'] ?? null, $date, $account);
        $close = static fn (array $suggestion): bool => in_array(BankAnticipatedChargeReader::REASON_LABEL, $suggestion['reasons'], true);
        usort($suggestions, static fn (array $a, array $b): int => $close($b) <=> $close($a));
        $first = $suggestions[0] ?? null;

        return $first === null ? null : [
            'id' => $first['charge']->getPublicId(),
            'label' => $first['label'],
            'amount' => FrenchNumber::decimal($first['charge']->getAmount()),
            'from' => $first['period']['start']->format('d/m/Y'),
            'to' => $first['period']['end']->format('d/m/Y'),
            'checked' => $close($first),
        ];
    }

    /** Lit tout de suite un ticket reste en attente de lecture (lecture a part non lancee ou interrompue). */
    #[Route('/receipts/{publicId}/read-now', name: 'receipt_read_now', methods: ['POST'])]
    public function receiptReadNow(string $publicId, Request $request, CourseReceiptRepository $receiptRepository, CourseReceiptImportService $importService, EntityManagerInterface $entityManager, CourseQueue $queue): Response
    {
        if (!$this->isCsrfTokenValid('courses_receipt_read_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $receipt = $this->receiptOr404($publicId, $receiptRepository);
        if ($receipt->isArchived()) {
            $this->addFlash('warning', 'Ce ticket est archivé : il n\'est plus modifiable.');

            return $this->redirectToRoute('app_courses_receipts');
        }
        $this->freeSession($request);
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
                CourseTimeLimit::allow(300);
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
    public function receiptAiRead(string $publicId, Request $request, CourseReceiptRepository $receiptRepository, CourseReceiptImportService $importService, CourseAiReader $aiReader, EntityManagerInterface $entityManager, CourseQueue $queue, CourseAiBudget $budget): Response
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
        $lock = $this->claudeLock($request, $queue, $entityManager, $receipt);
        if ($lock === null) {
            return $this->redirectToRoute('app_courses_receipt_review', ['publicId' => $publicId]);
        }
        CourseTimeLimit::allow(360);
        try {
            // Un long ticket demande plusieurs lectures, trop longues pour une page: elles se font en arriere-plan.
            $requests = $importService->claudeRequests($receipt);
            if ($requests > 1 && $queue->available()) {
                if ($queue->isReadingWithClaude($receipt)) {
                    $this->addFlash('info', 'Claude lit déjà ce ticket : rien n\'a été envoyé en double.');

                    return $this->redirectToRoute('app_courses_receipt_review', ['publicId' => $publicId]);
                }
                $budget->assertOpen($this->getUser());
                $queue->readWithClaude($receipt);
                $this->addFlash('info', sprintf('Ce ticket est long : Claude le lit en %d demandes, en arrière-plan. Ses lignes seront remplacées à la fin.', $requests));

                return $this->redirectToRoute('app_courses_receipt_review', ['publicId' => $publicId]);
            }
            $importService->rereadWithAiFromAttachment($this->getUser(), $receipt);
            $entityManager->flush();
            $this->addFlash('success', sprintf('Ticket relu par %s : comparez les lignes au ticket avant de confirmer.', $aiReader->modelLabel((string) $receipt->getReadingFormat()) ?? 'Claude'));
        } catch (CourseAiException $exception) {
            // L'appel est compte meme s'il a echoue.
            $entityManager->flush();
            $this->addFlash('error', $exception->getMessage());
        } finally {
            $lock->release();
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
        CourseBankMatcher $bankMatcher,
        CourseReceiptLineRepository $lineRepository,
        CourseReceiptLineView $lineView,
        CourseBankDistribution $distribution,
        CourseAttachmentManager $attachmentManager,
        CourseReceiptPaymentRepository $paymentRepository,
        CourseArticles $articles,
    ): Response {
        $receipt = $this->receiptOr404($publicId, $receiptRepository);
        $lineRepository->loadProducts($receipt);

        $lineRows = [];
        foreach ($receipt->getLines() as $line) {
            $lineRows[] = [
                'publicId' => $line->getPublicId(),
                'kind' => $line->getKind(),
                'rawLabel' => $encryption->decrypt($line->getEncryptedRawLabel()),
                'product' => $line->getProduct(),
                'productName' => $line->getProduct() !== null ? $articles->label($line->getProduct()) : null,
                'barcode' => $line->getBarcode(),
                'categoryName' => $line->getCategory()?->getName(),
                'quantity' => $line->getQuantity(),
                'unit' => $line->getUnit(),
                'unitPrice' => $line->getUnitPrice(),
                'lineTotal' => $line->getLineTotal(),
                'discount' => $line->getDiscountAmount(),
                'paid' => $line->getPaidAmount(),
                // Contenu propre a cet achat, et ce qu'il donne: le prix au kilo, au litre ou a la piece de cette
                // ligne.
                'contentQuantity' => $line->getContentQuantity(),
                'contentUnit' => $line->getContentUnit(),
                // Gardes a la reunion de deux articles: le contenu et le nombre d'unites de la fiche reprise.
                'keptQuantity' => $line->getKeptQuantity(),
                'keptUnit' => $line->getKeptUnit(),
                'unitCount' => $line->getUnitCount(),
                'contentPrice' => self::contentPrice($line),
                // Unite proposee dans la liste quand rien n'est saisi: celle qui sert a la comparaison du type.
                'contentPrefer' => match ($line->getProduct()?->getGroup()?->getCompareUnit() ?? $line->getProduct()?->getCompareUnit()) {
                    CourseProduct::UNIT_L => CourseProduct::UNIT_ML,
                    CourseProductGroup::COMPARE_UNIT => CourseProduct::UNIT_PIECE,
                    default => CourseProduct::UNIT_G,
                },
            ];
        }

        // A quoi chaque ligne est rattachee (type, article) et le suivi de prix qu'elle nourrit. Les candidats d'une
        // ligne ne sont cherches qu'a l'ouverture de son choix (receiptLineCandidates): la page s'affiche sans
        // attendre.
        $described = $lineView->describe($this->getUser(), $receipt->getStore(), $receipt->getStoreChainGuess(), array_map(static fn (array $row): array => ['label' => (string) $row['rawLabel']] + $row, $lineRows), false, false);
        foreach ($lineRows as $index => $row) {
            $lineRows[$index] += $described[$index] ?? ['article' => null, 'trust' => null, 'candidates' => [], 'hints' => []];
        }

        // Ce que ce ticket porte de chaque operation: elle peut regler autre chose sans qu'aucun autre ticket ne la
        // porte.
        $carried = [];
        foreach ($receipt->getPayments() as $payment) {
            $id = $payment->getBankTransaction()?->getPublicId();
            $carried[$id ?? ''] = ($carried[$id ?? ''] ?? 0.0) + $payment->getAmount();
        }
        $paymentRows = [];
        foreach ($receipt->getPayments() as $payment) {
            $transaction = $payment->getBankTransaction();
            $paymentRows[] = [
                'kindLabel' => $payment->getKindLabel(),
                'amount' => $payment->getAmount(),
                'accountName' => $payment->getAccount() !== null ? $accountManager->displayName($payment->getAccount()) : null,
                'transaction' => $transaction,
                'transactionLabel' => $transaction !== null ? $bankMatcher->label($transaction) : null,
                'attachedExisting' => $payment->isAttachedExisting(),
                'shared' => $transaction !== null && $paymentRepository->findForTransaction($this->getUser(), $transaction, $receipt) !== [],
                'carried' => $carried[$transaction?->getPublicId() ?? ''],
                // Ce que tous les tickets rattaches a cette operation en paient.
                'receiptsTotal' => $transaction !== null ? $paymentRepository->carriedBy($this->getUser(), $transaction) : 0.0,
                // La repartition par categorie dans la Banque n'est pas (ou plus) celle du ticket.
                'difference' => $transaction !== null && !$transaction->isArchived() && $receipt->isConfirmed() && !$receipt->isArchived() ? $distribution->difference($this->getUser(), $transaction, $receipt) : null,
            ];
        }

        return $this->render('courses/receipt_show.html.twig', [
            'receipt' => $receipt,
            'lineRows' => $lineRows,
            'paymentRows' => $paymentRows,
            // Archiver ce ticket referait la repartition de ces operations, ou la remettrait comme avant lui:
            // retouchee, elle fait l'objet d'une question.
            'leavingSplits' => $receipt->isArchived() ? [] : array_values(array_filter($distribution->retouchedSplits($this->getUser(), $receipt), static fn (array $split): bool => $split['leaving'])),
            'attachments' => array_map(static fn (CourseAttachment $attachment): array => ['file' => $attachment, 'available' => $attachmentManager->isAvailable($attachment)], $attachmentRepository->findActiveForReceipt($receipt)),
            'storeManager' => $storeManager,
            'productManager' => $productManager,
        ]);
    }

    /**
     * Contenu propre a une ligne d'un ticket deja confirme (poids, volume ou nombre de pieces de cet achat),
     * sans rouvrir le ticket: ni l'article, ni les montants, ni la Banque ne changent.
     */
    #[Route('/receipts/{publicId}/lines/{linePublicId}/content', name: 'receipt_line_content', methods: ['POST'])]
    #[CourseReceiptWrite]
    public function receiptLineContent(
        string $publicId,
        string $linePublicId,
        Request $request,
        CourseReceiptRepository $receiptRepository,
        CourseReceiptLineRepository $lineRepository,
        CourseReceiptReviewService $reviewService,
        EntityManagerInterface $entityManager,
    ): Response {
        if (!$this->isCsrfTokenValid('courses_line_content_' . $linePublicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        $receipt = $this->receiptOr404($publicId, $receiptRepository);
        $line = $lineRepository->findOneForUserByPublicId($this->getUser(), $linePublicId);
        if ($line === null || $line->getReceipt() !== $receipt) {
            throw $this->createNotFoundException();
        }
        $typed = trim((string) $request->request->get('contentQuantity', ''));
        $quantity = $typed !== '' ? \App\Service\Course\CourseNumbers::tryParse($typed) : null;
        try {
            if ($typed !== '' && $quantity === null) {
                throw new \DomainException(FrenchNumber::refusal($typed) . ' Le contenu de la ligne n\'a pas été changé.');
            }
            $reviewService->setLineContent($this->getUser(), $line, $quantity, (string) $request->request->get('contentUnit', ''));
            $entityManager->flush();
            $this->addFlash('success', $quantity !== null
                ? 'Le contenu de cette ligne est enregistré : il sert au prix à l\'unité de cet achat seulement. L\'article, les montants et la Banque ne changent pas.'
                : 'Le contenu noté sur cette ligne est retiré : le prix de cet achat se calcule de nouveau avec le contenu et le nombre d\'unités du libellé, sinon de l\'article.');
        } catch (\DomainException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_courses_receipt_show', ['publicId' => $receipt->getPublicId()]);
    }

    /**
     * Ce que donne le contenu saisi sur une ligne, sinon celui garde: « 12,90 € / kg », « 0,25 € / pièce »; null sans
     * l'un ni l'autre.
     */
    private static function contentPrice(CourseReceiptLine $line): ?string
    {
        [$quantity, $unit] = $line->getContentQuantity() !== null ? [$line->getContentQuantity(), $line->getContentUnit()] : [$line->getKeptQuantity(), $line->getKeptUnit()];
        // Le prix d'un exemplaire, deduit du total de la ligne quand le ticket ne le donne pas.
        $price = CoursePriceObservationWriter::ticketPrice($line->getQuantity(), $line->getUnitPrice(), $line->getLineTotal(), $line->getDiscountAmount())['unitPrice'] ?? null;
        if ($quantity === null || $unit === null || $price === null || $price <= 0 || $line->getUnit() !== CourseProduct::UNIT_PIECE) {
            return null;
        }
        if ($unit === CourseProduct::UNIT_PIECE) {
            return \App\Service\Course\CourseUnits::price($price / $quantity, \App\Service\Course\CourseUnits::PIECE_LABEL);
        }
        $reference = \App\Service\Course\CourseUnits::reference($price, CourseProduct::UNIT_PIECE, ['quantity' => $quantity, 'unit' => $unit]);

        return $reference !== null ? \App\Service\Course\CourseUnits::price($reference['price'], \App\Service\Course\CourseUnits::label($reference['unit'])) : null;
    }

    #[Route('/receipts/{publicId}/lines/{linePublicId}/product', name: 'receipt_line_reassign_product', methods: ['POST'])]
    #[CourseReceiptWrite]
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
        $productPublicId = trim((string) $request->request->get('product', ''));
        $product = $productPublicId !== '' ? $productRepository->findOneForUserByPublicId($this->getUser(), $productPublicId) : null;
        // Sans article choisi, c'est un nouvel article que le choix de l'article a demande (« Créer cet article »).
        $creating = $productPublicId === '' && (string) $request->request->get('newCreate', '') === '1';

        if ($line === null || $line->getReceipt() !== $receipt || ($product === null && !$creating)) {
            throw $this->createNotFoundException();
        }

        try {
            if ($product !== null) {
                $reviewService->reassignLineProduct($this->getUser(), $line, $product);
                $entityManager->flush();
                $this->addFlash('success', 'L\'article de cette ligne a été corrigé.');
            } else {
                $fields = [];
                foreach (self::NEW_ARTICLE_FIELDS as $field) {
                    $fields[$field] = mb_substr(trim((string) $request->request->get($field, '')), 0, 160);
                }
                $reviewService->reassignLineToNewArticle($this->getUser(), $line, $fields);
                $entityManager->flush();
                $this->addFlash('success', 'Un nouvel article a été créé pour cette ligne ; vous pouvez le compléter sur sa fiche.');
            }
        } catch (\DomainException|\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_courses_receipt_show', ['publicId' => $publicId]);
    }

    /** La repartition gardee dans la Banque est refaite d'apres les tickets de l'operation, a la demande. */
    #[Route('/receipts/{publicId}/redo-split', name: 'receipt_redo_split', methods: ['POST'])]
    #[CourseReceiptWrite]
    public function receiptRedoSplit(string $publicId, Request $request, CourseReceiptRepository $receiptRepository, CourseReceiptReviewService $reviewService, EntityManagerInterface $entityManager): Response
    {
        $receipt = $this->receiptOr404($publicId, $receiptRepository);
        if (!$this->isCsrfTokenValid('courses_receipt_redo_split_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
        try {
            $reviewService->redoSplit($this->getUser(), $receipt, (string) $request->request->get('operation'));
            $entityManager->flush();
            $this->addFlash('success', 'La répartition par catégorie de l\'opération a été refaite dans la Banque.');
        } catch (\InvalidArgumentException|\DomainException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_courses_receipt_show', ['publicId' => $receipt->getPublicId()]);
    }

    #[Route('/receipts/{publicId}/archive', name: 'receipt_archive', methods: ['POST'])]
    #[CourseReceiptWrite]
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
        try {
            $reviewService->archive($this->getUser(), $receipt, $request->request->all('bankSplit'));
        } catch (CourseBankCategoryMissing $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('app_courses_receipt_show', ['publicId' => $publicId]);
        }
        $entityManager->flush();
        $this->addFlash('warning', 'Le ticket a été archivé.');
        foreach ($reviewService->notices() as $notice) {
            $this->addFlash('info', $notice);
        }

        return $this->redirectToRoute('app_courses_receipts');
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
            $productPublicId = trim(RequestText::of($row['product'] ?? null));
            $categoryPublicId = trim(RequestText::of($row['category'] ?? null));
            $rows[] = [
                'rawLabel' => RequestText::of($row['rawLabel'] ?? null),
                'kind' => RequestText::of($row['kind'] ?? null, CourseReceiptLine::KIND_PRODUCT),
                'product' => $productPublicId !== '' ? $productRepository->findOneForUserByPublicId($this->getUser(), $productPublicId) : null,
                'newProductName' => RequestText::of($row['newProductName'] ?? null),
                // Ce que le choix de l'article a dit du nouvel article (type, marque, precision, contenu).
                'newArticle' => array_map(static fn (string $field): string => mb_substr(trim(RequestText::of($row[$field] ?? null)), 0, 160), array_combine(self::NEW_ARTICLE_FIELDS, self::NEW_ARTICLE_FIELDS)),
                'category' => $categoryPublicId !== '' ? $categoryRepository->findOneForUserByPublicId($this->getUser(), $categoryPublicId) : null,
                'quantity' => RequestText::of($row['quantity'] ?? null),
                'unit' => RequestText::of($row['unit'] ?? null, CourseProduct::UNIT_PIECE),
                'unitPrice' => RequestText::of($row['unitPrice'] ?? null),
                'lineTotal' => RequestText::of($row['lineTotal'] ?? null),
                'discount' => RequestText::of($row['discount'] ?? null),
                'barcode' => RequestText::of($row['barcode'] ?? null),
                'barcodeChoice' => in_array($row['barcodeChoice'] ?? null, [CourseReceiptReviewService::BARCODE_MOVE, CourseReceiptReviewService::BARCODE_KEEP], true) ? $row['barcodeChoice'] : '',
                'contentQuantity' => RequestText::of($row['contentQuantity'] ?? null),
                'contentUnit' => RequestText::of($row['contentUnit'] ?? null),
                // La ligne etait ouverte (« 1 ») ou repliee (« 0 ») quand le formulaire est parti.
                'open' => RequestText::of($row['open'] ?? null, '1'),
                'confidence' => null,
                // Position de la ligne sur l'image, renvoyee telle quelle par le formulaire (« page:x,y,w,h »).
                'box' => preg_match('/^\d{1,3}:[0-9.]{1,8}(,[0-9.]{1,8}){3}$/', RequestText::of($row['box'] ?? null)) === 1 ? (string) $row['box'] : null,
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
                'kind' => RequestText::of($row['kind'] ?? null, CourseParsedPayment::KIND_CARD),
                'amount' => RequestText::of($row['amount'] ?? null),
                'account' => RequestText::of($row['account'] ?? null),
                'operation' => RequestText::of($row['operation'] ?? null),
                // Case « Rattacher à la charge anticipée »: l'identifiant de la charge, ou « none » quand elle est
                // decochee.
                'charge' => RequestText::of($row['charge'] ?? null) ?: 'none',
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
                    // Un paiement qui a perdu son operation n'en designe aucune: l'ecran cherche celle qui convient, et
                    // une creation n'est jamais presentee comme choisie.
                    'operation' => $payment->getBankTransaction()?->getPublicId() ?? '',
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

    /** @return array<string, mixed>|null alerte de prix d'une ligne de produit, ou null */
    private function priceAlert(CourseReceiptPriceCheck $priceCheck, CourseReceiptLine $line, string $label): ?array
    {
        $price = $line->getProduct() !== null && $line->isProduct()
            ? CoursePriceObservationWriter::ticketPrice($line->getQuantity(), $line->getUnitPrice(), $line->getLineTotal(), $line->getDiscountAmount())
            : null;
        if ($price === null) {
            return null;
        }
        $result = $priceCheck->check($this->getUser(), $line->getProduct(), (float) $price['unitPrice'], (string) $line->getUnit(), $label, CourseReceiptPriceCheck::own($line->getContentQuantity(), $line->getContentUnit(), $line->getUnitCount(), $line->getKeptQuantity(), $line->getKeptUnit()));

        return $result['alert'] ? $result : null;
    }

    /**
     * Une seule demande payante a la fois pour un ticket: le verrou de sa lecture (CourseQueue), ou null avec un
     * message quand il est deja pris (double clic, autre onglet, autre appareil). La session est rendue d'abord: sans
     * cela la seconde demande attendrait la fin de la premiere, puis partirait a son tour. Le ticket est relu sous le
     * verrou: rien n'est demande si son etat a change depuis son chargement.
     */
    private function claudeLock(Request $request, CourseQueue $queue, EntityManagerInterface $entityManager, CourseReceipt $receipt): ?LockInterface
    {
        $this->freeSession($request);
        $lock = $queue->receiptLock($receipt->getPublicId());
        if ($lock->acquire()) {
            $state = [$receipt->getStatus(), $receipt->isArchived()];
            $entityManager->refresh($receipt);
            if ($state === [$receipt->getStatus(), $receipt->isArchived()]) {
                return $lock;
            }
            $lock->release();
            $this->addFlash('warning', 'Ce ticket vient d\'être confirmé, archivé ou relu ailleurs : rien n\'a été demandé à Claude.');

            return null;
        }
        $this->addFlash('info', 'Une demande à Claude ou une lecture est déjà en cours pour ce ticket : rien n\'a été envoyé en double. Rechargez la page dans un instant.');

        return null;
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
    private function possibleDuplicates(CourseReceipt $receipt, CourseReceiptRepository $receiptRepository, CourseBankMatcher $bankMatcher): array
    {
        $found = [];
        foreach ($receiptRepository->findPossibleDuplicates($this->getUser(), $receipt) as $other) {
            $found[$other->getPublicId()] = $other;
        }
        $date = $receipt->getPurchaseDate();
        $amount = $bankMatcher->bankAmount($receipt);
        if ($date !== null && $amount >= 0.005 && $receipt->isPendingReview()) {
            foreach ($bankMatcher->takenBy($this->getUser(), $amount, $date, $receipt) as $entry) {
                foreach ($entry['receipts'] as $other) {
                    $found[$other->getPublicId()] = $other;
                }
            }
        }

        return array_values($found);
    }

    private function profileChoices(CourseImportProfileRepository $profileRepository): array
    {
        $choices = [];
        foreach ($profileRepository->findAllForUser($this->getUser()) as $profile) {
            $label = $profile->getName();
            for ($suffix = 2; isset($choices[$label]); ++$suffix) {
                $label = $profile->getName() . ' (' . $suffix . ')';
            }
            $choices[$label] = $profile;
        }

        return $choices;
    }
}
