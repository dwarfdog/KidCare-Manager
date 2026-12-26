<?php

namespace App\EventSubscriber;

use App\Entity\User;
use App\Security\SecondStep;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvent;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;

/**
 * Limite d'essais de la seconde etape a la connexion: sans elle, qui connait le mot de passe pourrait
 * essayer les codes a six chiffres un par un. Chaque code faux (ou code de secours faux) est compte pour
 * le compte; a la limite, plus aucun code n'est examine jusqu'a la fin du delai. Un code juste remet le
 * compteur a zero.
 *
 * L'ecran du code ne reste ouvert que 5 minutes (duree de SchebTwoFactorBundle): passe ce delai, le mot de passe est
 * redemande, et la page de connexion dit pourquoi (SecurityController::login()).
 */
final class SecondStepSubscriber implements EventSubscriberInterface
{
    public const EXPIRED = 'second_step.expired';

    public function __construct(private readonly SecondStep $secondStep)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            TwoFactorAuthenticationEvents::ATTEMPT => 'onAttempt',
            TwoFactorAuthenticationEvents::FAILURE => 'onFailure',
            TwoFactorAuthenticationEvents::COMPLETE => 'onComplete',
            TwoFactorAuthenticationEvents::EXPIRED => 'onExpired',
        ];
    }

    public function onAttempt(TwoFactorAuthenticationEvent $event): void
    {
        $user = $event->getToken()->getUser();
        if ($user instanceof User && ($minutes = $this->secondStep->blockedMinutes($user)) > 0) {
            throw new CustomUserMessageAuthenticationException(SecondStep::blockedMessage($minutes));
        }
    }

    public function onExpired(TwoFactorAuthenticationEvent $event): void
    {
        if ($event->getRequest()->hasSession()) {
            $event->getRequest()->getSession()->set(self::EXPIRED, true);
        }
    }

    public function onFailure(TwoFactorAuthenticationEvent $event): void
    {
        $user = $event->getToken()->getUser();
        if ($user instanceof User) {
            $this->secondStep->recordFailure($user);
        }
    }

    public function onComplete(TwoFactorAuthenticationEvent $event): void
    {
        $user = $event->getToken()->getUser();
        if ($user instanceof User) {
            $this->secondStep->clearFailures($user);
        }
    }
}
