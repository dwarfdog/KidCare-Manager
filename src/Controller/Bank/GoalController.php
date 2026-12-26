<?php

namespace App\Controller\Bank;

use App\Entity\BankGoal;
use App\Form\BankGoalType;
use App\Repository\BankGoalRepository;
use App\Service\BankAccountManager;
use App\Service\BankChoiceProvider;
use App\Service\BankGoalCalculator;
use App\Repository\BankTransactionRepository;
use App\Service\BankOperationsWrite;
use App\Service\BankRequestResolver;
use App\Service\BankSavingsConverter;
use App\Service\BankTransactionManager;
use App\Service\BankSavingsService;
use App\Service\FrenchCount;
use App\Service\RequestText;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/bank', name: 'app_bank_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class GoalController extends AbstractController
{
    use BankControllerTrait;

    public function __construct(
        private readonly BankChoiceProvider $choices,
        private readonly BankGoalRepository $goalRepository,
        private readonly BankGoalCalculator $goalCalculator,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('/goals', name: 'goals', methods: ['GET', 'POST'])]
    public function goals(Request $request, BankAccountManager $accountManager, BankSavingsService $savings): Response
    {
        $user = $this->currentUser();
        $goal = (new BankGoal())->setUser($user);
        $form = $this->createForm(BankGoalType::class, $goal, ['account_choices' => $this->choices->goalAccounts($user), 'rule_choices' => $this->choices->recurringRules($user)]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->entityManager->persist($goal);
            $this->goalCalculator->syncStatuses([$goal]);
            $this->entityManager->flush();
            $this->addFlash('success', 'Objectif créé.');

            return $this->redirectToRoute('app_bank_goals');
        }

        $overview = $savings->overview($user);

        return $this->render('bank/goals.html.twig', [
            'goalRows' => $savings->goalRows($this->goalRepository->findActiveForUser($user), $overview),
            'savings' => $overview,
            'form' => $form,
            'accountManager' => $accountManager,
        ]);
    }

    #[Route('/goals/{publicId}/edit', name: 'goal_edit', methods: ['GET', 'POST'])]
    public function goalEdit(string $publicId, Request $request): Response
    {
        $goal = $this->goal($publicId);
        $form = $this->createForm(BankGoalType::class, $goal, ['account_choices' => $this->choices->goalAccounts($this->currentUser(), $goal->getLinkedAccount()), 'rule_choices' => $this->choices->recurringRules($this->currentUser(), $goal->getLinkedRule())]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->goalCalculator->syncStatuses([$goal]);
            $this->entityManager->flush();
            $this->addFlash('success', 'Objectif modifié.');

            return $this->redirectToRoute('app_bank_goals');
        }

        return $this->render('bank/goal_form.html.twig', ['title' => 'Modifier l\'objectif', 'form' => $form]);
    }

    #[Route('/goals/{publicId}/archive', name: 'goal_archive', methods: ['POST'])]
    public function goalArchive(string $publicId, Request $request): Response
    {
        $this->requireCsrf($request, 'bank_goal_archive_' . $publicId);
        $this->goal($publicId)->setStatus(BankGoal::STATUS_ARCHIVED);
        $this->entityManager->flush();
        $this->addFlash('warning', 'Objectif archivé.');

        return $this->redirectToRoute('app_bank_goals');
    }

    private function goal(string $publicId): BankGoal
    {
        $goal = $this->goalRepository->findOneForUserByPublicId($this->currentUser(), $publicId);
        if (!$goal instanceof BankGoal || $goal->getStatus() === BankGoal::STATUS_ARCHIVED) {
            throw $this->createNotFoundException();
        }

        return $goal;
    }

    /**
     * Epargne deja saisie comme depense: la transformer en virements vers un livret.
     * L'utilisateur choisit la categorie a examiner, coche les operations et designe le livret.
     */
    #[Route('/savings/convert', name: 'savings_convert', methods: ['GET', 'POST'])]
    #[BankOperationsWrite]
    public function savingsConvert(Request $request, BankRequestResolver $resolver, BankTransactionRepository $transactionRepository, BankTransactionManager $transactionManager, BankSavingsConverter $converter, BankAccountManager $accountManager): Response
    {
        $user = $this->currentUser();
        $category = $resolver->categoryFromQuery($user, $request, 'category');
        $accounts = $this->choices->sortedAccounts($user);

        $typed = null;

        if ($request->isMethod('POST')) {
            $this->requireCsrf($request, 'bank_savings_convert');
            try {
                $target = $resolver->account($user, (string) $request->request->get('target'));
                $ids = array_values(array_filter(RequestText::all($request->request->all('ids'))));
                $transactions = $transactionRepository->findByPublicIds($user, array_slice($ids, 0, 500));
                if ($transactions === []) {
                    throw new \InvalidArgumentException('Cochez au moins une opération à transformer.');
                }
                $result = $converter->convert($user, $transactions, $target, $request->request->getBoolean('keep_balance'), $request->request->getBoolean('update_rules'));
                $this->entityManager->flush();
                $this->addFlash($result['converted'] > 0 ? 'success' : 'info', FrenchCount::format(
                    '%d opération(s) transformée(s) en virement vers « %s »%s%s.',
                    $result['converted'],
                    $accountManager->displayName($target),
                    $result['rules'] > 0 ? FrenchCount::format(' ; %d récurrence(s) {versera|verseront} désormais sur ce compte', $result['rules']) : '',
                    $result['skipped'] > 0 ? FrenchCount::format(' ; %d ignorée(s)', $result['skipped']) : '',
                ));
                foreach ($result['reasons'] as $reason) {
                    $this->addFlash('warning', $reason);
                }

                return $this->redirectToRoute('app_bank_savings_convert', array_filter(['category' => $category?->getPublicId()]));
            } catch (\InvalidArgumentException $exception) {
                // Refus: rien n'a change, la page revient avec les cases et le compte choisis.
                $this->addFlash('error', $exception->getMessage());
                $typed = array_filter($request->request->all(), 'is_scalar') + ['ids' => array_filter($request->request->all('ids'), 'is_scalar')];
            }
        }

        $rows = [];
        if ($category !== null) {
            foreach ($transactionRepository->findConvertibleForCategory($user, $category) as $transaction) {
                $rows[] = ['transaction' => $transaction, 'label' => $transactionManager->label($transaction)];
            }
        }

        return $this->render('bank/savings_convert.html.twig', [
            'category' => $category,
            'categoryGroups' => $this->choices->groupedCategories($user),
            'rows' => $rows,
            'savingsAccounts' => array_values(array_filter($accounts, static fn ($account): bool => $account->isSavings())),
            'accounts' => $accounts,
            'accountManager' => $accountManager,
            'typed' => $typed,
        ]);
    }
}
