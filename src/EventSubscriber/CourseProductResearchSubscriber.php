<?php

namespace App\EventSubscriber;

use App\Entity\User;
use App\Service\Course\Ai\CourseProductResearchLauncher;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Apres une action qui peut avoir cree des produits (ticket envoye, lu, confirme), lance a part leur
 * recherche par Claude si la recherche automatique est active. La reponse est deja partie: la page
 * n'attend pas.
 */
final class CourseProductResearchSubscriber implements EventSubscriberInterface
{
    private const ROUTES = ['app_courses_receipt_upload', 'app_courses_receipt_review', 'app_courses_receipt_edit', 'app_courses_receipt_read_now', 'app_courses_receipts_recheck'];

    public function __construct(
        private readonly Security $security,
        private readonly CourseProductResearchLauncher $launcher,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::TERMINATE => 'onTerminate'];
    }

    public function onTerminate(TerminateEvent $event): void
    {
        $request = $event->getRequest();
        if (!$request->isMethod('POST') || !in_array($request->attributes->get('_route'), self::ROUTES, true)) {
            return;
        }
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return;
        }
        try {
            $this->launcher->launchIfDue($user);
        } catch (\Throwable) {
            // La recherche des produits est facultative: son lancement ne doit jamais faire echouer une page.
        }
    }
}
