<?php

namespace App\EventSubscriber;

use App\Entity\User;
use App\Security\AdminAccounts;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

/**
 * A chaque connexion (mot de passe ou « se souvenir de moi »), remet le statut administrateur du compte
 * d'accord avec ADMIN_ACCOUNT. Fait apres le controle du mot de passe et avant la creation de la session:
 * la session porte tout de suite les bons roles, et n'est pas fermee a la page suivante pour cause de
 * roles changes.
 */
final class AdminRoleSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly AdminAccounts $admins,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // Priorite negative: apres le controle du mot de passe, du jeton du formulaire et du nombre d'essais.
        return [CheckPassportEvent::class => ['onCheckPassport', -64]];
    }

    public function onCheckPassport(CheckPassportEvent $event): void
    {
        $user = $event->getPassport()->getUser();
        if ($user instanceof User && $this->admins->sync($user) !== null) {
            $this->entityManager->flush();
        }
    }
}
