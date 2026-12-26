<?php

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Refuse une demande dont un champ n'est pas du texte UTF-8: ni la base, ni les pages, ni le JSON ne savent le porter.
 * Un navigateur n'envoie jamais un tel champ depuis une page de l'application. Les fichiers envoyes ne sont pas
 * concernes.
 */
final class ReadableTextSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        // Apres la remise en place des champs regroupes (WholeFormSubscriber, priorite 7).
        return [KernelEvents::REQUEST => ['onRequest', 6]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        foreach ([$request->query->all(), $request->request->all()] as $fields) {
            array_walk_recursive($fields, static function (mixed $value, int|string $name): void {
                if (!mb_check_encoding((string) $name, 'UTF-8') || (is_string($value) && !mb_check_encoding($value, 'UTF-8'))) {
                    throw new BadRequestHttpException('Texte illisible : un champ n\'est pas en UTF-8.');
                }
            });
        }
    }
}
