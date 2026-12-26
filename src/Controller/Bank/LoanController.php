<?php

namespace App\Controller\Bank;

use App\Service\BankAccountManager;
use App\Service\BankBudgetEvolution;
use App\Service\BankDashboardSynchronizer;
use App\Service\BankDebtCapacityService;
use App\Service\BankLoanCalculator;
use App\Service\BankLoanEvolution;
use App\Service\BankLoanManager;
use App\Service\BankLoanPostponer;
use App\Repository\BankLoanPostponementRepository;
use App\Service\BankLoanStatementBook;
use App\Service\BankOperationsWrite;
use App\Service\BankRequestResolver;
use App\Service\BankTransactionManager;
use App\Service\FrenchCount;
use App\Service\FrenchNumber;
use App\Service\RequestText;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/bank', name: 'app_bank_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class LoanController extends AbstractController
{
    use BankControllerTrait;

    public function __construct(
        private readonly BankRequestResolver $resolver,
        private readonly BankLoanCalculator $calculator,
        private readonly BankLoanManager $loanManager,
        private readonly BankAccountManager $accountManager,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** @param array<string, string> $typed saisie d'un formulaire refuse; loan: identifiant public du pret */
    #[Route('/loans', name: 'loans', methods: ['GET'])]
    public function loans(BankDashboardSynchronizer $synchronizer, BankDebtCapacityService $capacity, array $typed = []): Response
    {
        $user = $this->currentUser();
        $synchronizer->synchronize($user);
        $overview = $this->calculator->overview($user);

        return $this->render('bank/loans.html.twig', [
            'overview' => $overview,
            'capacity' => $capacity->indicators($user, $overview),
            'today' => new \DateTimeImmutable('today'),
            'typed' => $typed,
        ]);
    }

    /** Donnees du graphique « Évolution » de la page Prets (fenetre chargee a la demande). */
    #[Route('/loans/evolution', name: 'loans_evolution', methods: ['GET'])]
    public function evolution(BankDebtCapacityService $capacity, BankLoanEvolution $evolution, BankBudgetEvolution $budget): JsonResponse
    {
        $user = $this->currentUser();
        $overview = $this->calculator->overview($user);
        $indicators = $capacity->indicators($user, $overview);

        // Taux d'endettement et reste a vivre: les memes que dans la fenetre de l'accueil Banque. Les donnees des
        // prets, calculees une fois, servent aussi aux debuts et fins de pret du budget.
        $loanData = $evolution->build($user, $overview, $indicators);

        return $this->json($evolution->attachBudget($loanData, $budget->build($user, $overview, $indicators, null, $loanData)));
    }

    /** Donnees du graphique « Évolution » de la fiche d'un pret: ce pret, sa part du taux, le reste a vivre global. */
    #[Route('/loans/{publicId}/evolution', name: 'loan_evolution', requirements: ['publicId' => '[0-9A-Z]{26}'], methods: ['GET'])]
    public function loanEvolution(string $publicId, BankDebtCapacityService $capacity, BankLoanEvolution $evolution, BankBudgetEvolution $budget): JsonResponse
    {
        $user = $this->currentUser();
        $loan = $this->resolver->account($user, $publicId, true);
        if (!$loan->isLoan()) {
            throw $this->createNotFoundException();
        }
        $overview = $this->calculator->overview($user);
        $indicators = $capacity->indicators($user, $overview);

        return $this->json($evolution->attachBudget($evolution->build($user, $overview, $indicators, $loan), $budget->build($user, $overview, $indicators)));
    }

    #[Route('/loans/capacity', name: 'loan_capacity', methods: ['GET'])]
    public function capacity(Request $request, BankDebtCapacityService $capacity): Response
    {
        $user = $this->currentUser();
        $overview = $this->calculator->overview($user);
        $indicators = $capacity->indicators($user, $overview);

        $newLoan = null;
        $input = ['months' => RequestText::whole($request->query->get('months')) ?: null] + array_map(static fn (string $field): string => RequestText::of($request->query->all()[$field] ?? null), ['amount' => 'amount', 'rate' => 'rate', 'monthly' => 'monthly']);
        if ($request->query->has('simulate')) {
            try {
                $amount = BankRequestResolver::typedAmount($input['amount'], 'Montant emprunté');
                $monthly = BankRequestResolver::typedAmount($input['monthly'], 'Mensualité');
                $rate = BankRequestResolver::typedAmount($input['rate'], 'Taux annuel', signed: true, percent: true);
                if ($rate !== null && ($rate < 0 || $rate > 30)) {
                    throw new \InvalidArgumentException('Un taux annuel se situe entre 0 et 30 %.');
                }
                $newLoan = $capacity->simulateNewLoan($indicators, $overview, $amount, $input['months'], $rate, $monthly);
            } catch (\InvalidArgumentException $exception) {
                $this->addFlash('error', $exception->getMessage());
            }
        }

        // Report de la mensualite d'un pret qui se termine, vers un autre pret ou vers l'epargne.
        $active = $overview[BankLoanCalculator::STATUS_ACTIVE];
        $byId = [];
        foreach ($active as $row) {
            $byId[$row['account']->getPublicId()] = $row;
        }
        $reallocFrom = (string) $request->query->get('realloc_from', '');
        $reallocTo = (string) $request->query->get('realloc_to', '');
        $reallocation = isset($byId[$reallocFrom]) && $reallocFrom !== $reallocTo
            ? $capacity->simulateReallocation($byId[$reallocFrom], $byId[$reallocTo] ?? null)
            : null;

        return $this->render('bank/loan_capacity.html.twig', [
            'reallocation' => $reallocation,
            'reallocFrom' => $reallocFrom,
            'reallocTo' => $reallocTo,
            'overview' => $overview,
            'capacity' => $indicators,
            'releases' => $capacity->releaseCalendar($indicators, $overview),
            'trajectory' => $capacity->trajectory($overview),
            'payoffOrder' => $capacity->payoffOrder($overview),
            'newLoan' => $newLoan,
            'input' => $input,
        ]);
    }

    /** @param array<string, string> $typed saisie d'un formulaire refuse */
    #[Route('/loans/{publicId}', name: 'loan_show', requirements: ['publicId' => '[0-9A-Z]{26}'], methods: ['GET'])]
    public function show(string $publicId, Request $request, BankTransactionManager $transactionManager, BankDebtCapacityService $capacity, BankLoanStatementBook $statementBook, array $typed = []): Response
    {
        $loan = $this->resolver->account($this->currentUser(), $publicId, true);
        if (!$loan->isLoan()) {
            return $this->redirectToRoute('app_bank_account_show', ['publicId' => $publicId]);
        }
        $row = $this->calculator->describe($loan);

        $repayment = null;
        $simulated = [];
        $lumpSum = $extraMonthly = 0.0;
        try {
            foreach (['lump_sum', 'extra_monthly'] as $field) {
                $simulated[$field] = RequestText::of($request->query->all()[$field] ?? null);
            }
            $lumpSum = BankRequestResolver::typedAmount($simulated['lump_sum'], 'Versement ponctuel') ?? 0.0;
            $extraMonthly = BankRequestResolver::typedAmount($simulated['extra_monthly'], 'Supplément mensuel') ?? 0.0;
        } catch (\InvalidArgumentException $refusal) {
            $lumpSum = $extraMonthly = 0.0;
            $this->addFlash('error', $refusal->getMessage() . ' Rien n\'a été calculé.');
        }
        if ($row['status'] === BankLoanCalculator::STATUS_ACTIVE && ($lumpSum > 0 || $extraMonthly > 0)) {
            $repayment = $capacity->simulateEarlyRepayment($row, $lumpSum, $extraMonthly);
        }

        $statements = $statementBook->history($loan);

        return $this->render('bank/loan_show.html.twig', [
            'statements' => $statements,
            'rateEstimate' => $statementBook->estimateRate($loan, $statements),
            'loan' => $row,
            'impact' => $this->loanManager->deletionImpact($loan),
            'transactionManager' => $transactionManager,
            'accountManager' => $this->accountManager,
            'repayment' => $repayment,
            'simulated' => $simulated,
            'today' => new \DateTimeImmutable('today'),
            'typed' => $typed,
        ]);
    }

    /** Report d'une echeance en fin de pret (page du pret ou page de l'operation). */
    #[Route('/loans/{publicId}/postpone', name: 'loan_postpone', requirements: ['publicId' => '[0-9A-Z]{26}'], methods: ['POST'])]
    #[BankOperationsWrite]
    public function postpone(string $publicId, Request $request, BankLoanPostponer $postponer): Response
    {
        $user = $this->currentUser();
        $loan = $this->resolver->account($user, $publicId, true);
        if (!$this->isCsrfTokenValid('bank_loan_postpone_' . $loan->getPublicId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide.');
        }
        try {
            $postponement = $postponer->postpone($user, $loan, (string) $request->request->get('month'));
            $this->addFlash('success', sprintf('L\'échéance du %s est reportée en fin de prêt : rien n\'est prélevé ce mois-là, le capital ne bouge pas.', $postponement->getDate()->format('d/m/Y')));
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_bank_loan_show', ['publicId' => $loan->getPublicId()]);
    }

    #[Route('/loans/{publicId}/postpone/{postponement}/undo', name: 'loan_postpone_undo', requirements: ['publicId' => '[0-9A-Z]{26}', 'postponement' => '[0-9A-Z]{26}'], methods: ['POST'])]
    #[BankOperationsWrite]
    public function undoPostpone(string $publicId, string $postponement, Request $request, BankLoanPostponer $postponer, BankLoanPostponementRepository $postponements): Response
    {
        $user = $this->currentUser();
        $loan = $this->resolver->account($user, $publicId, true);
        $entry = $postponements->findOneForLoan($loan, $postponement) ?? throw $this->createNotFoundException('Report introuvable.');
        if (!$this->isCsrfTokenValid('bank_loan_postpone_undo_' . $entry->getPublicId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide.');
        }
        try {
            $date = $entry->getDate();
            $postponer->undo($user, $loan, $entry);
            $this->addFlash('success', sprintf('Report annulé : l\'échéance du %s est de retour.', $date->format('d/m/Y')));
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_bank_loan_show', ['publicId' => $loan->getPublicId()]);
    }

    #[Route('/loans/{publicId}/recalibrate', name: 'loan_recalibrate', methods: ['POST'])]
    #[BankOperationsWrite]
    public function recalibrate(string $publicId, Request $request): Response
    {
        $this->requireCsrf($request, 'bank_loan_recalibrate_' . $publicId);
        $user = $this->currentUser();
        $loan = $this->resolver->account($user, $publicId);
        $date = BankRequestResolver::parseDate((string) $request->request->get('date')) ?? new \DateTimeImmutable('today');

        try {
            $capital = BankRequestResolver::typedAmount($request->request->get('capital'), 'Capital restant dû', signed: true);
            if ($capital === null) {
                throw new \InvalidArgumentException('Indiquez le capital restant dû lu sur votre relevé.');
            }
            $isReference = $this->loanManager->addStatement($user, $loan, $capital, $date);
            $this->entityManager->flush();
            $this->addFlash('success', $isReference
                ? sprintf('Capital restant dû recalé à %s au %s.', FrenchNumber::money($capital), $date->format('d/m/Y'))
                : sprintf('Constat du %s ajouté à l\'historique (%s). Le capital restant dû ne change pas : un constat plus récent fait foi.', $date->format('d/m/Y'), FrenchNumber::money($capital)));
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $request->request->get('return') === 'show'
                ? $this->refusedForm($request, 'show', 'app_bank_loan_show', ['publicId' => $publicId])
                : $this->refusedForm($request, 'loans', 'app_bank_loans', more: ['loan' => $publicId]);
        }

        return $this->redirectAfterAction($request, $publicId);
    }

    #[Route('/loans/{publicId}/close', name: 'loan_close', methods: ['POST'])]
    #[BankOperationsWrite]
    public function close(string $publicId, Request $request): Response
    {
        $this->requireCsrf($request, 'bank_loan_close_' . $publicId);
        $user = $this->currentUser();
        $loan = $this->resolver->account($user, $publicId);

        try {
            $this->loanManager->close($user, $loan);
            $this->entityManager->flush();
            $this->addFlash('warning', 'Le prêt est clôturé : il rejoint les archives avec ses échéances réalisées, et ses échéances prévues sont retirées.');
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_bank_loans');
    }

    #[Route('/loans/{publicId}/delete', name: 'loan_delete', methods: ['POST'])]
    #[BankOperationsWrite]
    public function delete(string $publicId, Request $request): Response
    {
        $this->requireCsrf($request, 'bank_loan_delete_' . $publicId);
        $user = $this->currentUser();
        $loan = $this->resolver->account($user, $publicId, true);

        try {
            $impact = $this->loanManager->deletionImpact($loan);
            $this->loanManager->delete($user, $loan);
            $this->entityManager->flush();
            $this->addFlash('warning', FrenchCount::format(
                'Le prêt a été supprimé définitivement, avec %d échéance(s).%s',
                $impact['installments'],
                $impact['realized_total'] > 0 ? sprintf(' Le solde des comptes débités remonte de %s au total.', FrenchNumber::money($impact['realized_total'])) : '',
            ));
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectAfterAction($request, $publicId);
        }

        return $this->redirectToRoute('app_bank_loans');
    }

    private function redirectAfterAction(Request $request, string $publicId): Response
    {
        return $request->request->get('return') === 'show'
            ? $this->redirectToRoute('app_bank_loan_show', ['publicId' => $publicId])
            : $this->redirectToRoute('app_bank_loans');
    }

    /** Saisie groupee du taux, de l'assurance et de la date de fin de tous les prets en cours. */
    #[Route('/loans/terms', name: 'loan_terms', methods: ['GET', 'POST'])]
    #[BankOperationsWrite]
    public function terms(Request $request): Response
    {
        $user = $this->currentUser();
        $overview = $this->calculator->overview($user);
        $rows = array_merge($overview[BankLoanCalculator::STATUS_ACTIVE], $overview[BankLoanCalculator::STATUS_INCOMPLETE]);

        $typed = [];
        if ($request->isMethod('POST')) {
            $this->requireCsrf($request, 'bank_loan_terms');
            try {
                $changed = $this->loanManager->updateTerms($user, array_map(static fn (array $row) => $row['account'], $rows), $request->request->all('loans'));
                $this->entityManager->flush();
                $this->addFlash('success', $changed > 0 ? FrenchCount::format('%d prêt(s) mis à jour, {échéancier recalculé|échéanciers recalculés}.', $changed) : 'Aucun changement.');

                return $this->redirectToRoute('app_bank_loans');
            } catch (\InvalidArgumentException $exception) {
                $this->addFlash('error', $exception->getMessage());
                // Les valeurs refusees restent dans la page.
                $typed = array_map(static fn (array $row): array => array_filter($row, 'is_scalar'), array_filter($request->request->all('loans'), 'is_array'));
            }
        }

        return $this->render('bank/loan_terms.html.twig', ['rows' => $rows, 'typed' => $typed]);
    }
}
