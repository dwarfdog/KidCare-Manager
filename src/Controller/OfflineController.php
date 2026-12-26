<?php

namespace App\Controller;

use App\Entity\User;
use App\Service\OfflineManifest;
use App\Twig\AppNavigationExtension;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * L'application sans reseau, cote serveur (le reste est dans public/sw.js et assets/lib/network.js):
 *  - /offline: l'ecran « Hors ligne » (suivi de la synchronisation de l'appareil, « Synchroniser maintenant »,
 *    « Vider cet appareil »). Le service worker le montre aussi a la place d'une page qui n'a pas ete gardee;
 *  - /offline/manifest: la liste des adresses a garder (App\Service\OfflineManifest);
 *  - /offline/ping: la requete qui dit si le serveur repond et si la session vaut encore (204), ou si elle a
 *    expire (401 par App\Security\SessionExpiredEntryPoint). navigator.onLine ne suffit pas: sur le reseau
 *    mobile, le telephone se dit « en ligne » alors que le serveur de l'application est injoignable.
 */
#[Route('/offline', name: 'app_offline_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class OfflineController extends AbstractController
{
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(AppNavigationExtension $navigation): Response
    {
        // Les rubriques du menu, espace par espace: l'ecran dit lesquelles s'ouvrent sans reseau (« kept » faux:
        // jamais gardee, elle demande toujours le reseau).
        $spaces = [];
        foreach ($navigation->navigation()['spaces'] as $space) {
            $links = [];
            foreach ($space['groups'] as $group) {
                foreach ($group['items'] as $item) {
                    if (is_string($item['url'] ?? null)) {
                        $links[$item['url']] ??= ['label' => $item['label'], 'url' => $item['url'], 'kept' => !OfflineManifest::neverKept($item['url'])];
                    }
                }
            }
            if (!isset($links[$space['url']])) {
                $links = [$space['url'] => ['label' => $space['label'], 'url' => $space['url'], 'kept' => !OfflineManifest::neverKept($space['url'])]] + $links;
            }
            $spaces[] = ['label' => $space['label'], 'icon' => $space['icon'], 'links' => array_values($links)];
        }

        return $this->render('offline/index.html.twig', ['spaces' => $spaces]);
    }

    #[Route('/manifest', name: 'manifest', methods: ['GET'])]
    public function manifest(OfflineManifest $manifest): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $this->json($manifest->build($user), 200, ['Cache-Control' => 'no-store']);
    }

    #[Route('/ping', name: 'ping', methods: ['GET'])]
    public function ping(): Response
    {
        return new Response('', Response::HTTP_NO_CONTENT, ['Cache-Control' => 'no-store']);
    }
}
