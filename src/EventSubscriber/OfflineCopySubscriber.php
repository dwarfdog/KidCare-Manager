<?php

namespace App\EventSubscriber;

use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Marque les reponses rendues pour un utilisateur connecte (en-tete X-Maisonnee-Compte).
 * Le service worker (public/sw.js) ne garde dans l'appareil que les pages et les donnees qui portent cette
 * marque: une meme adresse peut repondre 200 sans session (la page d'accueil publique sur « / »), et cette
 * reponse-la ne doit jamais remplacer la copie de l'utilisateur quand sa session a expire.
 */
final class OfflineCopySubscriber implements EventSubscriberInterface
{
    public const HEADER = 'X-Maisonnee-Compte';

    public function __construct(private readonly Security $security)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => 'onResponse'];
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest() || !$event->getRequest()->isMethod('GET')) {
            return;
        }
        $user = $this->security->getUser();
        // Connexion terminee seulement: pendant la seconde etape (code a saisir), l'utilisateur est connu mais pas
        // encore connecte, et une page publique rendue a ce moment-la ne doit ni etre gardee ni identifier
        // l'utilisateur.
        if ($user instanceof User && $this->security->isGranted('IS_AUTHENTICATED_REMEMBERED')) {
            $event->getResponse()->headers->set(self::HEADER, (string) $user->getId());
        }
    }
}
