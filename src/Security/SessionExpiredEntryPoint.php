<?php

namespace App\Security;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * Ce qui est repondu a une requete sans session valable.
 *
 * Une page: renvoi vers la connexion (l'adresse demandee est gardee par Symfony pour y revenir).
 * Une requete de fond (geste sur la liste, fiche, lecture JSON): 401 en JSON. Sans cela la requete suit
 * le renvoi, recoit la page de connexion a la place des donnees attendues, et chaque geste echoue
 * sans dire pourquoi. L'ecran affiche alors le bandeau « Votre session a expire » et le bouton
 * « Se reconnecter » (assets/lib/session.js).
 */
final class SessionExpiredEntryPoint implements AuthenticationEntryPointInterface
{
    public function __construct(
        private readonly UrlGeneratorInterface $urls,
        private readonly TokenStorageInterface $tokens,
    ) {
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        if (self::isBackground($request)) {
            // Utilisateur reconnu par « se souvenir de moi » (pas de mot de passe saisi dans cette session) a
            // qui une action est refusee: Symfony passe ici, et non par le refus habituel. Ce n'est pas une
            // session expiree: c'est le jeton de la page qui n'a plus cours depuis le renouvellement.
            if ($this->tokens->getToken() !== null) {
                return StalePageAccessDeniedHandler::stale();
            }

            return new JsonResponse(['error' => 'Votre session a expiré : reconnectez-vous.', 'sessionExpired' => true], Response::HTTP_UNAUTHORIZED, ['Cache-Control' => 'no-store']);
        }

        return new RedirectResponse($this->urls->generate('app_login'));
    }

    /** Requete lancee par un script de la page, qui attend des donnees et non une page. */
    public static function isBackground(Request $request): bool
    {
        return $request->isXmlHttpRequest()
            || $request->getContentTypeFormat() === 'json'
            || ($request->getAcceptableContentTypes()[0] ?? '') === 'application/json';
    }
}
