<?php

namespace App\Controller\Bank;

use App\Entity\BankCategory;
use App\Entity\BankCategoryRule;
use App\Form\BankCategoryType;
use App\Repository\BankCategoryRepository;
use App\Repository\BankCategoryRuleRepository;
use App\Repository\CourseCategoryRepository;
use App\Service\BankAccountManager;
use App\Service\BankCategoryRuleMatcher;
use App\Service\BankChoiceProvider;
use App\Service\BankRequestResolver;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/bank', name: 'app_bank_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class CategoryController extends AbstractController
{
    use BankControllerTrait;

    public function __construct(
        private readonly BankRequestResolver $resolver,
        private readonly BankChoiceProvider $choices,
        private readonly BankCategoryRepository $categoryRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly CourseCategoryRepository $courseCategories,
    ) {
    }

    #[Route('/categories', name: 'categories', methods: ['GET', 'POST'])]
    public function categories(Request $request): Response
    {
        $user = $this->currentUser();
        $category = (new BankCategory())->setUser($user)->setColor('#0f766e')->setIcon('tag');
        $form = $this->createForm(BankCategoryType::class, $category);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->entityManager->persist($category);
            $this->entityManager->flush();
            $this->addFlash('success', 'Catégorie créée.');

            return $this->redirectToRoute('app_bank_categories');
        }

        return $this->render('bank/categories.html.twig', [
            'categoryGroups' => $this->choices->groupedCategories($user),
            'analyticsCategoryIds' => array_map(static fn (BankCategory $item): string => $item->getPublicId(), $this->categoryRepository->findActiveWithRealDataForUser($user)),
            // Les familles des Courses que porte chaque categorie: nommees avant un archivage (decision du 04/12/2026).
            'courseFamilies' => $this->courseCategories->namesByBankCategory($user),
            'form' => $form,
        ]);
    }

    #[Route('/categories/{publicId}/edit', name: 'category_edit', methods: ['GET', 'POST'])]
    public function categoryEdit(string $publicId, Request $request): Response
    {
        $category = $this->resolver->category($this->currentUser(), $publicId);
        $form = $this->createForm(BankCategoryType::class, $category);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->entityManager->flush();
            $this->addFlash('success', 'Catégorie modifiée.');

            return $this->redirectToRoute('app_bank_categories');
        }

        return $this->render('bank/form.html.twig', ['title' => 'Modifier la catégorie', 'form' => $form, 'cancel' => $this->generateUrl('app_bank_categories')]);
    }

    #[Route('/categories/{publicId}/archive', name: 'category_archive', methods: ['POST'])]
    public function categoryArchive(string $publicId, Request $request): Response
    {
        $this->requireCsrf($request, 'bank_category_archive_' . $publicId);
        $category = $this->resolver->category($this->currentUser(), $publicId);
        $families = $this->courseCategories->namesByBankCategory($this->currentUser())[(int) $category->getId()] ?? [];
        $category->archive();
        $this->entityManager->flush();
        $this->addFlash('warning', 'Catégorie archivée. Les opérations qui la portent la conservent.' . ($families === [] ? '' : sprintf(
            ' Attention : %s des Courses %s rattachée%s : un ticket qui en contient ne pourra plus être confirmé tant que ce rattachement n\'est pas changé (Courses, « Familles et sous-catégories »).',
            count($families) > 1 ? 'les familles' : 'la famille',
            implode(', ', array_map(static fn (string $name): string => '« ' . $name . ' »', $families)) . (count($families) > 1 ? ' y sont' : ' y est'),
            count($families) > 1 ? 's' : '',
        )));

        return $this->redirectToRoute('app_bank_categories');
    }

    #[Route('/category-rules', name: 'category_rules', methods: ['GET', 'POST'])]
    public function rules(Request $request, BankCategoryRuleRepository $ruleRepository, BankAccountManager $accountManager, BankCategoryRuleMatcher $matcher): Response
    {
        $user = $this->currentUser();
        if ($request->isMethod('POST')) {
            $this->requireCsrf($request, 'bank_rule_create');
            try {
                $category = $this->resolver->category($user, (string) $request->request->get('category'));
                $accountId = (string) $request->request->get('account', '');
                $account = $accountId !== '' ? $this->resolver->account($user, $accountId) : null;
                if ($account?->isLoan()) {
                    throw new \InvalidArgumentException('Une règle ne peut pas viser un compte de prêt.');
                }

                $matchType = (string) $request->request->get('match_type');
                $pattern = trim((string) $request->request->get('pattern'));
                if (!in_array($matchType, BankCategoryRule::MATCH_TYPES, true)) {
                    throw new \InvalidArgumentException('Type de correspondance inconnu.');
                }
                $matcher->assertValidPattern($matchType, $pattern);

                $minimum = BankRequestResolver::parseAmount($request->request->get('minimum_amount'));
                $maximum = BankRequestResolver::parseAmount($request->request->get('maximum_amount'));
                if ($minimum !== null && $maximum !== null && $minimum > $maximum) {
                    throw new \InvalidArgumentException('Le montant minimum dépasse le montant maximum.');
                }

                $rule = (new BankCategoryRule())
                    ->setUser($user)
                    ->setCategory($category)
                    ->setAccount($account)
                    ->setMatchType($matchType)
                    ->setPattern($pattern)
                    ->setMinimumAmount($minimum)
                    ->setMaximumAmount($maximum)
                    ->setPriority(max(0, min(1000, $request->request->getInt('priority', 100))));
                $this->entityManager->persist($rule);
                $this->entityManager->flush();
                $this->addFlash('success', 'Règle enregistrée.');

                return $this->redirectToRoute('app_bank_category_rules');
            } catch (\InvalidArgumentException $exception) {
                $this->addFlash('error', $exception->getMessage());
            } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {
                $this->addFlash('error', 'Catégorie ou compte invalide.');
            }
        }

        return $this->render('bank/category_rules.html.twig', [
            'rules' => $ruleRepository->findAllForUser($user),
            'accounts' => $this->choices->accounts($user),
            'categoryGroups' => $this->choices->groupedCategories($user),
            'accountManager' => $accountManager,
            'matchTypes' => BankCategoryRule::MATCH_LABELS,
        ]);
    }

    #[Route('/category-rules/{publicId}/archive', name: 'category_rule_archive', methods: ['POST'])]
    public function ruleArchive(string $publicId, Request $request, BankCategoryRuleRepository $ruleRepository): Response
    {
        $this->requireCsrf($request, 'bank_rule_archive_' . $publicId);
        $rule = $ruleRepository->findOneForUser($this->currentUser(), $publicId);
        if ($rule === null) {
            throw $this->createNotFoundException();
        }
        $rule->archive();
        $this->entityManager->flush();
        $this->addFlash('warning', 'Règle archivée.');

        return $this->redirectToRoute('app_bank_category_rules');
    }
}
