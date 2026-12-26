<?php

namespace App\Controller\Bank;

use App\Entity\BankBudget;
use App\Form\BankBudgetType;
use App\Repository\BankBudgetRepository;
use App\Service\BankBudgetCalculator;
use App\Service\BankBudgetSuggester;
use App\Service\BankRequestResolver;
use App\Repository\BankCategoryRepository;
use App\Service\BankChoiceProvider;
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
final class BudgetController extends AbstractController
{
    use BankControllerTrait;

    public function __construct(
        private readonly BankChoiceProvider $choices,
        private readonly BankBudgetRepository $budgetRepository,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** @param array<string, mixed> $typed montants proposes refuses: selected et amounts, tels que saisis */
    #[Route('/budgets', name: 'budgets', methods: ['GET', 'POST'])]
    public function budgets(Request $request, BankBudgetCalculator $budgetCalculator, BankBudgetSuggester $suggester, array $typed = []): Response
    {
        $user = $this->currentUser();
        $budget = (new BankBudget())->setUser($user);
        // Un budget plafonne des depenses: seules les categories de depense sont proposees.
        $form = $this->createForm(BankBudgetType::class, $budget, ['category_choices' => $this->choices->expenseCategories($user)]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->entityManager->persist($budget);
            $this->entityManager->flush();
            $this->addFlash('success', 'Budget créé.');

            return $this->redirectToRoute('app_bank_budgets');
        }

        return $this->render('bank/budgets.html.twig', [
            'budgetRows' => $budgetCalculator->rows($user),
            'form' => $form,
            'suggestions' => $suggester->suggestions($user),
            'typed' => $typed,
        ]);
    }

    #[Route('/budgets/{publicId}/edit', name: 'budget_edit', methods: ['GET', 'POST'])]
    public function budgetEdit(string $publicId, Request $request): Response
    {
        $user = $this->currentUser();
        $budget = $this->budget($publicId);
        $form = $this->createForm(BankBudgetType::class, $budget, ['category_choices' => $this->choices->expenseCategories($user, $budget->getCategory())]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->entityManager->flush();
            $this->addFlash('success', 'Budget modifié.');

            return $this->redirectToRoute('app_bank_budgets');
        }

        return $this->render('bank/budget_form.html.twig', ['title' => 'Modifier le budget', 'form' => $form]);
    }

    #[Route('/budgets/{publicId}/archive', name: 'budget_archive', methods: ['POST'])]
    public function budgetArchive(string $publicId, Request $request): Response
    {
        $this->requireCsrf($request, 'bank_budget_archive_' . $publicId);
        $this->budget($publicId)->archive();
        $this->entityManager->flush();
        $this->addFlash('warning', 'Budget archivé.');

        return $this->redirectToRoute('app_bank_budgets');
    }

    private function budget(string $publicId): BankBudget
    {
        $budget = $this->budgetRepository->findOneForUserByPublicId($this->currentUser(), $publicId);
        if (!$budget instanceof BankBudget || $budget->isArchived()) {
            throw $this->createNotFoundException();
        }

        return $budget;
    }

    /** Cree d'un coup les budgets mensuels proposes, avec les montants valides (ou corriges) par l'utilisateur. */
    #[Route('/budgets/suggested', name: 'budgets_suggested', methods: ['POST'])]
    public function budgetsSuggested(Request $request, BankBudgetSuggester $suggester, BankCategoryRepository $categoryRepository): Response
    {
        $this->requireCsrf($request, 'bank_budgets_suggested');
        $user = $this->currentUser();
        $amounts = RequestText::all($request->request->all('amounts'));
        $selected = RequestText::all($request->request->all('selected'));
        $created = 0;
        $refused = [];
        foreach ($suggester->suggestions($user)['rows'] as $row) {
            $id = $row['category']->getPublicId();
            if (!in_array($id, $selected, true)) {
                continue;
            }
            $amount = BankRequestResolver::parseAmount($amounts[$id] ?? null);
            if ($amount === null || $amount < 0.005) {
                $refused[$id] = sprintf('%s (« %s »)', $row['category']->getName(), mb_substr(trim($amounts[$id] ?? ''), 0, 40));
                continue;
            }
            $this->entityManager->persist((new BankBudget())->setUser($user)->setCategory($row['category'])->setPeriodType(BankBudget::PERIOD_MONTH)->setAmount($amount));
            ++$created;
        }
        $this->entityManager->flush();
        if ($created > 0 || $refused === []) {
            $this->addFlash($created > 0 ? 'success' : 'warning', $created > 0 ? FrenchCount::format('%d budget(s) mensuel(s) créé(s).', $created) : 'Aucun budget coché.');
        }
        if ($refused !== []) {
            $this->addFlash('error', (count($refused) > 1 ? count($refused) . ' budgets cochés n\'ont pas été créés' : '1 budget coché n\'a pas été créé') . ' : ' . implode(', ', $refused) . '. Indiquez un montant plus grand que zéro, par exemple 85,50.');

            return $this->refusedForm($request, 'budgets', 'app_bank_budgets', more: ['selected' => array_keys($refused), 'amounts' => $amounts]);
        }

        return $this->redirectToRoute('app_bank_budgets');
    }
}
