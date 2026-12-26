<?php

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Fait oublier au navigateur son cache a chaque connexion par un formulaire (Clear-Site-Data).
 *
 * Une session peut expirer sans deconnexion, puis un autre compte se connecter sur le meme appareil: les pages et les
 * photos du compte precedent ne restent pas dans le cache du navigateur. La deconnexion envoie le meme en-tete
 * (config/packages/security.yaml), la suppression du compte aussi (App\Controller\AccountController::delete()). Le
 * retour par « se souvenir de moi » n'est pas concerne: il ne rend pas de reponse a lui.
 */
final class BrowserCacheSubscriber implements EventSubscriberInterface
{
    public const HEADER = 'Clear-Site-Data';
    public const CACHE = '"cache"';

    public static function getSubscribedEvents(): array
    {
        return [LoginSuccessEvent::class => 'onLoginSuccess'];
    }

    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $event->getResponse()?->headers->set(self::HEADER, self::CACHE);
    }
}
