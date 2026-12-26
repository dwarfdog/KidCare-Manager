<?php

namespace App\Controller\Bank;

use App\Entity\BankAccount;
use App\Entity\BankAnticipatedCharge;
use App\Entity\BankTransaction;
use App\Entity\BankTransactionSplit;
use App\Entity\User;
use App\Form\BankAttachmentType;
use App\Form\BankTransactionType;
use App\Form\BankTransferType;
use App\Model\BankTransactionListCriteria;
use App\Repository\BankAttachmentRepository;
use App\Repository\BankAuditLogRepository;
use App\Repository\BankCategoryRepository;
use App\Repository\BankTransactionRepository;
use App\Repository\BankTransactionSplitRepository;
use App\Service\BankAccountManager;
use App\Service\BankAnticipatedChargeManager;
use App\Service\BankAnticipatedChargeReader;
use App\Service\BankAttachmentManager;
use App\Service\BankChoiceProvider;
use App\Service\BankEntryAssistant;
use App\Service\BankIncomeOccurrenceMatcher;
use App\Service\BankLoanCalculator;
use App\Service\BankOperationsWrite;
use App\Service\BankReferenceCategories;
use App\Service\BankRequestResolver;
use App\Service\BankTransactionFinder;
use App\Service\BankTransactionListRequest;
use App\Service\BankTransactionManager;
use App\Service\BankTransactionSplitManager;
use App\Service\BankTransferManager;
use App\Service\FrenchCount;
use App\Service\RequestText;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/bank', name: 'app_bank_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class TransactionController extends AbstractController
{
    use BankControllerTrait;

    private const RANGES = ['month' => 'Ce mois', 'last' => 'Mois dernier', '3m' => '3 mois', 'all' => 'Tout'];
    private const HISTORY_ACTIONS = [
        'bank.transaction.create' => 'Création',
        'bank.transaction.update' => 'Modification',
        'bank.transaction.verify' => 'Vérification',
        'bank.transaction.unverify' => 'Vérification retirée',
        'bank.transaction.archive' => 'Archivage',
        'bank.transaction.realize_due' => 'Passage automatique de « prévue » à « réelle »',
        'bank.recurring.generate_transaction' => 'Création par la récurrence',
        'bank.loan.generate_installment' => 'Création par l\'échéancier du prêt',
        'bank.loan.generate_echeance' => 'Création par l\'échéancier du prêt',
        'bank.transaction.convert_to_transfer' => 'Transformation en virement interne',
        'bank.anticipated.reserve' => 'Réservation de la charge anticipée',
        'bank.anticipated.attach' => 'Rattachement à une charge anticipée',
        'bank.anticipated.detach' => 'Détachement de la charge anticipée',
    ];

    public function __construct(
        private readonly BankRequestResolver $resolver,
        private readonly BankChoiceProvider $choices,
        private readonly BankTransactionManager $transactionManager,
        private readonly BankTransferManager $transferManager,
        private readonly BankAccountManager $accountManager,
        private readonly BankCategoryRepository $categoryRepository,
        private readonly BankTransactionRepository $transactionRepository,
        private readonly BankEntryAssistant $assistant,
        private readonly EntityManagerInterface $entityManager,
        private readonly BankAnticipatedChargeManager $anticipatedManager,
        private readonly BankAnticipatedChargeReader $anticipatedReader,
        private readonly BankIncomeOccurrenceMatcher $occurrenceMatcher,
        private readonly BankReferenceCategories $referenceCategories,
    ) {
    }

    #[Route('/transactions', name: 'transactions', methods: ['GET'])]
    public function transactions(Request $request, BankTransactionFinder $finder, BankTransactionListRequest $listRequest): Response
    {
        $user = $this->currentUser();
        // Sans choix explicite: les operations realisees, de la plus recente a la plus ancienne.
        $view = (string) $request->query->get('list_status', BankTransactionListCriteria::STATUS_REAL);
        if (!in_array($view, [BankTransactionListCriteria::STATUS_REAL, BankTransactionListCriteria::STATUS_PLANNED, 'all'], true)) {
            $view = BankTransactionListCriteria::STATUS_REAL;
        }
        $request->query->set('list_status', $view === 'all' ? '' : $view);

        // Periode: le mois en cours par defaut. Des dates saisies, une recherche ou la liste des
        // operations prevues (toutes a venir) l'emportent sur les raccourcis.
        $today = new \DateTimeImmutable('today');
        $hasDates = $request->query->get('list_from', '') !== '' || $request->query->get('list_to', '') !== '';
        $range = (string) $request->query->get('range', '');
        if ($hasDates) {
            $range = 'custom';
        } elseif (!isset(self::RANGES[$range])) {
            $range = $view === BankTransactionListCriteria::STATUS_REAL && trim((string) $request->query->get('list_q', '')) === '' ? 'month' : 'all';
        }
        $bounds = match ($range) {
            'month' => [$today->modify('first day of this month'), $today->modify('last day of this month')],
            'last' => [$today->modify('first day of previous month'), $today->modify('last day of previous month')],
            '3m' => [$today->modify('first day of this month')->modify('-2 months'), $today->modify('last day of this month')],
            default => null,
        };
        if ($bounds !== null) {
            $request->query->set('list_from', $bounds[0]->format('Y-m-d'));
            $request->query->set('list_to', $bounds[1]->format('Y-m-d'));
        }

        $criteria = $listRequest->criteria($user, $request, 'list', $view === BankTransactionListCriteria::STATUS_PLANNED ? 'asc' : 'desc', 50);
        $result = $finder->find($user, $criteria);
        $page = $result['page'];
        $criteria = $criteria->withPage($page->page);
        $query = $criteria->toQuery('list', false) + ['list_status' => $view];
        if ($range !== 'custom') {
            // Un raccourci se retient par son nom: "ce mois" reste "ce mois" le mois suivant.
            unset($query['list_from'], $query['list_to']);
            $query['range'] = $range;
        }

        return $this->render('bank/transactions.html.twig', [
            'page' => $page,
            'criteria' => $criteria,
            'view' => $view,
            'range' => $range,
            'ranges' => self::RANGES,
            'query' => $query,
            'totals' => $result['totals'],
            'accounts' => $this->choices->accounts($user),
            'categoryGroups' => $this->choices->groupedCategories($user),
            'memberTokens' => $this->choices->memberTokens($user),
            'transactionTypes' => BankTransactionListRequest::TYPES,
            'transactionManager' => $this->transactionManager,
            'accountManager' => $this->accountManager,
            'transferQuestion' => $this->referenceCategories->question($user, BankReferenceCategories::TRANSFER),
            'entryForm' => $this->entryForm($user, $this->entryDefaults($user, $request))->createView(),
            'suggestions' => $this->assistant->suggestions($user),
            'incomeOccurrences' => $this->occurrenceMatcher->formCandidates($user, new \DateTimeImmutable('today')),
        ]);
    }

    #[Route('/transactions/new', name: 'transaction_new', methods: ['GET', 'POST'])]
    #[BankOperationsWrite]
    public function transactionNew(Request $request): Response
    {
        $user = $this->currentUser();
        $form = $this->entryForm($user, $this->entryDefaults($user, $request));
        $form->handleRequest($request);
        $back = (string) $request->query->get('back', '');

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();

            try {
                if (($data['type'] ?? null) === BankTransactionManager::TYPE_INTERNAL_TRANSFER) {
                    [$created] = $this->transferManager->create(
                        $user,
                        $data['account'],
                        $data['targetAccount'],
                        (float) $data['amount'],
                        $data['date'],
                        $data['label'],
                        $this->referenceCategories->retain($user, BankReferenceCategories::TRANSFER),
                        (string) ($data['status'] ?? BankTransaction::STATUS_REAL),
                    );
                } elseif (($occurrence = $this->occurrenceToReplace($user, $request, $data)) !== null) {
                    // Case de remplacement de l'occurrence: l'occurrence du revenu recurrent prend la
                    // date, le montant et le statut saisis, au lieu d'une seconde operation.
                    $created = $this->transactionManager->replaceOccurrence($user, $occurrence, $data['account'], $data['date'], (float) $data['amount'], (string) ($data['status'] ?? BankTransaction::STATUS_REAL));
                    $replaced = $created;
                } else {
                    $charge = $this->chosenCharge($user, $data, null);
                    unset($data['anticipatedCharge']);
                    $created = $this->transactionManager->save($user, new BankTransaction(), $this->withMember($user, $data, true));
                    $this->entityManager->flush();
                    if ($charge !== null) {
                        $this->anticipatedManager->link($user, $created, $charge);
                    }
                }
                $this->entityManager->flush();
                $this->addFlash('success', match (true) {
                    isset($replaced) => sprintf('Occurrence « %s » mise à jour : elle prend la date et le montant saisis%s.', $this->transactionManager->label($replaced), $replaced->isReal() ? '' : ' et reste prévue'),
                    isset($charge) => sprintf('Opération créée et rattachée à la charge anticipée « %s ».', $this->anticipatedReader->label($charge)),
                    default => 'Opération créée.',
                });

                // "Enregistrer et saisir une autre": le compte et la date sont gardes pour la suivante.
                if ($request->request->has('again')) {
                    return $this->redirectToRoute('app_bank_transaction_new', array_filter([
                        'account' => $created->getAccount()->getPublicId(),
                        'date' => $created->getDate()->format('Y-m-d'),
                        'back' => $back,
                    ]));
                }
                if ($back === 'transactions') {
                    return $this->redirectToRoute('app_bank_transactions');
                }

                return $this->redirectToRoute('app_bank_account_show', [
                    'publicId' => $created->getAccount()->getPublicId(),
                    'focus' => $created->getPublicId(),
                ]);
            } catch (\InvalidArgumentException $exception) {
                $form->addError(new FormError($exception->getMessage()));
            }
        }

        return $this->render('bank/transaction_form.html.twig', [
            'title' => 'Nouvelle opération',
            'accountPreset' => RequestText::of($request->query->all()['account'] ?? null) !== '' || RequestText::of($request->query->all()['from'] ?? null) !== '',
            'transferQuestion' => $this->referenceCategories->question($user, BankReferenceCategories::TRANSFER),
            'form' => $form,
            'back' => $back,
            'suggestions' => $this->assistant->suggestions($user),
            'incomeOccurrences' => $this->occurrenceMatcher->formCandidates($user, new \DateTimeImmutable('today')),
        ]);
    }

    /**
     * Occurrence de revenu recurrent que la saisie remplace (case cochee), ou null. Seulement pour une entree.
     *
     * @param array<string, mixed> $data
     */
    private function occurrenceToReplace(User $user, Request $request, array $data): ?BankTransaction
    {
        $publicId = (string) $request->request->get('replace_occurrence', '');
        if ($publicId === '' || ($data['type'] ?? null) !== BankTransaction::TYPE_INCOME) {
            return null;
        }
        $occurrence = $this->transactionRepository->findOneForUserByPublicId($user, $publicId);
        if ($occurrence === null) {
            throw new \InvalidArgumentException('L\'occurrence à remplacer est introuvable : décochez la case pour créer une opération séparée.');
        }

        return $occurrence;
    }

    #[Route('/transactions/{publicId}/edit', name: 'transaction_edit', requirements: ['publicId' => '[0-9A-Z]{26}'], methods: ['GET', 'POST'])]
    #[BankOperationsWrite]
    public function transactionEdit(string $publicId, Request $request, BankAttachmentRepository $attachmentRepository, BankAttachmentManager $attachmentManager, BankTransactionSplitRepository $splitRepository, BankAuditLogRepository $auditLogs): Response
    {
        $user = $this->currentUser();
        $transaction = $this->resolver->transaction($user, $publicId);
        $mirror = $transaction->getMirrorTransaction();
        $isInternalTransfer = $transaction->isTransfer() && $mirror !== null;
        $sourceAccount = $transaction->getType() === BankTransaction::TYPE_TRANSFER_IN && $mirror !== null ? $mirror->getAccount() : $transaction->getAccount();
        $targetAccount = $transaction->getType() === BankTransaction::TYPE_TRANSFER_OUT && $mirror !== null ? $mirror->getAccount() : ($isInternalTransfer ? $transaction->getAccount() : null);

        $form = $this->createForm(BankTransactionType::class, [
            'account' => $sourceAccount,
            'targetAccount' => $targetAccount,
            'category' => $transaction->getCategory(),
            'type' => $isInternalTransfer ? BankTransactionManager::TYPE_INTERNAL_TRANSFER : ($transaction->getAmount() >= 0 ? BankTransaction::TYPE_INCOME : BankTransaction::TYPE_EXPENSE),
            'date' => $transaction->getDate(),
            'label' => $this->transactionManager->label($transaction),
            'amount' => $transaction->getAbsoluteAmount(),
            'status' => $transaction->getStatus(),
            'nature' => $transaction->getNature(),
            'memberToken' => $transaction->getMember()?->getPublicId() ?? BankChoiceProvider::HOUSEHOLD,
            'isExceptional' => $transaction->isExceptional(),
            'anticipatedCharge' => $transaction->getAnticipatedCharge(),
        ], [
            'account_choices' => $this->choices->accounts($user, $sourceAccount),
            'category_choices' => $this->choices->categories($user, null, $transaction->getCategory()),
            'keeps_initial_category' => true,
            'member_choices' => $this->choices->memberTokens($user),
            'allow_internal_transfer' => $isInternalTransfer,
            // La reservation d'une charge anticipee est cette charge: pas de choix a faire.
            'anticipated_choices' => $isInternalTransfer || $transaction->isAnticipatedReservation() || $transaction->getRecurringRule() !== null || $transaction->getLoanAccount() !== null
                ? []
                : $this->choices->anticipatedCharges($user, $transaction->getAnticipatedCharge()),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();

            try {
                if (($data['type'] ?? null) === BankTransactionManager::TYPE_INTERNAL_TRANSFER) {
                    $this->transferManager->updatePair(
                        $user,
                        $transaction,
                        $data['account'],
                        $data['targetAccount'],
                        (float) $data['amount'],
                        $data['date'],
                        $data['label'],
                        $this->referenceCategories->retain($user, BankReferenceCategories::TRANSFER),
                        (string) ($data['status'] ?? BankTransaction::STATUS_REAL),
                    );
                } else {
                    if ($transaction->isAnticipatedReservation()) {
                        // La reservation reste celle de sa charge: verifiee avant d'enregistrer (type, compte, date),
                        // pour ne rien ecrire si le rattachement doit etre refuse.
                        $charge = $transaction->getAnticipatedCharge();
                        if ($charge !== null) {
                            $date = $data['date'] instanceof \DateTimeInterface ? $data['date'] : $transaction->getDate();
                            $this->anticipatedManager->validate($user, $charge, $date, $data['account'] ?? null, ($data['type'] ?? null) === BankTransaction::TYPE_EXPENSE, $transaction);
                        }
                    } else {
                        $charge = $this->chosenCharge($user, $data, $transaction);
                    }
                    unset($data['anticipatedCharge']);
                    $this->transactionManager->save($user, $transaction, $this->withMember($user, $data, false));
                    $this->entityManager->flush();
                    $this->anticipatedManager->link($user, $transaction, $charge);
                }
                $this->entityManager->flush();
                $this->addFlash('success', 'Opération modifiée.');

                return $this->redirectToRoute('app_bank_account_show', [
                    'publicId' => $transaction->getAccount()->getPublicId(),
                    'focus' => $transaction->getPublicId(),
                ]);
            } catch (\InvalidArgumentException $exception) {
                $form->addError(new FormError($exception->getMessage()));
                $this->entityManager->refresh($transaction);
            }
        }

        $history = [];
        foreach ($auditLogs->findBy(['entityType' => 'bank_transaction', 'entityPublicId' => $transaction->getPublicId()], ['createdAt' => 'ASC', 'id' => 'ASC']) as $log) {
            $history[] = ['date' => $log->getCreatedAt(), 'label' => self::HISTORY_ACTIONS[$log->getAction()] ?? $log->getAction()];
        }

        // Echeance de capital d'un pret, prevue ou reelle pas encore verifiee: elle peut etre reportee en fin de pret.
        $loanPostpone = null;
        $loan = $transaction->getLoanAccount();
        if ($loan !== null && !$loan->isArchived() && !$transaction->isArchived() && !$transaction->isVerified()) {
            $slot = $transaction->getOccurrenceDate() ?? \DateTimeImmutable::createFromInterface($transaction->getDate())->setTime(0, 0);
            $first = BankLoanCalculator::firstCapitalDate($loan);
            if ($first === null || $slot->format('Y-m') >= $first->format('Y-m')) {
                $loanPostpone = ['loan' => $loan, 'month' => $slot->format('Y-m'), 'date' => $slot];
            }
        }

        $anticipated = null;
        if ($transaction->getAnticipatedCharge() !== null && $transaction->getAnticipatedPeriod() !== null) {
            $anticipated = [
                'charge' => $transaction->getAnticipatedCharge(),
                'label' => $this->anticipatedReader->label($transaction->getAnticipatedCharge()),
                'period' => $this->anticipatedReader->period($user, $transaction->getAnticipatedPeriod()),
                'reservation' => $transaction->isAnticipatedReservation(),
            ];
        }

        return $this->render('bank/transaction_edit.html.twig', [
            'anticipated' => $anticipated,
            'loanPostpone' => $loanPostpone,
            'transaction' => $transaction,
            'transactionManager' => $this->transactionManager,
            'accountManager' => $this->accountManager,
            'form' => $form,
            'isInternalTransfer' => $isInternalTransfer,
            'transferQuestion' => $isInternalTransfer ? $this->referenceCategories->question($user, BankReferenceCategories::TRANSFER) : null,
            'attachmentForm' => $this->createForm(BankAttachmentType::class),
            'attachments' => $attachmentRepository->findActiveForTransaction($transaction),
            'attachmentManager' => $attachmentManager,
            'hasSplits' => $splitRepository->hasSplits($transaction),
            'history' => $history,
        ]);
    }

    #[Route('/transactions/{publicId}/archive', name: 'transaction_archive', requirements: ['publicId' => '[0-9A-Z]{26}'], methods: ['POST'])]
    #[BankOperationsWrite]
    public function transactionArchive(string $publicId, Request $request): Response
    {
        $this->requireCsrf($request, 'bank_transaction_archive_' . $publicId);
        $user = $this->currentUser();
        $transaction = $this->resolver->transaction($user, $publicId);
        $reservation = $transaction->isAnticipatedReservation();
        $account = $transaction->getAccount();
        try {
            $this->transactionManager->archive($user, $transaction);
            $this->entityManager->flush();
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('app_bank_transaction_edit', ['publicId' => $publicId]);
        }
        if ($reservation) {
            $this->addFlash('warning', 'Charge anticipée marquée « N\'aura pas lieu » pour cette période : sa réservation est retirée du reste à vivre.');

            return $this->redirectToRoute('app_bank_account_show', ['publicId' => $account->getPublicId()]);
        }
        $this->addFlash('warning', $transaction->isGenerated()
            ? 'Opération archivée pour mémoire. Cette occurrence est considérée comme sautée : elle ne sera pas recréée.'
            : 'Opération archivée pour mémoire.');

        return $this->redirectToRoute('app_bank_account_show', ['publicId' => $transaction->getAccount()->getPublicId()]);
    }

    /**
     * Verifie une operation ou retire sa verification. Appelee par le bouton des listes (reponse JSON,
     * sans rechargement, avec possibilite d'annuler) ou par un formulaire classique.
     */
    #[Route('/transactions/{publicId}/verification', name: 'transaction_verification', requirements: ['publicId' => '[0-9A-Z]{26}'], methods: ['POST'])]
    #[BankOperationsWrite]
    public function transactionVerification(string $publicId, Request $request, BankTransactionListRequest $listRequest): Response
    {
        $this->requireCsrf($request, 'bank_transaction_verify_' . $publicId);
        $user = $this->currentUser();
        $transaction = $this->resolver->transaction($user, $publicId);
        $wantsJson = str_contains((string) $request->headers->get('Accept'), 'application/json');

        try {
            $this->transactionManager->setVerification($user, $transaction, $request->request->getBoolean('verified'));
            $this->entityManager->flush();
        } catch (\InvalidArgumentException $exception) {
            if ($wantsJson) {
                return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $this->addFlash('error', $exception->getMessage());
        }
        if ($wantsJson) {
            $returnParams = array_filter($request->request->all('return'), 'is_scalar');

            return new JsonResponse([
                'verified' => $transaction->isVerified(),
                // Pastille a jour (et son formulaire), pour remplacer l'ancienne sans recharger la page.
                'html' => $this->renderView('bank/_transaction_verification_badge.html.twig', [
                    'transaction' => $transaction,
                    'return_context' => (string) $request->request->get('return_context', ''),
                    'return_params' => $returnParams,
                ]),
            ]);
        }
        $this->addFlash($transaction->isVerified() ? 'success' : 'warning', $transaction->isVerified() ? 'Opération vérifiée.' : 'Vérification retirée : l\'opération peut de nouveau être modifiée.');

        return match ($request->request->get('return_context')) {
            'dashboard' => $this->redirectToRoute('app_bank_index'),
            'transactions' => $this->redirectToRoute('app_bank_transactions', array_filter($request->request->all('return'), 'is_scalar')),
            'edit' => $this->redirectToRoute('app_bank_transaction_edit', ['publicId' => $publicId]),
            'account' => $this->redirectToRoute('app_bank_account_show', ['publicId' => $transaction->getAccount()->getPublicId(), 'focus' => $transaction->getPublicId()] + $listRequest->sanitizeAccountParameters($request->request->all('return'))),
            default => $this->redirectToRoute('app_bank_account_show', ['publicId' => $transaction->getAccount()->getPublicId(), 'focus' => $transaction->getPublicId()]),
        };
    }

    /** Action sur plusieurs operations cochees dans une liste: verifier, categoriser ou attribuer. */
    #[Route('/transactions/batch', name: 'transaction_batch', methods: ['POST'])]
    #[BankOperationsWrite]
    public function transactionBatch(Request $request): Response
    {
        $this->requireCsrf($request, 'bank_transaction_batch');
        $user = $this->currentUser();
        $ids = array_values(array_filter(RequestText::all($request->request->all('ids')), static fn (string $id): bool => preg_match('/^[0-9A-Z]{26}$/', $id) === 1));
        $transactions = $this->transactionRepository->findByPublicIds($user, array_slice($ids, 0, 500));
        $action = (string) $request->request->get('batch_action');

        if ($transactions === []) {
            $this->addFlash('error', 'Cochez au moins une opération.');
        } elseif ($action === 'verify') {
            $count = $this->transactionManager->verifyMany($user, $transactions);
            $this->addFlash('success', FrenchCount::format('%d opération(s) vérifiée(s).', $count));
        } elseif ($action === 'categorize') {
            $token = (string) $request->request->get('category', '');
            $category = $token === 'none' ? null : $this->categoryRepository->findOneForUserByPublicId($user, $token);
            if ($token !== 'none' && ($category === null || $category->isArchived())) {
                $this->addFlash('error', 'Choisissez la catégorie à appliquer.');
            } else {
                $count = $this->transactionManager->categorizeMany($user, $transactions, $category);
                $this->addFlash('success', FrenchCount::format('%d opération(s) rangée(s) dans « %s ».', $count, $category?->getName() ?? 'Sans catégorie'));
            }
        } elseif ($action === 'assign') {
            $token = (string) $request->request->get('member', '');
            if ($token === '') {
                $this->addFlash('error', 'Choisissez à qui attribuer les opérations.');
            } else {
                $member = $this->choices->memberFromToken($user, $token);
                $count = $this->transactionManager->assignMany($user, $transactions, $member);
                $this->addFlash('success', FrenchCount::format('%d opération(s) attribuée(s) à %s.', $count, $member?->getName() ?? 'le foyer'));
            }
        } else {
            $this->addFlash('error', 'Choisissez l\'action à appliquer.');
        }
        $this->entityManager->flush();

        $accountId = (string) $request->request->get('return_account', '');
        if ($accountId !== '') {
            return $this->redirectToRoute('app_bank_account_show', ['publicId' => $accountId]);
        }

        return $this->redirectToRoute('app_bank_transactions', array_filter($request->request->all('return'), 'is_scalar'));
    }

    /** Categorisation en serie: les operations sans categorie, avec la categorie suggeree par l'historique. */
    #[Route('/transactions/categorize', name: 'transactions_categorize', methods: ['GET', 'POST'])]
    #[BankOperationsWrite]
    public function categorize(Request $request, BankTransactionListRequest $listRequest): Response
    {
        $user = $this->currentUser();
        $criteria = new BankTransactionListCriteria(perPage: 100, uncategorized: true);
        $pending = array_values(array_filter(
            $this->transactionRepository->findAllForUser($user, $criteria),
            static fn (BankTransaction $transaction): bool => !$transaction->isTransfer(),
        ));

        if ($request->isMethod('POST')) {
            $this->requireCsrf($request, 'bank_transactions_categorize');
            $chosen = array_filter(RequestText::all($request->request->all('categories')));
            $count = 0;
            foreach ($pending as $transaction) {
                $category = isset($chosen[$transaction->getPublicId()]) ? $this->categoryRepository->findOneForUserByPublicId($user, $chosen[$transaction->getPublicId()]) : null;
                if ($category !== null && !$category->isArchived()) {
                    $count += $this->transactionManager->categorizeMany($user, [$transaction], $category);
                }
            }
            $this->entityManager->flush();
            $this->addFlash($count > 0 ? 'success' : 'warning', $count > 0 ? FrenchCount::format('%d opération(s) catégorisée(s).', $count) : 'Aucune catégorie choisie.');

            return $this->redirectToRoute('app_bank_transactions_categorize');
        }

        $rows = [];
        foreach (array_slice($pending, 0, 200) as $transaction) {
            $label = $this->transactionManager->label($transaction);
            $rows[] = [
                'transaction' => $transaction,
                'label' => $label,
                'suggestion' => $this->assistant->suggestCategory($user, $label, $transaction->getAmount() > 0),
            ];
        }

        return $this->render('bank/categorize.html.twig', [
            'rows' => $rows,
            'total' => count($pending),
            'categoryGroups' => $this->choices->groupedCategories($user),
            'accountManager' => $this->accountManager,
        ]);
    }

    #[Route('/transfers/new', name: 'transfer_new', methods: ['GET', 'POST'])]
    #[BankOperationsWrite]
    public function transferNew(Request $request): Response
    {
        $user = $this->currentUser();
        // Le dernier virement saisi sert de modele: memes comptes, meme libelle.
        $defaults = ['date' => new \DateTime('today')];
        $last = $this->transactionRepository->findLastTransferOut($user)[0] ?? null;
        $accounts = $this->choices->accounts($user);
        if ($last !== null && $last->getMirrorTransaction() !== null && in_array($last->getAccount(), $accounts, true) && in_array($last->getMirrorTransaction()->getAccount(), $accounts, true)) {
            $defaults += ['source' => $last->getAccount(), 'target' => $last->getMirrorTransaction()->getAccount(), 'label' => $this->transactionManager->label($last)];
        }
        $form = $this->createForm(BankTransferType::class, $defaults, ['account_choices' => $accounts]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();

            try {
                [$source] = $this->transferManager->create($user, $data['source'], $data['target'], (float) $data['amount'], $data['date'], $data['label'], $this->referenceCategories->retain($user, BankReferenceCategories::TRANSFER));
                $this->entityManager->flush();
                $this->addFlash('success', 'Virement interne créé.');

                return $this->redirectToRoute('app_bank_account_show', ['publicId' => $source->getAccount()->getPublicId(), 'focus' => $source->getPublicId()]);
            } catch (\InvalidArgumentException $exception) {
                $form->addError(new FormError($exception->getMessage()));
            }
        }

        return $this->render('bank/form.html.twig', [
            'title' => 'Nouveau virement interne',
            'transferQuestion' => $this->referenceCategories->question($user, BankReferenceCategories::TRANSFER),
            'form' => $form,
            'cancel' => $this->generateUrl('app_bank_accounts'),
            'hint' => $last !== null ? 'Les comptes et le libellé reprennent votre dernier virement.' : null,
        ]);
    }

    /**
     * Valeurs de depart d'une nouvelle operation: celles de l'adresse (compte, date), ou celles d'une
     * operation a dupliquer ("from"), datee d'aujourd'hui.
     *
     * @return array<string, mixed>
     */
    private function entryDefaults(User $user, Request $request): array
    {
        $defaults = [
            'account' => $this->resolver->accountFromQuery($user, $request, 'account'),
            'date' => \DateTime::createFromImmutable($this->resolver->nullableDate($request, 'date') ?? new \DateTimeImmutable('today')),
            'status' => BankTransaction::STATUS_REAL,
            'type' => BankTransaction::TYPE_EXPENSE,
        ];
        $from = (string) $request->query->get('from', '');
        $source = $from !== '' ? $this->transactionRepository->findOneForUserByPublicId($user, $from) : null;
        if ($source !== null && !$source->isArchived() && !$source->isTransfer() && $source->getAccount() !== null && !$source->getAccount()->isArchived()) {
            $defaults = [
                'account' => $source->getAccount(),
                'category' => $source->getCategory() !== null && !$source->getCategory()->isArchived() ? $source->getCategory() : null,
                'type' => $source->getAmount() >= 0 ? BankTransaction::TYPE_INCOME : BankTransaction::TYPE_EXPENSE,
                'label' => $this->transactionManager->label($source),
                'amount' => $source->getAbsoluteAmount(),
                'nature' => $source->getNature(),
                'memberToken' => $source->getMember()?->getPublicId() ?? BankChoiceProvider::HOUSEHOLD,
            ] + $defaults;
        }

        return $defaults;
    }

    /** @param array<string, mixed> $defaults */
    private function entryForm(User $user, array $defaults): FormInterface
    {
        return $this->createForm(BankTransactionType::class, $defaults, [
            'account_choices' => $this->choices->accounts($user),
            'category_choices' => $this->choices->categories($user),
            'member_choices' => $this->choices->memberTokens($user),
            'allow_internal_transfer' => true,
            'anticipated_choices' => $this->choices->anticipatedCharges($user),
        ]);
    }

    /**
     * Charge anticipee choisie dans le formulaire, verifiee avant tout enregistrement (une seule depense par periode,
     * compte courant, periode attendue). Ignoree pour une entree ou un virement: le champ n'est alors pas affiche.
     *
     * @param array<string, mixed> $data
     */
    private function chosenCharge(User $user, array $data, ?BankTransaction $transaction): ?BankAnticipatedCharge
    {
        $charge = $data['anticipatedCharge'] ?? null;
        if (!$charge instanceof BankAnticipatedCharge || ($data['type'] ?? null) !== BankTransaction::TYPE_EXPENSE) {
            return null;
        }
        $date = $data['date'] instanceof \DateTimeInterface ? $data['date'] : new \DateTimeImmutable('today');
        $this->anticipatedManager->validate($user, $charge, $date, $data['account'] ?? null, true, $transaction);

        return $charge;
    }

    /**
     * Traduit le choix "Pour qui" du formulaire. Sans choix, une nouvelle operation prend la personne
     * par defaut de son compte (c'est le gestionnaire qui s'en charge) et une operation modifiee aussi.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function withMember(User $user, array $data, bool $isNew): array
    {
        $token = $data['memberToken'] ?? null;
        unset($data['memberToken']);
        if ($token !== null && $token !== '') {
            $data['member'] = $this->choices->memberFromToken($user, (string) $token);
        } elseif (!$isNew && ($data['account'] ?? null) instanceof BankAccount) {
            $data['member'] = $data['account']->getDefaultMember();
        }

        return $data;
    }

    #[Route('/transactions/{publicId}/attachments', name: 'attachment_add', methods: ['POST'])]
    #[BankOperationsWrite(required: false)]
    public function attachmentAdd(string $publicId, Request $request, BankAttachmentManager $attachmentManager): Response
    {
        $user = $this->currentUser();
        $transaction = $this->resolver->transaction($user, $publicId);
        $form = $this->createForm(BankAttachmentType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $attachmentManager->attach($user, $transaction, $form->get('file')->getData());
                $this->entityManager->flush();
                $this->addFlash('success', 'Pièce jointe ajoutée.');
            } catch (\InvalidArgumentException $exception) {
                $this->addFlash('error', $exception->getMessage());
            }
        } elseif ($form->isSubmitted()) {
            $this->addFlash('error', 'La pièce jointe n\'a pas pu être ajoutée : fichier manquant ou invalide.');
        }

        return $this->redirectToRoute('app_bank_transaction_edit', ['publicId' => $publicId]);
    }

    #[Route('/attachments/{publicId}/download', name: 'attachment_download', methods: ['GET'])]
    public function attachmentDownload(string $publicId, BankAttachmentRepository $attachmentRepository, BankAttachmentManager $attachmentManager): Response
    {
        $attachment = $attachmentRepository->findOneForUserByPublicId($this->currentUser(), $publicId);
        if ($attachment === null || $attachment->isArchived()) {
            throw $this->createNotFoundException();
        }

        return $this->download($attachmentManager->content($attachment), $attachment->getMimeType(), $attachmentManager->originalName($attachment));
    }

    #[Route('/attachments/{publicId}/archive', name: 'attachment_archive', methods: ['POST'])]
    public function attachmentArchive(string $publicId, Request $request, BankAttachmentRepository $attachmentRepository, BankAttachmentManager $attachmentManager): Response
    {
        $this->requireCsrf($request, 'bank_attachment_archive_' . $publicId);
        $user = $this->currentUser();
        $attachment = $attachmentRepository->findOneForUserByPublicId($user, $publicId);
        if ($attachment === null || $attachment->isArchived()) {
            throw $this->createNotFoundException();
        }
        $transactionId = $attachment->getTransaction()?->getPublicId();
        $attachmentManager->archive($user, $attachment);
        $this->entityManager->flush();
        $this->addFlash('warning', 'Pièce jointe archivée.');

        return $transactionId !== null
            ? $this->redirectToRoute('app_bank_transaction_edit', ['publicId' => $transactionId])
            : $this->redirectToRoute('app_bank_transactions');
    }

    #[Route('/transactions/{publicId}/split', name: 'transaction_split', methods: ['GET', 'POST'])]
    #[BankOperationsWrite]
    public function split(string $publicId, Request $request, BankTransactionSplitRepository $splitRepository, BankTransactionSplitManager $splitManager): Response
    {
        $user = $this->currentUser();
        $transaction = $this->resolver->transaction($user, $publicId);
        if (in_array($transaction->getType(), [BankTransaction::TYPE_TRANSFER_IN, BankTransaction::TYPE_TRANSFER_OUT], true)) {
            $this->addFlash('error', 'Un virement interne ne peut pas être ventilé.');

            return $this->redirectToRoute('app_bank_transaction_edit', ['publicId' => $publicId]);
        }

        $typed = null;
        if ($request->isMethod('POST')) {
            $this->requireCsrf($request, 'bank_split_' . $publicId);
            try {
                $splitManager->assertDirection($user, $transaction, $request->request->all('lines'));
                $splitManager->replace($user, $transaction, $request->request->all('lines'));
                $this->entityManager->flush();
                $this->addFlash('success', 'Ventilation enregistrée. Les analyses utilisent désormais ses lignes.');

                return $this->redirectToRoute('app_bank_transaction_edit', ['publicId' => $publicId]);
            } catch (\InvalidArgumentException|\DomainException $exception) {
                $this->addFlash('error', $exception->getMessage());
                $typed = array_values(array_filter($request->request->all('lines'), 'is_array'));
            }
        }

        // Chaque ligne propose les categories du sens de l'operation, et celle qu'elle porte deja.
        $types = BankChoiceProvider::categoryTypes($transaction->getType(), $transaction->getNature());
        $splits = $splitRepository->findForTransaction($transaction);
        $kept = [];
        foreach ($splits as $split) {
            if ($split->getCategory() !== null) {
                $kept[$split->getCategory()->getPublicId()] = $split->getCategory();
            }
        }
        // Les lignes affichees: celles qui viennent d'etre refusees, telles que saisies, sinon celles enregistrees.
        $lines = $typed !== null
            ? array_map(static fn (array $row): array => array_map(static fn (string $field): string => is_scalar($row[$field] ?? null) ? (string) $row[$field] : '', ['label' => 'label', 'category' => 'category', 'amount' => 'amount']), $typed)
            : array_map(static fn (BankTransactionSplit $split): array => ['label' => $splitManager->label($split), 'category' => (string) $split->getCategory()?->getPublicId(), 'amount' => (string) abs($split->getAmount())], $splits);

        return $this->render('bank/split.html.twig', [
            'transaction' => $transaction,
            'splits' => $splits,
            'lines' => $lines,
            'lineCategoryGroups' => array_map(fn (array $line): array => $this->choices->groupedCategories($user, $types, $kept[$line['category']] ?? null), $lines),
            'transactionManager' => $this->transactionManager,
            'categoryGroups' => $this->choices->groupedCategories($user, $types),
        ]);
    }

    #[Route('/transactions/{publicId}/unsplit', name: 'transaction_unsplit', methods: ['POST'])]
    #[BankOperationsWrite]
    public function unsplit(string $publicId, Request $request, BankTransactionSplitManager $splitManager): Response
    {
        $this->requireCsrf($request, 'bank_unsplit_' . $publicId);
        $user = $this->currentUser();
        try {
            $splitManager->clear($user, $this->resolver->transaction($user, $publicId));
            $this->entityManager->flush();
            $this->addFlash('success', 'Ventilation supprimée.');
        } catch (\InvalidArgumentException|\DomainException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_bank_transaction_edit', ['publicId' => $publicId]);
    }
}
