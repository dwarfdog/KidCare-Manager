<?php

namespace App\Controller\Bank;

use App\Repository\BankGoalRepository;
use App\Repository\BankTransactionRepository;
use App\Service\BankAccountManager;
use App\Service\BankBudgetCalculator;
use App\Model\BankTransactionListCriteria;
use App\Repository\BankReportingRepository;
use App\Service\BankDashboardSynchronizer;
use App\Service\BankForecastService;
use App\Service\BankGoalCalculator;
use App\Service\BankStatisticsService;
use App\Service\BankTransactionManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/bank', name: 'app_bank_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class DashboardController extends AbstractController
{
    use BankControllerTrait;

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(
        BankDashboardSynchronizer $synchronizer,
        BankTransactionManager $transactionManager,
        BankStatisticsService $statistics,
        BankTransactionRepository $transactionRepository,
        BankBudgetCalculator $budgetCalculator,
        BankGoalRepository $goalRepository,
        BankGoalCalculator $goalCalculator,
        BankAccountManager $accountManager,
        BankForecastService $forecast,
        BankReportingRepository $reporting,
    ): Response {
        $user = $this->currentUser();
        // Secours de la tache quotidienne: sans rien a generer, cet appel ne fait que lire.
        $synchronizer->synchronize($user);

        $dashboard = $statistics->dashboard($user);
        $today = $dashboard['today'];
        // Rythme de depense: les depenses courantes depuis la derniere paie, rapportees au nombre de jours ecoules.
        $periodStart = $statistics->previousSalaryDate($user, $today) ?? $dashboard['month_start'];
        $daysElapsed = max(1, (int) $periodStart->diff($today)->days + 1);
        $spendableIds = array_map(static fn ($account): int => (int) $account->getId(), $forecast->spendableAccounts($user));
        $spent = $reporting->irregularTotals($user, $periodStart, $today, $spendableIds)['expense'];

        return $this->render('bank/index.html.twig', [
            'dashboard' => $dashboard,
            'pace' => ['start' => $periodStart, 'days' => $daysElapsed, 'spent' => $spent, 'per_day' => round($spent / $daysElapsed, 2)],
            'lowBalanceWarnings' => $forecast->lowBalanceWarnings($user, 30, $today),
            'uncategorizedCount' => count($transactionRepository->findAllForUser($user, new BankTransactionListCriteria(uncategorized: true, status: BankTransactionListCriteria::STATUS_REAL))),
            'recentTransactions' => $transactionRepository->findRecentForUser($user, 12),
            'budgetRows' => $budgetCalculator->rows($user),
            'goalRows' => $goalCalculator->rows($goalRepository->findActiveForUser($user)),
            'transactionManager' => $transactionManager,
            'accountManager' => $accountManager,
        ]);
    }

    #[Route('/archives', name: 'archives', methods: ['GET'])]
    public function archives(): Response
    {
        return $this->redirectToRoute('app_archives', [], Response::HTTP_MOVED_PERMANENTLY);
    }
}
