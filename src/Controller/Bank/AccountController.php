<?php

namespace App\Controller\Bank;

use App\Entity\BankAccount;
use App\Entity\BankTransaction;
use App\Form\BankAccountType;
use App\Repository\BankReportingRepository;
use App\Repository\BankTransactionRepository;
use App\Service\BankAccountManager;
use App\Service\BankAnticipatedChargeManager;
use App\Service\BankChoiceProvider;
use App\Service\BankLoanCalculator;
use App\Service\BankLoanScheduleGenerator;
use App\Service\BankOperationsWrite;
use App\Service\BankRecurringRuleManager;
use App\Service\BankRequestResolver;
use App\Service\BankStatisticsService;
use App\Service\BankTransactionListRequest;
use App\Service\BankTransactionManager;
use App\Service\FrenchCount;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/bank', name: 'app_bank_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class AccountController extends AbstractController
{
    use BankControllerTrait;

    public function __construct(
        private readonly BankRequestResolver $resolver,
        private readonly BankChoiceProvider $choices,
        private readonly BankAccountManager $accountManager,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('/accounts', name: 'accounts', methods: ['GET'])]
    public function accounts(BankReportingRepository $reporting, BankLoanCalculator $loanCalculator): Response
    {
        $user = $this->currentUser();
        $sums = $reporting->realSumsByAccount($user);
        $rows = [];
        foreach ($this->choices->sortedAccounts($user) as $account) {
            $rows[] = [
                'account' => $account,
                'name' => $this->accountManager->displayName($account),
                'type_label' => $this->accountManager->typeLabel($account),
                'balance' => round($account->getInitialBalance() + ($sums[(int) $account->getId()] ?? 0.0), 2),
            ];
        }

        return $this->render('bank/accounts.html.twig', [
            'rows' => $rows,
            'loans' => $loanCalculator->overview($user),
        ]);
    }

    #[Route('/accounts/new', name: 'account_new', methods: ['GET', 'POST'])]
    #[BankOperationsWrite]
    public function accountNew(Request $request, BankLoanScheduleGenerator $loanScheduleGenerator): Response
    {
        $user = $this->currentUser();
        $isLoan = $request->query->get('type') === BankAccount::TYPE_LOAN;
        $form = $this->createForm(BankAccountType::class, [
            'type' => $isLoan ? BankAccount::TYPE_LOAN : BankAccount::TYPE_CURRENT,
            'initialBalance' => 0,
            'initialBalanceDate' => new \DateTime('today'),
            'loanReferenceDate' => new \DateTime('today'),
            'loanStart' => BankAccountType::START_STARTED,
            'loanDeferralInsuranceToCapital' => 'none',
        ], [
            'debit_account_choices' => $this->choices->debitAccounts($user),
            'loan_category_choices' => $this->choices->expenseCategories($user),
            'member_choices' => $this->choices->members($user),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid() && ($account = $this->save($form, new BankAccount(), $loanScheduleGenerator)) !== null) {
            $this->addFlash('success', $account->isLoan() ? 'Le prêt a été créé.' : 'Le compte a été créé.');

            return $this->redirectToRoute($account->isLoan() ? 'app_bank_loans' : 'app_bank_accounts');
        }

        return $this->render('bank/account_form.html.twig', ['title' => $isLoan ? 'Nouveau prêt' : 'Nouveau compte', 'form' => $form, 'account' => null]);
    }

    #[Route('/accounts/{publicId}/edit', name: 'account_edit', methods: ['GET', 'POST'])]
    #[BankOperationsWrite]
    public function accountEdit(string $publicId, Request $request, BankLoanScheduleGenerator $loanScheduleGenerator): Response
    {
        $user = $this->currentUser();
        $account = $this->resolver->account($user, $publicId);
        $form = $this->createForm(BankAccountType::class, [
            'name' => $this->accountManager->displayName($account),
            'iban' => $this->accountManager->displayIban($account),
            'type' => $account->getType(),
            'initialBalance' => $account->getInitialBalance(),
            'initialBalanceDate' => $account->getInitialBalanceDate(),
            'loanInitialCapital' => $account->getLoanInitialCapital(),
            'loanReferenceCapital' => $account->getLoanReferenceCapital(),
            'loanReferenceDate' => $account->getLoanReferenceDate() ?? new \DateTime('today'),
            'loanAnnualRate' => $account->getLoanAnnualRate(),
            'loanEndDate' => $account->getLoanEndDate(),
            'loanMonthlyPayment' => $account->getLoanMonthlyPayment(),
            'loanPaymentDay' => $account->getLoanPaymentDay(),
            'loanDebitAccount' => $account->getLoanDebitAccount(),
            'loanCategory' => $account->getLoanCategory(),
            'loanInsuranceMonthly' => $account->getLoanInsuranceMonthly(),
            'loanStart' => self::loanStart($account),
            'loanFirstPaymentDate' => $account->getLoanFirstPaymentDate(),
            'loanFundsDate' => $account->getLoanFundsDate(),
            'loanDeferralMonths' => $account->getLoanDeferralMonths(),
            'loanDeferralInterestPaid' => $account->isLoanDeferralInterestPaid(),
            'loanDeferralInsurancePaid' => $account->isLoanDeferralInsurancePaid(),
            'loanDeferralInsuranceToCapital' => $account->isLoanDeferralInsuranceToCapital() ? 'capital' : 'none',
            'loanDeferralPayment' => $account->getLoanDeferralPayment(),
            'ownerMember' => $account->getOwnerMember(),
            'defaultMember' => $account->getDefaultMember(),
            'lowBalanceThreshold' => $account->getLowBalanceThreshold(),
        ], [
            'debit_account_choices' => $this->choices->debitAccounts($user, $account),
            'loan_category_choices' => $this->choices->expenseCategories($user, $account->getLoanCategory()),
            'member_choices' => $this->choices->members($user),
            // Interets ou assurance ajoutes au capital pendant un differe: le capital peut depasser le montant
            // emprunte.
            'loan_capitalizes' => $account->hasLoanDeferral() && (!$account->isLoanDeferralInterestPaid() || $account->isLoanDeferralInsuranceToCapital()),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid() && $this->save($form, $account, $loanScheduleGenerator) !== null) {
            $this->addFlash('success', $account->isLoan() ? 'Le prêt a été modifié et son échéancier mis à jour.' : 'Le compte a été modifié.');

            return $this->redirectToRoute($account->isLoan() ? 'app_bank_loans' : 'app_bank_accounts');
        }

        return $this->render('bank/account_form.html.twig', ['title' => $account->isLoan() ? 'Modifier le prêt' : 'Modifier le compte', 'form' => $form, 'account' => $account]);
    }

    #[Route('/accounts/{publicId}', name: 'account_show', methods: ['GET'])]
    public function accountShow(string $publicId, Request $request, BankTransactionRepository $transactionRepository, BankTransactionManager $transactionManager, BankStatisticsService $statistics, BankTransactionListRequest $listRequest): Response
    {
        $user = $this->currentUser();
        $account = $this->resolver->account($user, $publicId, true);
        if ($account->isLoan()) {
            return $this->redirectToRoute('app_bank_loan_show', ['publicId' => $publicId]);
        }

        $referenceDate = $statistics->nextSalaryDate($user, new \DateTimeImmutable('today'));
        // La periode courante s'arrete la veille du prochain salaire (le jour de reference ouvre la suivante).
        $periodEnd = $referenceDate?->modify('-1 day');

        return $this->render('bank/account_show.html.twig', $this->listData($request, $account, $periodEnd, $transactionRepository, $listRequest) + [
            'account' => $account,
            'balance' => $this->accountManager->balance($account),
            'projectedBalance' => $this->accountManager->projectedBalance($account, $periodEnd),
            'plannedFlows' => $periodEnd !== null ? $this->accountManager->plannedFlowsUntil($account, $periodEnd) : null,
            'referenceDate' => $referenceDate,
            'periodEnd' => $periodEnd,
            'accountManager' => $this->accountManager,
            'transactionManager' => $transactionManager,
        ]);
    }

    #[Route('/accounts/{publicId}/transactions/{section}', name: 'account_transactions', requirements: ['section' => 'real|planned'], methods: ['GET'])]
    public function accountTransactions(string $publicId, string $section, Request $request, BankTransactionRepository $transactionRepository, BankTransactionManager $transactionManager, BankStatisticsService $statistics, BankTransactionListRequest $listRequest): Response
    {
        $user = $this->currentUser();
        $account = $this->resolver->account($user, $publicId, true);
        $referenceDate = $statistics->nextSalaryDate($user, new \DateTimeImmutable('today'));
        $periodEnd = $referenceDate?->modify('-1 day');

        return $this->render($section === 'real' ? 'bank/_account_real_transactions.html.twig' : 'bank/_account_planned_transactions.html.twig', $this->listData($request, $account, $periodEnd, $transactionRepository, $listRequest) + [
            'account' => $account,
            'referenceDate' => $referenceDate,
            'periodEnd' => $periodEnd,
            'transactionManager' => $transactionManager,
        ]);
    }

    #[Route('/accounts/{publicId}/archive', name: 'account_archive', methods: ['POST'])]
    #[BankOperationsWrite]
    public function accountArchive(string $publicId, Request $request, BankRecurringRuleManager $ruleManager, BankLoanScheduleGenerator $loanScheduleGenerator, BankAnticipatedChargeManager $anticipatedManager): Response
    {
        $this->requireCsrf($request, 'bank_account_archive_' . $publicId);
        $user = $this->currentUser();
        $account = $this->resolver->account($user, $publicId);
        if ($account->isLoan()) {
            $this->addFlash('error', 'Un prêt se clôture ou se supprime depuis la page Prêts.');

            return $this->redirectToRoute('app_bank_loans');
        }

        // Un compte archive ne doit plus rien generer: ses recurrences sont desactivees et les prets
        // qui le debitaient passent "incomplets" jusqu'au choix d'un autre compte.
        $rules = $ruleManager->deactivateForAccount($user, $account);
        $charges = $anticipatedManager->stopForAccount($user, $account);
        $this->accountManager->archive($user, $account);
        $this->entityManager->flush();
        $loanScheduleGenerator->synchronizeForUser($user);
        $this->entityManager->flush();

        $this->addFlash('warning', sprintf('Le compte a été archivé pour mémoire.%s%s', $rules > 0 ? FrenchCount::format(' %d récurrence(s) désactivée(s).', $rules) : '', $charges > 0 ? FrenchCount::format(' %d charge(s) anticipée(s) arrêtée(s).', $charges) : ''));

        return $this->redirectToRoute('app_bank_accounts');
    }

    /** Debut d'un pret pour le formulaire: un depart encore a venir garde son mode, le reste est « en cours ». */
    private static function loanStart(BankAccount $account): string
    {
        $first = BankLoanCalculator::firstCapitalDate($account);
        if ($first === null || $first <= new \DateTimeImmutable('today')) {
            return BankAccountType::START_STARTED;
        }

        return $account->hasLoanDeferral() ? BankAccountType::START_DEFERRAL : BankAccountType::START_LATER;
    }

    private function save(FormInterface $form, BankAccount $account, BankLoanScheduleGenerator $loanScheduleGenerator): ?BankAccount
    {
        $user = $this->currentUser();
        $wasLoan = $account->getId() !== null && $account->isLoan();
        try {
            $this->accountManager->save($user, $account, $form->getData());
        } catch (\InvalidArgumentException $exception) {
            $form->addError(new FormError($exception->getMessage()));

            return null;
        }
        $this->entityManager->flush();

        // L'echeancier suit le pret: mensualite, jour, compte debite, categorie, capital.
        if ($account->isLoan() || $wasLoan) {
            $loanScheduleGenerator->synchronizeLoan($user, $account);
            $this->entityManager->flush();
        }

        return $account;
    }

    /** @return array<string, mixed> */
    private function listData(Request $request, BankAccount $account, ?\DateTimeImmutable $periodEnd, BankTransactionRepository $transactionRepository, BankTransactionListRequest $listRequest): array
    {
        $user = $this->currentUser();
        $realCriteria = $listRequest->criteria($user, $request, 'real', 'desc', 50);
        $plannedCriteria = $listRequest->criteria($user, $request, 'planned', 'asc');

        // Par defaut, les previsions s'arretent a la fin de la periode de vie; "all" montre tout ce qui est planifie.
        $plannedScope = $request->query->get('planned_scope') === 'all' || $periodEnd === null ? 'all' : 'period';
        $plannedUntil = $plannedScope === 'all' ? new \DateTimeImmutable('+10 years') : $periodEnd;

        $focusId = trim((string) $request->query->get('focus', ''));
        $focusTransaction = $focusId !== '' ? $transactionRepository->findOneForUserByPublicId($user, $focusId) : null;
        if ($focusTransaction !== null && $focusTransaction->getAccount()?->getPublicId() !== $account->getPublicId()) {
            $focusTransaction = null;
        }
        if ($focusTransaction !== null && $focusTransaction->isReal() && !$request->query->has('real_page')) {
            $targetPage = $transactionRepository->findRealPageNumberForTransaction($account, $focusTransaction, $realCriteria);
            if ($targetPage !== null) {
                $realCriteria = $realCriteria->withPage($targetPage);
            }
        }

        $realPage = $transactionRepository->findRealPageForAccount($account, $realCriteria);
        $realCriteria = $realCriteria->withPage($realPage->page);
        $plannedTransactions = $transactionRepository->findPlannedForAccountUntilFiltered($account, $plannedUntil, $plannedCriteria);

        $focusVisible = false;
        $focusMessage = null;
        if ($focusTransaction !== null) {
            foreach ($focusTransaction->isReal() ? $realPage->items : $plannedTransactions as $visible) {
                if ($visible->getPublicId() === $focusTransaction->getPublicId()) {
                    $focusVisible = true;
                    break;
                }
            }
            if (!$focusVisible) {
                $focusMessage = $focusTransaction->getStatus() === BankTransaction::STATUS_PLANNED && $plannedScope === 'period'
                    ? sprintf('L\'opération prévue est enregistrée, mais elle tombe après le %s, fin de la période affichée. Choisissez « Toutes les prévisions » pour la voir.', $periodEnd->format('d/m/Y'))
                    : 'L\'opération ciblée ne correspond pas aux filtres en cours. Les filtres n\'ont pas été modifiés.';
            }
        }

        return [
            'categoryGroups' => $this->choices->groupedCategories($user),
            'transactionTypes' => BankTransactionListRequest::TYPES,
            'realCriteria' => $realCriteria,
            'realPage' => $realPage,
            'plannedCriteria' => $plannedCriteria,
            'plannedTransactions' => $plannedTransactions,
            'plannedScope' => $plannedScope,
            'returnParameters' => array_merge($realCriteria->toQuery('real'), $plannedCriteria->toQuery('planned', false), $plannedScope === 'all' ? ['planned_scope' => 'all'] : []),
            'focusId' => $focusVisible ? $focusId : null,
            'focusMessage' => $focusMessage,
        ];
    }
}
