<?php

namespace App\Security;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Authorization\AccessDeniedHandlerInterface;

/**
 * Refus oppose a un utilisateur connecte, pour une requete de fond: 403 en JSON, avec un message lisible.
 *
 * Le cas courant: la session a ete renouvelee par « se souvenir de moi » pendant que la page restait
 * ouverte; le jeton de securite que porte la page n'a alors plus cours. « stale » le dit a l'ecran, qui
 * demande un nouveau jeton et rejoue le geste (assets/alpine/course_shop.js) ou invite a recharger.
 * Une page demandee normalement garde le traitement habituel (null).
 */
final class StalePageAccessDeniedHandler implements AccessDeniedHandlerInterface
{
    public function handle(Request $request, AccessDeniedException $accessDeniedException): ?Response
    {
        if (!SessionExpiredEntryPoint::isBackground($request)) {
            return null;
        }

        return self::stale();
    }

    public static function stale(): JsonResponse
    {
        return new JsonResponse(['error' => 'Cette page n\'est plus à jour (votre session a été renouvelée) : rechargez-la, puis recommencez.', 'stale' => true], Response::HTTP_FORBIDDEN, ['Cache-Control' => 'no-store']);
    }
}
