<?php

namespace App\Controller;

use App\Repository\UserNotificationRepository;
use App\Service\InternalNotificationGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/notifications', name: 'app_notification_')]
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class NotificationController extends AbstractController
{
    /** Notifications deja lues affichees par page (les non lues sont toutes en tete, jusqu'a UNREAD_LIMIT). */
    private const PER_PAGE = 30;
    private const UNREAD_LIMIT = 200;

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request, UserNotificationRepository $repository, InternalNotificationGenerator $generator): Response
    {
        $user = $this->getUser();
        $generator->generateFor($user);
        $page = max(1, $request->query->getInt('page', 1));
        $readCount = $repository->countReadForUser($user);
        $pages = max(1, (int) ceil($readCount / self::PER_PAGE));
        $page = min($page, $pages);

        return $this->render('notification/index.html.twig', [
            'unread' => $page === 1 ? $repository->findUnreadForUser($user, self::UNREAD_LIMIT) : [],
            'unreadCount' => $repository->countUnread($user),
            'read' => $repository->findReadPageForUser($user, ($page - 1) * self::PER_PAGE, self::PER_PAGE),
            'readCount' => $readCount,
            'page' => $page,
            'pages' => $pages,
        ]);
    }

    /** Marque une notification comme lue; « stay » garde l'utilisateur sur la liste, sinon son lien est ouvert. */
    #[Route('/{publicId}/read', name: 'read', methods: ['POST'])]
    public function read(string $publicId, Request $request, UserNotificationRepository $repository, EntityManagerInterface $entityManager): Response
    {
        if (!$this->isCsrfTokenValid('notification_read_' . $publicId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $notification = $repository->findOneForUser($this->getUser(), $publicId);
        if (!$notification) {
            throw $this->createNotFoundException();
        }
        $notification->markRead();
        $entityManager->flush();

        if ($request->request->getBoolean('stay') || !$notification->getLink()) {
            return $this->redirectToRoute('app_notification_index');
        }

        return $this->redirect($notification->getLink());
    }

    #[Route('/read-all', name: 'read_all', methods: ['POST'])]
    public function readAll(Request $request, UserNotificationRepository $repository, EntityManagerInterface $entityManager): Response
    {
        if (!$this->isCsrfTokenValid('notifications_read_all', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        foreach ($repository->findUnreadForUser($this->getUser(), 500) as $notification) {
            $notification->markRead();
        }
        $entityManager->flush();

        return $this->redirectToRoute('app_notification_index');
    }
}
