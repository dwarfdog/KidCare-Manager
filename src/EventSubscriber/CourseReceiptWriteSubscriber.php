<?php

namespace App\EventSubscriber;

use App\Entity\User;
use App\Service\Course\CourseQueue;
use App\Service\Course\CourseReceiptWrite;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Verrous des actions qui ecrivent dans un ticket (attribut CourseReceiptWrite): celui du ticket, partage avec sa
 * lecture, puis celui des ecritures de tickets du compte, car deux tickets peuvent viser la meme operation de la
 * Banque. Ils sont pris avant l'action, donc avant le chargement du ticket: l'etat qu'elle lit est celui laisse par
 * l'ecriture precedente. Ils sont rendus a la fin de la requete, une fois tout enregistre.
 */
final class CourseReceiptWriteSubscriber implements EventSubscriberInterface, ResetInterface
{
    private const MESSAGE = 'Ce ticket est en cours de lecture ou d\'enregistrement ailleurs (autre onglet, autre appareil, demande à Claude) : rien n\'a été enregistré. Réessayez dans un instant.';

    /** @var list<LockInterface> */
    private array $held = [];

    public function __construct(
        private readonly CourseQueue $queue,
        private readonly Security $security,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::CONTROLLER => 'onController',
            KernelEvents::FINISH_REQUEST => 'onFinish',
        ];
    }

    public function onController(ControllerEvent $event): void
    {
        $write = $event->getAttributes(CourseReceiptWrite::class)[0] ?? null;
        $request = $event->getRequest();
        if (!$write instanceof CourseReceiptWrite || !$event->isMainRequest() || $request->isMethodSafe()) {
            return;
        }
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return;
        }
        $receipt = $request->attributes->get($write->receipt) ?? $request->request->all()[$write->receipt] ?? '';
        $receipt = is_string($receipt) ? $receipt : '';
        if (($receipt === '' || $this->hold($this->queue->receiptLock($receipt), 5.0)) && $this->hold($this->queue->receiptsWriteLock($user), 10.0)) {
            return;
        }
        $this->reset();
        if ($write->keepsForm) {
            $request->attributes->set(CourseReceiptWrite::BUSY, self::MESSAGE);

            return;
        }
        $url = $receipt !== '' ? $this->urls->generate('app_courses_receipt_show', ['publicId' => $receipt]) : $this->urls->generate('app_courses_receipts');
        $event->setController(static function () use ($request, $url): RedirectResponse {
            $session = $request->getSession();
            if ($session instanceof FlashBagAwareSessionInterface) {
                $session->getFlashBag()->add('error', self::MESSAGE);
            }

            return new RedirectResponse($url);
        });
    }

    public function onFinish(FinishRequestEvent $event): void
    {
        if ($event->isMainRequest()) {
            $this->reset();
        }
    }

    public function reset(): void
    {
        foreach (array_reverse($this->held) as $lock) {
            $lock->release();
        }
        $this->held = [];
    }

    private function hold(LockInterface $lock, float $seconds): bool
    {
        if (!CourseQueue::waitFor($lock, $seconds)) {
            return false;
        }
        $this->held[] = $lock;

        return true;
    }
}
