<?php

namespace App\Security;

use Scheb\TwoFactorBundle\Security\Http\Authentication\AuthenticationRequiredHandlerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

/**
 * Ce qui est repondu tant que le mot de passe est donne mais pas encore le code de la seconde etape.
 * Une page: renvoi vers l'ecran du code (l'adresse demandee est gardee pour y revenir). Une requete de fond: 401 en
 * JSON, comme pour une session expiree, au lieu de la page du code a la place des donnees. Une page non affichee
 * (prechargee, ou relue pour la copie) ou un contenu de page (image...): 401 sans contenu, et l'adresse de retour n'est
 * pas modifiee.
 */
final class SecondStepRequiredHandler implements AuthenticationRequiredHandlerInterface
{
    use TargetPathTrait;

    public function __construct(private readonly UrlGeneratorInterface $urls)
    {
    }

    public function onAuthenticationRequired(Request $request, TokenInterface $token): Response
    {
        if (SessionExpiredEntryPoint::isBackground($request)) {
            return new JsonResponse(['error' => 'Connexion à terminer : entrez le code de votre application d\'authentification.', 'sessionExpired' => true], Response::HTTP_UNAUTHORIZED, ['Cache-Control' => 'no-store']);
        }
        if (SessionExpiredEntryPoint::isUnseen($request)) {
            return new Response('', Response::HTTP_UNAUTHORIZED, ['Cache-Control' => 'no-store']);
        }
        if ($request->hasSession() && $request->isMethodSafe() && $request->attributes->get('_route') !== '2fa_login_check') {
            $this->saveTargetPath($request->getSession(), 'main', $request->getUri());
        }

        return new RedirectResponse($this->urls->generate('2fa_login'));
    }
}
