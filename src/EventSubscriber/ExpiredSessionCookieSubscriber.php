<?php

namespace App\EventSubscriber;

use App\Security\SessionExpiredEntryPoint;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Une requete de fond, ou le contenu d'une page (image...), qui trouve la session expiree (401,
 * SessionExpiredEntryPoint) ne touche ni au cookie de session, ni au cookie « se souvenir de moi ».
 *
 * Symfony joint a ces reponses l'effacement des cookies perimes. Une requete de fond (etat du reseau, relecture) part
 * sans action a l'ecran, et sa reponse peut arriver apres une nouvelle connexion: l'effacement retirerait alors le
 * cookie valide qui vient d'etre pose. De meme, une session neuve ouverte pour retenir l'adresse demandee remplacerait
 * celle du formulaire de connexion affiche. Un cookie perime ne donne acces a rien: la page suivante, ou la connexion,
 * le remplace.
 */
final class ExpiredSessionCookieSubscriber implements EventSubscriberInterface
{
    private const REMEMBER = 'REMEMBERME';

    public static function getSubscribedEvents(): array
    {
        // Apres Symfony\Component\HttpKernel\EventListener\AbstractSessionListener (-1000), qui ajoute l'effacement.
        return [KernelEvents::RESPONSE => ['onResponse', -1010]];
    }

    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $response = $event->getResponse();
        if (!$event->isMainRequest() || (!SessionExpiredEntryPoint::isBackground($request) && !SessionExpiredEntryPoint::isUnseen($request))) {
            return;
        }
        $session = $response->getStatusCode() === Response::HTTP_UNAUTHORIZED && $request->hasSession() ? $request->getSession()->getName() : null;
        foreach ($response->headers->getCookies() as $cookie) {
            // « Se souvenir de moi »: seulement son effacement (la relecture periodique le renouvelle), quelle que soit
            // la reponse.
            if ($cookie->getName() === $session || ($cookie->getName() === self::REMEMBER && $cookie->isCleared())) {
                $response->headers->removeCookie($cookie->getName(), $cookie->getPath(), $cookie->getDomain());
            }
        }
    }
}
