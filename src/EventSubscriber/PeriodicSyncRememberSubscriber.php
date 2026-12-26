<?php

namespace App\EventSubscriber;

use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\RememberMe\RememberMeDetails;
use Symfony\Component\Security\Http\RememberMe\RememberMeHandlerInterface;

/**
 * Un appareil qui continue de relire l'application, fermee, reste connecte: quand la liste d'adresses est demandee par
 * la relecture periodique (public/sw.js), le cookie « se souvenir de moi » que l'appareil presente repart pour sa duree
 * entiere.
 *
 * Rien n'est accorde de plus: le cookie doit deja exister (case cochee a la connexion, code de la seconde etape donne),
 * etre encore valable (ni expire, ni perime par un changement de mot de passe ou de seconde etape: Symfony le verifie)
 * et etre celui du compte de la session. La session garde son niveau: les pages qui demandent le mot de passe
 * (IS_AUTHENTICATED_FULLY) le demandent toujours. Sans ce cookie, la session expire normalement.
 */
final class PeriodicSyncRememberSubscriber implements EventSubscriberInterface
{
    public const HEADER = 'X-Maisonnee-Periodique';

    private const COOKIE = 'REMEMBERME';

    public function __construct(
        private readonly Security $security,
        #[Autowire(service: 'security.authenticator.remember_me_handler.main')]
        private readonly RememberMeHandlerInterface $rememberMe,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // Avant l'ecouteur de Symfony qui pose le cookie sur la reponse (priorite 0).
        return [KernelEvents::RESPONSE => ['onResponse', 16]];
    }

    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest()
            || !$request->headers->has(self::HEADER)
            || $request->attributes->get('_route') !== 'app_offline_manifest'
            || $event->getResponse()->getStatusCode() !== 200) {
            return;
        }
        $cookie = $request->cookies->get(self::COOKIE);
        $user = $this->security->getUser();
        if (!is_string($cookie) || $cookie === '' || $user === null || !$this->security->isGranted('IS_AUTHENTICATED_REMEMBERED')) {
            return;
        }
        try {
            $details = RememberMeDetails::fromRawCookie($cookie);
            if ($details->getUserIdentifier() === $user->getUserIdentifier()) {
                // Verifie la signature et l'expiration, puis prepare le nouveau cookie.
                $this->rememberMe->consumeRememberMeCookie($details);
            }
        } catch (AuthenticationException) {
            // Cookie perime ou abime: il n'est pas prolonge.
        }
    }
}
