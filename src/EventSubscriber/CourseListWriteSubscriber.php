<?php

namespace App\EventSubscriber;

use App\Doctrine\WriteTransaction;
use App\Entity\User;
use App\Service\Course\CourseListWrite;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Transaction des actions qui ecrivent dans une liste de courses (attribut CourseListWrite): ouverte avant l'action, donc
 * avant le chargement de la liste, enregistree avant l'envoi de la reponse, annulee sur une erreur. Une seconde requete
 * attend, puis lit ce que la premiere a laisse.
 *
 * La base reste prise au-dela de l'attente (WriteTransaction::WAIT_MS): rien n'est ecrit. Un appel d'ecran recoit un 503
 * sans « error », que l'appareil traite comme une absence de reseau: le geste va dans sa file, sous le meme
 * identifiant (assets/alpine/shop/server.js). Une page revient a sa liste avec un message.
 */
final class CourseListWriteSubscriber implements EventSubscriberInterface, ResetInterface
{
    public const MESSAGE = 'Une autre modification est en cours d\'enregistrement (autre onglet, autre appareil) : rien n\'a été enregistré. Réessayez dans un instant.';

    private ?CourseListWrite $open = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly Security $security,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // Apres les verrous de compte (BankOperationsWriteSubscriber): toujours pris dans cet ordre.
            KernelEvents::CONTROLLER => ['onController', -5],
            KernelEvents::RESPONSE => ['onResponse', 100],
            KernelEvents::EXCEPTION => ['onException', 100],
            KernelEvents::FINISH_REQUEST => 'onFinish',
        ];
    }

    public function onController(ControllerEvent $event): void
    {
        $write = $event->getAttributes(CourseListWrite::class)[0] ?? null;
        $request = $event->getRequest();
        if (!$write instanceof CourseListWrite || !$event->isMainRequest() || $request->isMethodSafe() || !$this->security->getUser() instanceof User) {
            return;
        }
        try {
            WriteTransaction::begin($this->connection);
            $this->open = $write;
        } catch (LockWaitTimeoutException) {
            $event->setController(fn (): Response => $this->busy($request, $write));
        }
    }

    public function onResponse(ResponseEvent $event): void
    {
        $write = $this->open;
        if ($write === null || !$event->isMainRequest()) {
            return;
        }
        $this->open = null;
        if (!$this->connection->isTransactionActive()) {
            // Deja annulee par l'action, sur une erreur.
            return;
        }
        try {
            $this->connection->commit();
        } catch (LockWaitTimeoutException) {
            // La transaction reste ouverte dans la base: fermer la connexion l'annule.
            $this->connection->close();
            $session = $event->getRequest()->hasSession() ? $event->getRequest()->getSession() : null;
            if ($session instanceof FlashBagAwareSessionInterface) {
                // Les messages de l'action disent un enregistrement qui n'a pas eu lieu.
                $session->getFlashBag()->clear();
            }
            $event->setResponse($this->busy($event->getRequest(), $write));
        }
    }

    public function onException(ExceptionEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $write = $this->open;
        $this->reset();
        // Un appel d'ecran: aussi ceux qui ouvrent eux-memes leur transaction (envoi des gestes gardes sur un appareil).
        if ($event->getThrowable() instanceof LockWaitTimeoutException && ($write !== null || $event->getRequest()->isXmlHttpRequest())) {
            $event->allowCustomResponseCode();
            $event->setResponse($this->busy($event->getRequest(), $write ?? new CourseListWrite()));
        }
    }

    public function onFinish(FinishRequestEvent $event): void
    {
        if ($event->isMainRequest()) {
            $this->reset();
        }
    }

    public function reset(): void
    {
        if ($this->open === null) {
            return;
        }
        $this->open = null;
        while ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
    }

    private function busy(Request $request, CourseListWrite $write): Response
    {
        if ($request->isXmlHttpRequest()) {
            return new JsonResponse(['busy' => true], Response::HTTP_SERVICE_UNAVAILABLE, ['Retry-After' => '5', 'Cache-Control' => 'no-store']);
        }
        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('error', self::MESSAGE);
        }

        return new RedirectResponse($this->urls->generate($write->back));
    }
}
