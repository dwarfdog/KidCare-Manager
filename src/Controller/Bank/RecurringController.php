<?php

namespace App\Controller\Bank;

use App\Entity\BankRecurringRule;
use App\Entity\BankTransaction;
use App\Form\BankRecurringRuleType;
use App\Repository\BankRecurringRuleRepository;
use App\Service\BankChoiceProvider;
use App\Service\BankFixedChargesService;
use App\Service\BankOperationsWrite;
use App\Service\BankRecurringRuleManager;
use App\Service\BankRequestResolver;
use App\Service\FrenchCount;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/bank', name: 'app_bank_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class RecurringController extends AbstractController
{
    use BankControllerTrait;

    public function __construct(
        private readonly BankRequestResolver $resolver,
        private readonly BankChoiceProvider $choices,
        private readonly BankRecurringRuleManager $ruleManager,
        private readonly BankRecurringRuleRepository $ruleRepository,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('/recurring', name: 'recurring', methods: ['GET', 'POST'])]
    #[BankOperationsWrite]
    public function recurring(Request $request, BankFixedChargesService $fixedCharges): Response
    {
        $user = $this->currentUser();
        $form = $this->createForm(BankRecurringRuleType::class, [
            'startDate' => new \DateTime('today'),
            'type' => BankTransaction::TYPE_EXPENSE,
            'frequency' => BankRecurringRule::FREQUENCY_MONTHLY,
            'periodAttachment' => BankRecurringRule::ATTACHMENT_CURRENT,
        ], [
            'account_choices' => $this->choices->accounts($user),
            'category_choices' => $this->choices->categories($user),
            'member_choices' => $this->choices->members($user),
            'allow_catch_up' => true,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            try {
                $result = $this->ruleManager->create($user, $data, (bool) ($data['catchUp'] ?? false));
                $this->addFlash('success', FrenchCount::format('Récurrence créée : %d opération(s) générée(s).', $result['created']));

                return $this->redirectToRoute('app_bank_recurring');
            } catch (\InvalidArgumentException $exception) {
                $form->addError(new FormError($exception->getMessage()));
            }
        }

        // Seules les recurrences actives sont listees ici; les desactivees sont dans les Archives.
        $direction = (string) $request->query->get('direction', '');
        $filters = [
            'account' => $this->resolver->accountFromQuery($user, $request, 'account'),
            'category' => $this->resolver->categoryFromQuery($user, $request, 'category'),
            'direction' => in_array($direction, ['income', 'expense'], true) ? $direction : null,
        ];

        return $this->render('bank/recurring.html.twig', [
            'charges' => $fixedCharges->overview($user, $filters),
            'form' => $form,
            'showForm' => $form->isSubmitted(),
            'accounts' => $this->choices->accounts($user),
            'categoryGroups' => $this->choices->groupedCategories($user),
            'filters' => [
                'account' => $filters['account']?->getPublicId() ?? '',
                'category' => $filters['category']?->getPublicId() ?? '',
                'direction' => $filters['direction'] ?? '',
            ],
        ]);
    }

    #[Route('/recurring/{publicId}/edit', name: 'recurring_edit', methods: ['GET', 'POST'])]
    #[BankOperationsWrite]
    public function recurringEdit(string $publicId, Request $request): Response
    {
        $user = $this->currentUser();
        $rule = $this->rule($publicId);
        $form = $this->createForm(BankRecurringRuleType::class, [
            'account' => $rule->getAccount(),
            'category' => $rule->getCategory(),
            'type' => $rule->isIncome() ? BankTransaction::TYPE_INCOME : BankTransaction::TYPE_EXPENSE,
            'label' => $this->ruleManager->label($rule),
            'amount' => abs($rule->getAmount()),
            'frequency' => $rule->getFrequency(),
            'member' => $rule->getMember(),
            'transferAccount' => $rule->getTransferAccount(),
            'startDate' => $rule->getStartDate(),
            'endDate' => $rule->getEndDate(),
            'isSalaryReference' => $rule->isSalaryReference(),
            'periodAttachment' => $rule->getPeriodAttachment(),
        ], [
            'account_choices' => $this->choices->accounts($user, $rule->getAccount()),
            'category_choices' => $this->choices->categories($user, null, $rule->getCategory()),
            'keeps_initial_category' => true,
            'member_choices' => $this->choices->members($user),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $result = $this->ruleManager->update($user, $rule, $form->getData());
                $this->addFlash('success', FrenchCount::format(
                    'Récurrence modifiée : %d prévision(s) remplacée(s), %d générée(s)%s. Les opérations déjà réalisées ne changent pas.',
                    $result['replaced'],
                    $result['created'],
                    $result['kept'] > 0 ? FrenchCount::format(', %d prévision(s) retouchée(s) à la main conservée(s)', $result['kept']) : '',
                ));

                return $this->redirectToRoute('app_bank_recurring');
            } catch (\InvalidArgumentException $exception) {
                $form->addError(new FormError($exception->getMessage()));
                $this->entityManager->refresh($rule);
            }
        }

        return $this->render('bank/recurring_form.html.twig', ['title' => 'Modifier la récurrence', 'form' => $form, 'rule' => $rule]);
    }

    #[Route('/recurring/{publicId}/deactivate', name: 'recurring_deactivate', methods: ['POST'])]
    #[BankOperationsWrite]
    public function recurringDeactivate(string $publicId, Request $request): Response
    {
        $this->requireCsrf($request, 'bank_recurring_deactivate_' . $publicId);
        $removed = $this->ruleManager->deactivate($this->currentUser(), $this->rule($publicId));
        $this->entityManager->flush();
        $this->addFlash('warning', FrenchCount::format('Récurrence désactivée : %d opération(s) prévue(s) retirée(s). Les opérations réalisées sont conservées ; la récurrence est dans les Archives.', $removed));

        return $this->redirectToRoute('app_bank_recurring');
    }

    private function rule(string $publicId): BankRecurringRule
    {
        $rule = $this->ruleRepository->findOneForUserByPublicId($this->currentUser(), $publicId);
        if (!$rule instanceof BankRecurringRule || !$rule->isActive()) {
            throw $this->createNotFoundException();
        }

        return $rule;
    }
}
