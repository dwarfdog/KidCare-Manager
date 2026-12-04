<?php

namespace App\Security;

use App\Entity\User;

/**
 * Les comptes administrateurs. Leur liste vient du parametre d'environnement ADMIN_ACCOUNT: un login, ou
 * plusieurs separes par des virgules, compares a l'identique (majuscules comprises). Vide: aucun
 * administrateur. Le statut est garde dans les roles du compte (ROLE_ADMIN) et remis d'accord avec cette
 * liste a chaque connexion: un compte liste devient administrateur, un compte qui ne l'est plus redevient
 * un compte simple. Tout compte est cree simple.
 */
final class AdminAccounts
{
    public const ROLE = 'ROLE_ADMIN';

    public function __construct(private readonly string $adminAccount)
    {
    }

    /** @return list<string> */
    public function logins(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $this->adminAccount)), static fn (string $login): bool => $login !== ''));
    }

    public function isListed(User $user): bool
    {
        return $this->isListedLogin((string) $user->getUsername());
    }

    /**
     * Vrai quand cet identifiant est celui d'un administrateur. Un tel identifiant ne se prend ni a
     * l'inscription par l'ecran ni en se renommant (decision du 04/12/2026): le compte d'un administrateur se
     * cree depuis le serveur (app:user:create).
     */
    public function isListedLogin(string $login): bool
    {
        return in_array($login, $this->logins(), true);
    }

    /**
     * Met les roles du compte d'accord avec la liste. Rend « promoted », « demoted », ou null si rien ne change.
     * L'appelant enregistre.
     */
    public function sync(User $user): ?string
    {
        $roles = array_values(array_diff($user->getRoles(), ['ROLE_USER']));
        $isAdmin = in_array(self::ROLE, $roles, true);
        $listed = $this->isListed($user);
        if ($listed === $isAdmin) {
            return null;
        }
        $user->setRoles($listed ? [...$roles, self::ROLE] : array_values(array_diff($roles, [self::ROLE])));

        return $listed ? 'promoted' : 'demoted';
    }
}
