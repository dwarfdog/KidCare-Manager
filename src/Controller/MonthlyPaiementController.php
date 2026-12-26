<?php

namespace App\Controller;

use App\Entity\BankCategory;
use App\Entity\MonthlyPayment;
use App\Entity\MonthlyPaymentAdjustment;
use App\Entity\MonthlyPaymentInstallment;
use App\Repository\BankAccountRepository;
use App\Repository\BankCategoryRepository;
use App\Repository\CareRepository;
use App\Repository\MonthlyPaymentAdjustmentRepository;
use App\Repository\MonthlyPaymentInstallmentRepository;
use App\Repository\MonthlyPaymentRepository;
use App\Repository\NannyAssignmentRepository;
use App\Repository\NannyRateRepository;
use App\Service\ActivityLogger;
use App\Service\ApplicationSettings;
use App\Service\BankAccountManager;
use App\Service\BankAttachmentManager;
use App\Service\BankChoiceProvider;
use App\Service\BankOperationsWrite;
use App\Service\BankReferenceCategories;
use App\Service\BankRequestResolver;
use App\Service\BankTransactionManager;
use App\Service\CareStatusSynchronizer;
use App\Service\Course\CourseStoreManager;
use App\Service\FrenchNumber;
use App\Service\KidCareBankBridge;
use App\Service\KidCareInstallmentRemoval;
use App\Service\KidCarePaymentLedger;
use App\Service\PaymentExportService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Paiements des nounous: un mois par nounou, ses versements, ses reliquats, son solde.
 */
#[Route('/monthly-payment', name: 'app_monthly_payment_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
class MonthlyPaiementController extends AbstractController
{
    use RefusedFormTrait;

    public function __construct(
        private readonly MonthlyPaymentRepository $payments,
        private readonly KidCarePaymentLedger $ledger,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Tous les paiements, par annee, avec ce qui reste a verser en tete.
     */
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request, ApplicationSettings $settings, CareStatusSynchronizer $statuses, MonthlyPaymentAdjustmentRepository $adjustments): Response
    {
        $user = $this->getUser();
        $statuses->synchronize($user);
        $status = (string) $request->query->get('status', '');
        $nannyKey = trim((string) $request->query->get('nanny', ''));
        $all = $this->payments->findFiltered($user);
        // Le filtre par nounou propose toutes celles qui ont un paiement, detachees comprises.
        $nannyChoices = [];
        foreach ($all as $payment) {
            if ($payment->getNannySnapshotKey() !== null) {
                $nannyChoices[$payment->getNannySnapshotKey()] = $payment->getNannyDisplayName();
            }
        }
        asort($nannyChoices, SORT_NATURAL | SORT_FLAG_CASE);
        if (!isset($nannyChoices[$nannyKey])) {
            $nannyKey = '';
        }
        $currentMonth = (new \DateTimeImmutable('today'))->format('Y-m');
        $years = [];
        $current = null;
        $pending = ['count' => 0, 'amount' => 0.0, 'oldest' => null];
        foreach ($all as $payment) {
            $inProgress = $payment->getMonth() === $currentMonth;
            // "A verser": les mois termines non soldes. Le mois en cours n'est pas encore du.
            if (!$payment->isPaid() && !$inProgress && ($nannyKey === '' || $payment->getNannySnapshotKey() === $nannyKey)) {
                ++$pending['count'];
                $pending['amount'] += $payment->getRemainingAmount();
                // Les paiements arrivent du plus recent au plus ancien: le dernier vu est le plus ancien a solder.
                $pending['oldest'] = $payment;
            }
            if ($nannyKey !== '' && $payment->getNannySnapshotKey() !== $nannyKey) {
                continue;
            }
            if (($status === 'paid' && !$payment->isPaid()) || ($status === 'pending' && $payment->isPaid())) {
                continue;
            }
            $year = substr((string) $payment->getMonth(), 0, 4);
            $years[$year] ??= ['year' => $year, 'rows' => [], 'hours' => 0.0, 'meals' => 0, 'amount' => 0.0, 'paid' => 0.0];
            $years[$year]['rows'][] = ['payment' => $payment, 'in_progress' => $inProgress];
            if ($inProgress) {
                $current = $payment;
            }
            $years[$year]['hours'] += $payment->getTotalsHours();
            $years[$year]['meals'] += $payment->getTotalMeals();
            $years[$year]['amount'] += $payment->getCareAmount();
            $years[$year]['paid'] += $payment->getPaidAmount();
        }
        // Reliquats qui attendent un mois ou se poser (aucun mois non solde pour l'instant).
        $waiting = 0.0;
        foreach ($adjustments->findPending($user, $nannyKey !== '' ? $nannyKey : null) as $adjustment) {
            $waiting += $adjustment->getAmount();
        }

        return $this->render('monthly_paiement/index.html.twig', [
            'years' => array_values($years),
            'pending' => ['count' => $pending['count'], 'amount' => round($pending['amount'], 2), 'oldest' => $pending['oldest']],
            'waiting' => round($waiting, 2),
            'current' => $current,
            'status' => in_array($status, ['paid', 'pending'], true) ? $status : '',
            'nannyKey' => $nannyKey,
            'nannyChoices' => $nannyChoices,
            'currency' => $settings->currency(),
        ]);
    }

    /** @param array<string, string> $typed saisie d'un formulaire refuse; form « adjustment »: une regularisation, sinon un versement */
    #[Route('/show/{publicId}', name: 'show', methods: ['GET'])]
    public function show(
        string $publicId,
        CareRepository $careRepository,
        NannyRateRepository $rateRepository,
        ApplicationSettings $settings,
        BankAccountRepository $bankAccountRepository,
        BankChoiceProvider $bankChoices,
        BankAccountManager $bankAccountManager,
        MonthlyPaymentInstallmentRepository $installments,
        MonthlyPaymentAdjustmentRepository $adjustments,
        KidCareInstallmentRemoval $removal,
        NannyAssignmentRepository $assignments,
        BankReferenceCategories $referenceCategories,
        array $typed = [],
    ): Response {
        $user = $this->getUser();
        $payment = $this->payment($publicId);
        $nanny = $payment->getNanny();
        $key = (string) $payment->getNannySnapshotKey();

        $careRows = [];
        foreach ($careRepository->findForPayment($user, $nanny, (string) $payment->getMonth(), $payment->getNannySnapshotKey()) as $care) {
            $rate = $nanny !== null ? $rateRepository->findApplicableRate($user, $nanny, $care->getDate()) : $rateRepository->findApplicableRateForSnapshot($user, $key, $care->getDate());
            // Montant exact de la garde: jusqu'a quatre decimales, deux au minimum (3,325 pour 1,33 h a 2,50).
            $exact = FrenchNumber::decimal($this->ledger->exactCareAmount($user, $care), 4);
            $exact = preg_replace('/0{1,2}$/', '', $exact) ?? $exact;
            $careRows[] = ['care' => $care, 'rate' => $rate, 'amount' => $exact];
        }

        // Reliquats recus: les ecarts de calcul des anciens mois sont regroupes sur une ligne, leur detail reste
        // consultable.
        $received = [];
        $rounding = ['amount' => 0.0, 'lines' => []];
        foreach ($adjustments->findForTarget($payment) as $adjustment) {
            if ($adjustment->getKind() === MonthlyPaymentAdjustment::KIND_ROUNDING) {
                $rounding['amount'] += $adjustment->getAmount();
                $rounding['lines'][] = $adjustment;
            } else {
                $received[] = $adjustment;
            }
        }
        $rounding['amount'] = round($rounding['amount'], 2);
        // Reports partis de ce mois vers la suite.
        $carried = array_values(array_filter(
            $adjustments->findForNanny($user, $key),
            static fn (MonthlyPaymentAdjustment $adjustment): bool => $adjustment->isAutomatic() && $adjustment->getOriginMonth() === $payment->getMonth(),
        ));

        $siblings = $this->payments->findFiltered($user, $key);
        usort($siblings, static fn (MonthlyPayment $a, MonthlyPayment $b): int => strcmp((string) $a->getMonth(), (string) $b->getMonth()));
        $position = array_search($payment, $siblings, true);
        $assignment = $nanny !== null ? $assignments->findActive($user, $nanny) : null;

        $rows = $installments->findForPayment($payment);

        return $this->render('monthly_paiement/show.html.twig', [
            'payment' => $payment,
            'in_progress' => $payment->getMonth() === (new \DateTimeImmutable('today'))->format('Y-m'),
            'careRows' => $careRows,
            'installments' => $rows,
            // Versements dont le retrait est refuse, ou supprime ou detache autre chose que leur operation: page
            // dediee.
            'confirmedRemovals' => array_values(array_filter(array_map(static fn (MonthlyPaymentInstallment $row): ?string => $removal->isLocked($row) || $removal->confirmation($user, $row) !== null ? $row->getPublicId() : null, $rows))),
            'received' => $received,
            'rounding' => $rounding,
            'carried' => $carried,
            'previous' => $position !== false && $position > 0 ? $siblings[$position - 1] : null,
            'next' => $position !== false && $position < count($siblings) - 1 ? $siblings[$position + 1] : null,
            'modes' => MonthlyPaymentInstallment::MODES,
            'currency' => $settings->currency(),
            // Un pret ne porte pas d'operation: il n'est pas propose pour le report.
            'bankAccounts' => array_values(array_filter($bankAccountRepository->findActiveForUser($user), static fn ($account): bool => !$account->isLoan())),
            // Un versement est une depense: seules les categories de depense, dans l'ordre des listes de la Banque.
            'bankCategories' => $bankChoices->expenseCategories($user)[BankChoiceProvider::CATEGORY_GROUPS[BankCategory::TYPE_EXPENSE]] ?? [],
            'nannyCategory' => $referenceCategories->get($user, BankReferenceCategories::NANNY),
            'nannyQuestion' => $referenceCategories->question($user, BankReferenceCategories::NANNY),
            'bankAccountManager' => $bankAccountManager,
            'defaultAccount' => $assignment?->getPaymentAccount(),
            'typed' => $typed,
        ]);
    }

    #[Route('/export/{publicId}/csv', name: 'export_csv', methods: ['GET'])]
    public function exportCsv(
        string $publicId,
        CareRepository $careRepository,
        PaymentExportService $exportService,
        ActivityLogger $activityLogger,
        EntityManagerInterface $entityManager,
    ): Response {
        $payment = $this->payments->findOneForUserByPublicId($this->getUser(), $publicId);
        if ($payment === null) {
            throw $this->createNotFoundException();
        }

        if (!$payment->isPaid()) {
            $this->addFlash('error', 'Export disponible une fois le mois soldé.');

            return $this->redirectToRoute('app_monthly_payment_show', ['publicId' => $payment->getPublicId()]);
        }

        $cares = $careRepository->findForPayment($this->getUser(), $payment->getNanny(), $payment->getMonth(), $payment->getNannySnapshotKey());
        $activityLogger->record($this->getUser(), 'payment.export_csv', 'Export CSV paiement.', [
            'payment' => $payment->getPublicId(),
            'month' => $payment->getMonth(),
        ]);
        $entityManager->flush();

        return $exportService->csv($payment, $cares);
    }

    #[Route('/export/{publicId}/pdf', name: 'export_pdf', methods: ['GET'])]
    public function exportPdf(
        string $publicId,
        CareRepository $careRepository,
        PaymentExportService $exportService,
        ActivityLogger $activityLogger,
        EntityManagerInterface $entityManager,
    ): Response {
        $payment = $this->payments->findOneForUserByPublicId($this->getUser(), $publicId);
        if ($payment === null) {
            throw $this->createNotFoundException();
        }

        if (!$payment->isPaid()) {
            $this->addFlash('error', 'Export disponible une fois le mois soldé.');

            return $this->redirectToRoute('app_monthly_payment_show', ['publicId' => $payment->getPublicId()]);
        }

        $cares = $careRepository->findForPayment($this->getUser(), $payment->getNanny(), $payment->getMonth(), $payment->getNannySnapshotKey());
        $activityLogger->record($this->getUser(), 'payment.export_pdf', 'Export PDF paiement.', [
            'payment' => $payment->getPublicId(),
            'month' => $payment->getMonth(),
        ]);
        $entityManager->flush();

        $filename = sprintf('paiement-%s-%s.pdf', $payment->getMonth(), $payment->getPublicId());
        $response = new Response($exportService->pdf($payment, $cares));
        $response->headers->set('Content-Type', 'application/pdf');
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename));

        return $response;
    }

    /**
     * Enregistre un versement, le reporte dans la banque si demande, et solde le mois si demande.
     */
    #[Route('/{publicId}/installments', name: 'installment_add', methods: ['POST'])]
    #[BankOperationsWrite]
    public function installmentAdd(string $publicId, Request $request, BankAccountRepository $bankAccountRepository, BankCategoryRepository $bankCategoryRepository, KidCareBankBridge $bridge, ActivityLogger $activityLogger, ManagerRegistry $doctrine): Response
    {
        $this->requireToken($request, 'payment_installment_' . $publicId);
        $user = $this->getUser();
        $payment = $this->payment($publicId);
        try {
            $amount = FrenchNumber::typed($request->request->get('amount'));
            if ($amount === null) {
                throw new \InvalidArgumentException('Indiquez le montant du versement.');
            }
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $request->request->get('paid_on')) ?: new \DateTimeImmutable('today');
            $account = null;
            $category = null;
            if ($request->request->getBoolean('report_to_bank')) {
                // Montant verifie avant l'ajout du versement: seule une depense peut etre creee dans la Banque.
                if ($amount < 0) {
                    throw new \InvalidArgumentException('Un versement négatif ne peut pas être reporté dans la Banque. Rien n\'a été enregistré. Pour l\'enregistrer sans opération de banque, décochez « Reporter ce versement dans la banque ».');
                }
                $account = $bankAccountRepository->findOneForUserByPublicId($user, (string) $request->request->get('bank_account'));
                if ($account === null || $account->isLoan() || $account->isArchived()) {
                    throw new \InvalidArgumentException('Compte bancaire invalide pour le report.');
                }
                // Categorie verifiee avant l'ajout du versement, qui est enregistre immediatement.
                $categoryId = (string) $request->request->get('bank_category');
                $chosen = $categoryId !== '' ? $bankCategoryRepository->findOneForUserByPublicId($user, $categoryId) : null;
                if ($categoryId !== '' && $chosen === null) {
                    throw new \InvalidArgumentException('Catégorie de la Banque introuvable. Rien n\'a été enregistré : choisissez une catégorie en service.');
                }
                $category = $bridge->expenseCategory($user, $chosen);
            }
            // Versement et operation enregistres ensemble, ou pas du tout.
            $this->entityManager->wrapInTransaction(function () use ($user, $payment, $amount, $date, $request, $account, $category, $bridge, $activityLogger): void {
                $installment = $this->ledger->addInstallment($user, $payment, $amount, $date, (string) $request->request->get('mode'), $request->request->get('note'));
                if ($account !== null) {
                    $bridge->createExpenseForInstallment($user, $installment, $account, $category, trim((string) $request->request->get('bank_label')) ?: null);
                }
                if ($request->request->getBoolean('settle')) {
                    $this->ledger->settle($user, $payment);
                }
                $activityLogger->record($user, 'payment.installment_add', 'Versement enregistré.', ['payment' => $payment->getPublicId(), 'month' => $payment->getMonth(), 'amount' => $amount]);
            });
            $this->addFlash('success', $payment->isPaid() ? 'Versement enregistré et mois soldé.' : 'Versement enregistré.');
        } catch (\DomainException|\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
            // Un refus pendant la transaction ferme le gestionnaire d'entites: la page est lue avec un nouveau.
            $doctrine->resetManager();

            return $this->refusedForm($request, 'show', 'app_monthly_payment_show', ['publicId' => $publicId]);
        }

        return $this->redirectToRoute('app_monthly_payment_show', ['publicId' => $publicId]);
    }

    /**
     * Page de retrait d'un versement: motif du refus si une operation est verifiee, sinon confirmation de ce qui sera
     * supprime ou detache.
     */
    #[Route('/installments/{installmentId}/remove', name: 'installment_remove', methods: ['GET'])]
    public function installmentRemove(string $installmentId, MonthlyPaymentInstallmentRepository $installments, KidCareInstallmentRemoval $removal, BankAttachmentManager $attachmentManager, BankTransactionManager $transactionManager, BankAccountManager $bankAccountManager, CourseStoreManager $storeManager, ApplicationSettings $settings): Response
    {
        $user = $this->getUser();
        $installment = $installments->findOneForUser($user, $installmentId);
        if ($installment === null || $installment->getPayment() === null) {
            throw $this->createNotFoundException();
        }
        $confirmation = $removal->confirmation($user, $installment);
        $locked = $removal->isLocked($installment);
        if (($confirmation === null && !$locked) || $installment->getPayment()->isPaid()) {
            return $this->redirectToRoute('app_monthly_payment_show', ['publicId' => $installment->getPayment()->getPublicId()]);
        }

        return $this->render('monthly_paiement/installment_remove.html.twig', [
            'installment' => $installment,
            'payment' => $installment->getPayment(),
            'confirmation' => $confirmation,
            'operations' => $removal->transactions($installment),
            'locked' => $locked,
            'attachments' => $removal->attachments($user, $installment),
            'receiptPayments' => $removal->receiptPayments($user, $installment),
            'attachmentManager' => $attachmentManager,
            'transactionManager' => $transactionManager,
            'bankAccountManager' => $bankAccountManager,
            'storeManager' => $storeManager,
            'currency' => $settings->currency(),
        ]);
    }

    #[Route('/installments/{installmentId}/delete', name: 'installment_delete', methods: ['POST'])]
    #[BankOperationsWrite]
    public function installmentDelete(string $installmentId, Request $request, MonthlyPaymentInstallmentRepository $installments, KidCareInstallmentRemoval $removal, ActivityLogger $activityLogger): Response
    {
        $this->requireToken($request, 'payment_installment_delete_' . $installmentId);
        $user = $this->getUser();
        $installment = $installments->findOneForUser($user, $installmentId);
        if ($installment === null || $installment->getPayment() === null) {
            throw $this->createNotFoundException();
        }
        $payment = $installment->getPayment();
        try {
            if ($payment->isPaid()) {
                throw new \DomainException('Ce mois est soldé : rouvrez-le pour retirer un versement.');
            }
            if ($removal->isLocked($installment)) {
                $this->addFlash('error', 'Rien n\'a été supprimé : le motif est indiqué ci-dessous.');

                return $this->redirectToRoute('app_monthly_payment_installment_remove', ['installmentId' => $installmentId]);
            }
            $confirmation = $removal->confirmation($user, $installment);
            if ($confirmation !== null && !hash_equals($confirmation, $request->request->getString('confirmation'))) {
                $this->addFlash('warning', 'Rien n\'a été supprimé : vérifiez la liste ci-dessous, puis confirmez.');

                return $this->redirectToRoute('app_monthly_payment_installment_remove', ['installmentId' => $installmentId]);
            }
            $this->entityManager->wrapInTransaction(function () use ($user, $installment, $payment, $removal, $activityLogger): void {
                $removal->remove($user, $installment);
                $activityLogger->record($user, 'payment.installment_delete', 'Versement retiré.', ['payment' => $payment->getPublicId(), 'month' => $payment->getMonth()]);
            });
            $this->addFlash('warning', 'Versement retiré.');
        } catch (\DomainException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_monthly_payment_show', ['publicId' => $payment->getPublicId()]);
    }

    /** Solde le mois: l'ecart eventuel entre du et verse part en reliquat sur le mois suivant. */
    #[Route('/{publicId}/settle', name: 'settle', methods: ['POST'])]
    public function settle(string $publicId, Request $request, ActivityLogger $activityLogger): Response
    {
        $this->requireToken($request, 'payment_settle_' . $publicId);
        $user = $this->getUser();
        $payment = $this->payment($publicId);
        $this->ledger->settle($user, $payment);
        $activityLogger->record($user, 'payment.mark_paid', 'Mois soldé.', ['payment' => $payment->getPublicId(), 'month' => $payment->getMonth()]);
        $this->entityManager->flush();
        $this->addFlash('success', 'Mois soldé.');

        return $this->redirectToRoute('app_monthly_payment_show', ['publicId' => $publicId]);
    }

    #[Route('/{publicId}/reopen', name: 'reopen', methods: ['POST'])]
    public function reopen(string $publicId, Request $request, ActivityLogger $activityLogger): Response
    {
        $this->requireToken($request, 'payment_reopen_' . $publicId);
        $user = $this->getUser();
        $payment = $this->payment($publicId);
        try {
            $this->ledger->reopen($user, $payment);
            $activityLogger->record($user, 'payment.mark_unpaid', 'Mois rouvert.', ['payment' => $payment->getPublicId(), 'month' => $payment->getMonth()]);
            $this->entityManager->flush();
            $this->addFlash('warning', 'Mois rouvert : ses versements sont conservés.');
        } catch (\DomainException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_monthly_payment_show', ['publicId' => $publicId]);
    }

    /** Regularisation saisie a la main sur un mois non solde (oubli, arrangement). */
    #[Route('/{publicId}/adjustments', name: 'adjustment_add', methods: ['POST'])]
    public function adjustmentAdd(string $publicId, Request $request, ActivityLogger $activityLogger, ManagerRegistry $doctrine): Response
    {
        $this->requireToken($request, 'payment_adjustment_' . $publicId);
        $user = $this->getUser();
        $payment = $this->payment($publicId);
        try {
            if ($payment->isPaid()) {
                throw new \DomainException('Ce mois est soldé : la régularisation se saisit sur un mois non soldé.');
            }
            $amount = FrenchNumber::typed($request->request->get('amount'));
            if ($amount === null) {
                throw new \InvalidArgumentException('Indiquez le montant de la régularisation.');
            }
            $this->ledger->addManualAdjustment($user, (string) $payment->getNannySnapshotKey(), $amount, (string) $request->request->get('label'), null, $payment);
            $activityLogger->record($user, 'payment.adjustment_add', 'Régularisation ajoutée.', ['payment' => $payment->getPublicId(), 'month' => $payment->getMonth(), 'amount' => $amount]);
            $this->entityManager->flush();
            $this->addFlash('success', 'Régularisation ajoutée.');
        } catch (\DomainException|\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
            // La page est lue sans ce qui a ete prepare avant le refus.
            $doctrine->resetManager();

            return $this->refusedForm($request, 'show', 'app_monthly_payment_show', ['publicId' => $publicId], more: ['form' => 'adjustment']);
        }

        return $this->redirectToRoute('app_monthly_payment_show', ['publicId' => $publicId]);
    }

    #[Route('/adjustments/{adjustmentId}/delete', name: 'adjustment_delete', methods: ['POST'])]
    public function adjustmentDelete(string $adjustmentId, Request $request, MonthlyPaymentAdjustmentRepository $adjustments, ActivityLogger $activityLogger): Response
    {
        $this->requireToken($request, 'payment_adjustment_delete_' . $adjustmentId);
        $user = $this->getUser();
        $adjustment = $adjustments->findOneForUser($user, $adjustmentId);
        if ($adjustment === null) {
            throw $this->createNotFoundException();
        }
        $target = $adjustment->getTargetPayment();
        try {
            $this->ledger->removeManualAdjustment($user, $adjustment);
            $activityLogger->record($user, 'payment.adjustment_delete', 'Régularisation retirée.', ['payment' => $target?->getPublicId()]);
            $this->entityManager->flush();
            $this->addFlash('warning', 'Régularisation retirée.');
        } catch (\DomainException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $target !== null && $this->entityManager->contains($target)
            ? $this->redirectToRoute('app_monthly_payment_show', ['publicId' => $target->getPublicId()])
            : $this->redirectToRoute('app_monthly_payment_index');
    }

    private function payment(string $publicId): MonthlyPayment
    {
        $payment = $this->payments->findOneForUserByPublicId($this->getUser(), $publicId);
        if ($payment === null) {
            throw $this->createNotFoundException();
        }

        return $payment;
    }

    private function requireToken(Request $request, string $id): void
    {
        if (!$this->isCsrfTokenValid($id, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalide.');
        }
    }
}
