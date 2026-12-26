<?php

namespace App\Controller;

use App\Repository\BankAccountRepository;
use App\Repository\BankAssetRepository;
use App\Repository\BankAttachmentRepository;
use App\Repository\BankBudgetRepository;
use App\Repository\BankCategoryRepository;
use App\Repository\BankCategoryRuleRepository;
use App\Repository\BankGoalRepository;
use App\Repository\BankAnticipatedChargeRepository;
use App\Repository\BankRecurringRuleRepository;
use App\Repository\BankSimulationRepository;
use App\Repository\BankTransactionRepository;
use App\Repository\CareAbsenceRepository;
use App\Repository\CareRepository;
use App\Repository\CareTemplateRepository;
use App\Repository\CourseProductRepository;
use App\Repository\CourseReceiptRepository;
use App\Repository\CourseShoppingListRepository;
use App\Repository\CourseStoreRepository;
use App\Repository\NannyAssignmentRepository;
use App\Repository\NannyDocumentRepository;
use App\Repository\NannyRateRepository;
use App\Service\BankAccountManager;
use App\Service\BankAttachmentManager;
use App\Service\BankEncryptionService;
use App\Service\BankTransactionManager;
use App\Service\Course\CourseProductManager;
use App\Service\Course\CourseStoreManager;
use App\Service\NannyDocumentManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Archives du foyer: memoire en lecture seule de tout ce qui a ete archive.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ArchiveController extends AbstractController
{
    #[Route('/archives', name: 'app_archives', methods: ['GET'])]
    public function index(
        BankAccountRepository $accounts,
        BankTransactionRepository $transactions,
        BankRecurringRuleRepository $recurring,
        BankAnticipatedChargeRepository $anticipated,
        BankCategoryRepository $categories,
        BankBudgetRepository $budgets,
        BankGoalRepository $goals,
        BankAttachmentRepository $attachments,
        BankCategoryRuleRepository $rules,
        BankSimulationRepository $simulations,
        BankAssetRepository $assets,
        CareRepository $cares,
        CareAbsenceRepository $absences,
        CareTemplateRepository $templates,
        NannyRateRepository $rates,
        NannyDocumentRepository $documents,
        NannyAssignmentRepository $assignments,
        CourseReceiptRepository $courseReceipts,
        CourseStoreRepository $courseStores,
        CourseProductRepository $courseProducts,
        CourseShoppingListRepository $courseShoppingLists,
        BankAccountManager $accountManager,
        BankTransactionManager $transactionManager,
        BankAttachmentManager $attachmentManager,
        NannyDocumentManager $documentManager,
        CourseStoreManager $courseStoreManager,
        CourseProductManager $courseProductManager,
        BankEncryptionService $encryption,
    ): Response {
        $user = $this->getUser();

        $archivedTransactions = $transactions->findArchivedForUser($user);

        // Rangees par espace. « limits »: listes limitees aux plus recentes (le nombre affiche le dit).
        return $this->render('archives/index.html.twig', ['spaces' => [
            'Banque' => [
            'Comptes bancaires' => $accounts->findArchivedForUser($user),
            'Opérations bancaires' => $archivedTransactions,
            'Récurrences' => $recurring->findFilteredForUser($user, ['active' => false]),
            'Charges anticipées' => $anticipated->findStoppedForUser($user),
            'Catégories' => $categories->findArchivedForUser($user),
            'Budgets' => $budgets->findArchivedForUser($user),
            'Objectifs' => $goals->findArchivedForUser($user),
            'Pièces jointes bancaires' => $attachments->findArchivedForUser($user),
            'Règles de catégorisation' => $rules->findArchivedForUser($user),
            'Simulations' => $simulations->findArchivedForUser($user),
            'Actifs et dettes' => $assets->findArchivedForUser($user),
            ],
            'Nounou' => [
            'Nounous détachées' => $assignments->findDetachedForUser($user),
            'Gardes' => $cares->findArchivedForUser($user),
            'Indisponibilités' => $absences->findArchivedForUser($user),
            'Modèles de garde' => $templates->findArchivedForUser($user),
            'Tarifs nounou' => $rates->findArchivedForUser($user),
            'Documents privés' => $documents->findArchivedForUser($user),
            ],
            'Courses' => [
            'Tickets de courses' => $courseReceipts->findArchivedForUser($user),
            'Magasins' => $courseStores->findArchivedForUser($user),
            'Articles' => $courseProducts->findArchivedForUser($user),
            'Listes de courses' => $courseShoppingLists->findArchivedForUser($user),
            ],
        ],
            'limits' => ['Opérations bancaires' => 200, 'Règles de catégorisation' => 200, 'Gardes' => 200, 'Indisponibilités' => 200, 'Documents privés' => 200],
            'transactionFiles' => $attachments->namesByTransaction($user, $archivedTransactions),
            'accountManager' => $accountManager,
            'transactionManager' => $transactionManager,
            'attachmentManager' => $attachmentManager,
            'documentManager' => $documentManager,
            'courseStoreManager' => $courseStoreManager,
            'courseProductManager' => $courseProductManager,
            'encryption' => $encryption,
        ]);
    }
}
