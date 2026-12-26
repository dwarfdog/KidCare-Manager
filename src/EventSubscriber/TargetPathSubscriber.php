<?php

namespace App\EventSubscriber;

use App\Security\SessionExpiredEntryPoint;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

/**
 * Conserve l'adresse de retour apres connexion (« target path ») lors des requetes de fond, des images et des pages
 * prechargees.
 *
 * Sans session valable, Symfony enregistre l'adresse de toute lecture qui n'est pas un XMLHttpRequest, avant d'appeler
 * SessionExpiredEntryPoint. L'adresse presente avant une telle requete est donc remise dans la reponse; sinon la
 * connexion menerait a cette requete (donnees JSON, image), au lieu de la derniere page ouverte.
 */
final class TargetPathSubscriber implements EventSubscriberInterface
{
    use TargetPathTrait;

    private const BEFORE = '_target_path_before';
    private const FIREWALL = 'main';

    public static function getSubscribedEvents(): array
    {
        return [
            // Avant l'ecouteur de Symfony (priorite 1), qui note l'adresse.
            KernelEvents::EXCEPTION => ['remember', 10],
            // Avant l'enregistrement de la session (-1000).
            KernelEvents::RESPONSE => ['restore', 0],
        ];
    }

    public function remember(ExceptionEvent $event): void
    {
        $request = $event->getRequest();
        if ($event->isMainRequest() && $request->hasSession() && !$request->isXmlHttpRequest() && self::isNotAsked($request)) {
            $request->attributes->set(self::BEFORE, $request->hasPreviousSession() ? (string) $this->getTargetPath($request->getSession(), self::FIREWALL) : '');
        }
    }

    public function restore(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $before = $request->attributes->get(self::BEFORE);
        if (!$event->isMainRequest() || !is_string($before) || !$request->getSession()->isStarted()) {
            return;
        }
        if ($before !== '') {
            $this->saveTargetPath($request->getSession(), self::FIREWALL, $before);
        } else {
            $this->removeTargetPath($request->getSession(), self::FIREWALL);
        }
    }

    private static function isNotAsked(Request $request): bool
    {
        return SessionExpiredEntryPoint::isBackground($request) || SessionExpiredEntryPoint::isUnseen($request);
    }
}
