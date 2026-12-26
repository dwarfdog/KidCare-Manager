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
 * Une page: renvoi vers la connexion (l'adresse demandee est gardee par Symfony pour y revenir). Une requete de fond,
 * une image ou une page prechargee ne modifie pas cette adresse (App\EventSubscriber\TargetPathSubscriber).
 * Une requete de fond (geste sur la liste, fiche, lecture JSON): 401 en JSON. Sans cela la requete suit
 * le renvoi, recoit la page de connexion a la place des donnees attendues, et chaque geste echoue
 * sans dire pourquoi. L'ecran affiche alors le bandeau « Votre session a expiré » et le bouton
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

        if (self::isUnseen($request) && $this->tokens->getToken() === null) {
            return new Response('', Response::HTTP_UNAUTHORIZED, ['Cache-Control' => 'no-store']);
        }

        return new RedirectResponse($this->urls->generate('app_login'));
    }

    /**
     * Lecture qui n'est pas une page affichee: page prechargee par le navigateur (speculationrules, base.html.twig),
     * page relue par le service worker pour la copie hors ligne, ou contenu d'une page (image, piece jointe, feuille de
     * style...). Le navigateur jette un 401 et redemande une page prechargee au clic.
     */
    public static function isUnseen(Request $request): bool
    {
        return str_starts_with((string) $request->headers->get('Sec-Purpose'), 'prefetch') || $request->headers->has('X-Maisonnee-Copie') || !self::isDocument($request);
    }

    /**
     * Le navigateur dit a quoi servira la reponse (Sec-Fetch-Dest): « document » pour une page. Sans cet en-tete
     * (navigateur ancien), la requete est tenue pour une page. Une page demandee a travers le service worker reste une
     * page: selon le navigateur sa destination est alors vide, le mode « navigate » ou l'en-tete X-Maisonnee-Page
     * (public/sw.js) le dit.
     */
    private static function isDocument(Request $request): bool
    {
        $destination = $request->headers->get('Sec-Fetch-Dest');

        return $destination === null
            || $destination === 'document'
            || ($destination === 'empty' && $request->headers->get('Sec-Fetch-Mode') === 'navigate')
            || $request->headers->has('X-Maisonnee-Page');
    }

    /** Requete lancee par un script de la page, qui attend des donnees et non une page. */
    public static function isBackground(Request $request): bool
    {
        return $request->isXmlHttpRequest()
            || $request->getContentTypeFormat() === 'json'
            || ($request->getAcceptableContentTypes()[0] ?? '') === 'application/json';
    }
}
