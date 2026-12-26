<?php

namespace App\Controller;

use App\Entity\User;
use App\Repository\BankAccountRepository;
use App\Repository\CourseStoreRepository;
use App\Service\BankAccountManager;
use App\Service\Course\CourseCatalog;
use App\Service\Course\CourseStoreManager;
use App\Service\KidCareContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Recherche rapide (Ctrl+K): la liste des elements a ouvrir directement (comptes, nounous, produits, magasins). Les
 * noms sont chiffres en base: ils sont dechiffres ici une fois, et la fenetre de recherche filtre ensuite sans retour
 * au serveur. Rien ne sort du compte de l'utilisateur connecte.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class QuickSearchController extends AbstractController
{
    #[Route('/search/index', name: 'app_quick_search_index', methods: ['GET'])]
    public function index(
        BankAccountRepository $accounts,
        BankAccountManager $accountManager,
        KidCareContext $kidCare,
        CourseCatalog $catalog,
        CourseStoreRepository $stores,
        CourseStoreManager $storeManager,
    ): JsonResponse {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $entries = [];
        foreach ($accounts->findActiveForUser($user) as $account) {
            $entries[] = ['label' => $accountManager->displayName($account), 'group' => 'Comptes bancaires', 'icon' => 'building-columns', 'url' => $this->generateUrl('app_bank_account_show', ['publicId' => $account->getPublicId()])];
        }
        foreach ($kidCare->nannies($user) as $nanny) {
            $entries[] = ['label' => $nanny->getFullName(), 'group' => 'Nounous', 'icon' => 'user', 'url' => $this->generateUrl('app_nanny_show', ['publicId' => $nanny->getPublicId()])];
        }
        foreach ($stores->findActiveForUser($user) as $store) {
            $entries[] = ['label' => $storeManager->name($store), 'group' => 'Magasins', 'icon' => 'shop', 'url' => $this->generateUrl('app_courses_store_show', ['publicId' => $store->getPublicId()])];
        }
        foreach ($catalog->clientData($user)['items'] as $item) {
            $entries[] = ['label' => (string) $item['name'], 'group' => 'Types de produit et articles', 'icon' => 'basket-shopping', 'url' => $this->generateUrl('app_courses_card', ['key' => $item['key']]), 'keywords' => implode(' ', $item['aliases'] ?? [])];
        }

        $response = new JsonResponse(['entries' => $entries]);
        // Donnees personnelles: jamais en cache partage, et la fenetre ne les garde que quelques minutes.
        $response->setPrivate();
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
