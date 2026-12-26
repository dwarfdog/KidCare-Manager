<?php

namespace App\Controller\Bank;

use App\Entity\BankCategory;
use App\Repository\BankHouseholdMemberRepository;
use App\Repository\BankTransactionRepository;
use App\Repository\BankReportingRepository;
use App\Service\BankAccountManager;
use App\Service\BankAnalyticsService;
use App\Service\BankCategoryKeywords;
use App\Service\BankChoiceProvider;
use App\Service\BankRequestResolver;
use App\Service\RequestText;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/bank', name: 'app_bank_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class AnalyticsController extends AbstractController
{
    use BankControllerTrait;

    private const VIEWS = ['flows' => 'Revenus et dépenses', 'categories' => 'Catégories', 'compare' => 'Période contre période', 'budgets' => 'Réel contre budget'];

    private const PERIODS = ['6' => '6 mois', '12' => '12 mois', '24' => '24 mois', 'ytd' => 'Depuis janvier', 'custom' => 'Personnalisée'];

    private const COMPARE_MODES = [
        'previous_month' => 'Un mois et le mois précédent',
        'previous_year' => 'Un mois et le même mois un an plus tôt',
        'quarter' => 'Trois mois et les trois mois précédents',
        'year' => 'Douze mois et les douze mois précédents',
        'custom' => 'Deux périodes au choix',
    ];

    public function __construct(
        private readonly BankAnalyticsService $analytics,
        private readonly BankChoiceProvider $choices,
        private readonly BankRequestResolver $resolver,
        private readonly BankAccountManager $accountManager,
        private readonly EntityManagerInterface $entityManager,
        private readonly BankReportingRepository $reporting,
    ) {
    }

    #[Route('/report', name: 'report', methods: ['GET'])]
    public function report(Request $request): Response
    {
        $user = $this->currentUser();
        $today = new \DateTimeImmutable('today');
        // Par defaut: le dernier mois termine, le seul dont le bilan est definitif.
        $default = $today->modify('first day of previous month');
        $month = \DateTimeImmutable::createFromFormat('!Y-m', (string) $request->query->get('month', '')) ?: $default;
        $firstData = $this->reporting->firstRealMonth($user);
        $firstMonth = $firstData !== null ? new \DateTimeImmutable($firstData . '-01') : $today->modify('first day of this month');
        $month = max($firstMonth, min($month, $today->modify('first day of this month')));

        return $this->render('bank/report.html.twig', [
            'report' => $this->analytics->monthlyReport($user, $month, $today),
            'previous' => $month > $firstMonth ? $month->modify('-1 month') : null,
            'next' => $month < $today->modify('first day of this month') ? $month->modify('+1 month') : null,
            'families' => BankCategory::FAMILIES,
        ]);
    }

    #[Route('/categories/{publicId}/family', name: 'category_family', methods: ['POST'])]
    public function categoryFamily(string $publicId, Request $request): Response
    {
        $this->requireCsrf($request, 'bank_category_family_' . $publicId);
        $category = $this->resolver->category($this->currentUser(), $publicId);
        $family = (string) $request->request->get('family', '');
        $category->setBudgetFamily(isset(BankCategory::FAMILIES[$family]) ? $family : null);
        $this->entityManager->flush();
        $this->addFlash('success', sprintf('« %s » : %s.', $category->getName(), $category->getBudgetFamily() !== null ? 'classée en ' . BankCategory::FAMILIES[$category->getBudgetFamily()] : 'famille retirée'));

        return $this->redirectToRoute('app_bank_budget_split', array_filter(['period' => $request->request->get('period')]));
    }

    /**
     * Les deux periodes comparees, en mois entiers. La periode etudiee se termine au mois choisi
     * (par defaut le dernier mois termine).
     *
     * @return array{mode: string, month: \DateTimeImmutable, current: array{0: \DateTimeImmutable, 1: \DateTimeImmutable}, previous: array{0: \DateTimeImmutable, 1: \DateTimeImmutable}}
     */
    private function comparePeriods(Request $request): array
    {
        $today = new \DateTimeImmutable('today');
        $mode = (string) $request->query->get('mode', 'previous_month');
        if (!isset(self::COMPARE_MODES[$mode])) {
            $mode = 'previous_month';
        }
        $month = \DateTimeImmutable::createFromFormat('!Y-m', (string) $request->query->get('month', '')) ?: $today->modify('first day of previous month');
        $month = min($month, $today->modify('first day of this month'));
        $end = static fn (\DateTimeImmutable $start, int $length): \DateTimeImmutable => $start->modify('+' . ($length - 1) . ' months')->modify('last day of this month');

        if ($mode === 'custom') {
            $currentFrom = \DateTimeImmutable::createFromFormat('!Y-m', (string) $request->query->get('a_from', ''));
            $currentTo = \DateTimeImmutable::createFromFormat('!Y-m', (string) $request->query->get('a_to', ''));
            $previousFrom = \DateTimeImmutable::createFromFormat('!Y-m', (string) $request->query->get('b_from', ''));
            $previousTo = \DateTimeImmutable::createFromFormat('!Y-m', (string) $request->query->get('b_to', ''));
            if ($currentFrom && $currentTo && $previousFrom && $previousTo && $currentFrom <= $currentTo && $previousFrom <= $previousTo) {
                return ['mode' => $mode, 'month' => $currentTo, 'current' => [$currentFrom, $end($currentTo, 1)], 'previous' => [$previousFrom, $end($previousTo, 1)]];
            }
            $mode = 'previous_month';
        }

        [$length, $shift] = match ($mode) {
            'previous_year' => [1, 12],
            'quarter' => [3, 3],
            'year' => [12, 12],
            default => [1, 1],
        };
        $currentFrom = $month->modify('-' . ($length - 1) . ' months');
        $previousFrom = $currentFrom->modify('-' . $shift . ' months');

        return ['mode' => $mode, 'month' => $month, 'current' => [$currentFrom, $end($currentFrom, $length)], 'previous' => [$previousFrom, $end($previousFrom, $length)]];
    }

    #[Route('/analytics', name: 'analytics', methods: ['GET'])]
    public function analytics(Request $request, BankTransactionRepository $transactionRepository, BankHouseholdMemberRepository $memberRepository): Response
    {
        $user = $this->currentUser();
        $view = (string) $request->query->get('view', 'flows');
        if (!isset(self::VIEWS[$view])) {
            $view = 'flows';
        }

        // Comptes: tous par defaut; une selection explicite restreint l'analyse.
        $accounts = $this->choices->sortedAccounts($user);
        $requestedAccounts = RequestText::all((array) ($request->query->all()['accounts'] ?? []));
        $selectedAccounts = $requestedAccounts === [] ? $accounts : array_values(array_filter($accounts, static fn ($account): bool => in_array($account->getPublicId(), $requestedAccounts, true)));
        $accountIds = count($selectedAccounts) === count($accounts) ? null : array_map(static fn ($account): int => (int) $account->getId(), $selectedAccounts);

        $categories = $this->analytics->categoriesWithData($user);
        $requestedCategories = RequestText::all((array) ($request->query->all()['categories'] ?? []));
        $selectedCategories = array_values(array_filter($categories, static fn (BankCategory $category): bool => in_array($category->getPublicId(), $requestedCategories, true)));
        $categoryIds = array_map(static fn (BankCategory $category): int => (int) $category->getId(), $selectedCategories);
        $direction = $request->query->get('direction') === 'income' ? 'income' : 'expense';

        // Personne du foyer: "-" pour le foyer lui-meme, sinon une personne; vide pour tout le monde.
        $members = $memberRepository->findActiveForUser($user);
        $memberToken = (string) $request->query->get('member', '');
        $member = $memberToken !== '' && $memberToken !== BankChoiceProvider::HOUSEHOLD ? $memberRepository->findOneForUser($user, $memberToken) : null;
        if ($member === null && $memberToken !== BankChoiceProvider::HOUSEHOLD) {
            $memberToken = '';
        }

        [$period, $from, $to] = $this->period($request);
        // Decoupage: mois civil, ou de paie a paie quand un salaire de reference a deja ete verse.
        $periodStarts = null;
        $grain = $request->query->get('grain') === 'pay' ? 'pay' : 'month';
        $salaryStarts = $transactionRepository->salaryPeriodStarts($user);
        if ($grain === 'pay' && $salaryStarts !== []) {
            $periodStarts = $salaryStarts;
        } else {
            $grain = 'month';
        }

        $data = [];
        $compare = null;
        if ($view === 'flows') {
            $data = $this->analytics->flows($user, $from, $to, $accountIds, $periodStarts, $member?->getId(), $memberToken === BankChoiceProvider::HOUSEHOLD);
        } elseif ($view === 'categories') {
            $data = $this->analytics->stacked($user, $from, $to, $accountIds, $categoryIds, $direction, $periodStarts);
        } elseif ($view === 'compare') {
            $compare = $this->comparePeriods($request);
            $data = $this->analytics->compare($user, $compare['current'], $compare['previous'], $accountIds, $categoryIds, $direction);
        } else {
            $data = $this->analytics->budgets($user);
        }

        return $this->render('bank/analytics.html.twig', [
            'views' => self::VIEWS,
            'view' => $view,
            'periods' => self::PERIODS,
            'period' => $period,
            'from' => $from,
            'to' => $to,
            'grain' => $grain,
            'payAvailable' => $salaryStarts !== [],
            'compareModes' => self::COMPARE_MODES,
            'compare' => $compare,
            'direction' => $direction,
            'accounts' => $accounts,
            'selectedAccountIds' => array_map(static fn ($account): string => $account->getPublicId(), $selectedAccounts),
            'allAccounts' => $accountIds === null,
            'categories' => $categories,
            'selectedCategoryIds' => array_map(static fn (BankCategory $category): string => $category->getPublicId(), $selectedCategories),
            'members' => $members,
            'memberToken' => $memberToken,
            'data' => $data,
            'accountManager' => $this->accountManager,
        ]);
    }

    #[Route('/budget-split', name: 'budget_split', methods: ['GET'])]
    public function budgetSplit(Request $request): Response
    {
        $user = $this->currentUser();
        [$period, $from, $to] = $this->period($request, '6', true);
        $categoryGroups = $this->choices->groupedCategories($user);

        return $this->render('bank/budget_split.html.twig', [
            'split' => $from <= $to ? $this->analytics->familySplit($user, $from, $to) : null,
            'periods' => array_diff_key(self::PERIODS, ['custom' => true]),
            'period' => $period,
            'from' => $from,
            'to' => $to,
            'months' => $from <= $to ? count($this->analytics->months($from, $to)) : 0,
            'families' => BankCategory::FAMILIES,
            'categoryGroups' => $categoryGroups,
            'proposals' => $this->familyProposals($categoryGroups),
        ]);
    }

    /** Classe d'un coup les categories encore sans famille, selon la proposition tiree de leur nom. */
    #[Route('/budget-split/apply-families', name: 'budget_split_apply', methods: ['POST'])]
    public function applyFamilyProposals(Request $request): Response
    {
        $this->requireCsrf($request, 'bank_budget_split_apply');
        $groups = $this->choices->groupedCategories($this->currentUser());
        $proposals = $this->familyProposals($groups);
        $applied = [];
        foreach ($groups as $categories) {
            foreach ($categories as $category) {
                if (isset($proposals[$category->getPublicId()])) {
                    $category->setBudgetFamily($proposals[$category->getPublicId()]);
                    $applied[] = $category->getName();
                }
            }
        }
        $this->entityManager->flush();
        $this->addFlash('success', $applied === [] ? 'Aucune catégorie à classer.' : sprintf('%d catégorie%s classée%s : %s.', count($applied), count($applied) > 1 ? 's' : '', count($applied) > 1 ? 's' : '', implode(', ', $applied)));

        return $this->redirectToRoute('app_bank_budget_split', array_filter(['period' => $request->request->get('period')]));
    }

    /**
     * Famille proposee pour chaque categorie de depense ou neutre encore « Non classée ».
     *
     * @param array<array-key, list<BankCategory>> $groups
     *
     * @return array<string, string> publicId => famille
     */
    private function familyProposals(array $groups): array
    {
        $proposals = [];
        foreach ($groups as $categories) {
            foreach ($categories as $category) {
                if ($category->getBudgetFamily() !== null || $category->isArchived() || !in_array($category->getType(), [BankCategory::TYPE_EXPENSE, BankCategory::TYPE_NEUTRAL], true)) {
                    continue;
                }
                $family = BankCategoryKeywords::family($category->getName());
                if ($family !== null) {
                    $proposals[$category->getPublicId()] = $family;
                }
            }
        }

        return $proposals;
    }

    /**
     * Periode d'analyse, toujours en mois entiers, et jamais avant le debut du suivi: les mois
     * anterieurs a la premiere operation n'apporteraient que des colonnes vides.
     *
     * @return array{0: string, 1: \DateTimeImmutable, 2: \DateTimeImmutable}
     */
    private function period(Request $request, string $default = '12', bool $completeMonthsOnly = false): array
    {
        $today = new \DateTimeImmutable('today');
        $thisMonth = $today->modify('first day of this month');
        $end = $completeMonthsOnly ? $thisMonth->modify('-1 day') : $today;
        $anchor = $completeMonthsOnly ? $thisMonth->modify('-1 month') : $thisMonth;

        $firstDate = $this->reporting->firstRealDate($this->currentUser());
        $floor = null;
        if ($firstDate !== null) {
            // Pour des moyennes sur mois termines, le mois ou le suivi a commence ne compte que s'il est entier.
            $floor = $completeMonthsOnly && $firstDate->format('j') !== '1' ? $firstDate->modify('first day of next month') : $firstDate->modify('first day of this month');
        }
        $clamp = static fn (\DateTimeImmutable $from): \DateTimeImmutable => $floor !== null && $from < $floor ? $floor : $from;

        $period = (string) $request->query->get('period', $default);
        if ($period === 'custom') {
            $from = $this->resolver->nullableDate($request, 'from');
            $to = $this->resolver->nullableDate($request, 'to');
            if ($from !== null && $to !== null && $from <= $to) {
                return ['custom', $clamp($from->modify('first day of this month')), min($to->modify('last day of this month'), $today)];
            }
            $period = $default;
        }

        if ($period === 'ytd') {
            return ['ytd', $clamp($anchor->setDate((int) $anchor->format('Y'), 1, 1)), $end];
        }

        $months = in_array($period, ['6', '12', '24'], true) ? (int) $period : (int) $default;

        return [(string) $months, $clamp($anchor->modify('-' . ($months - 1) . ' months')), $end];
    }
}
