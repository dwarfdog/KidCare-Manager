<?php

namespace App\Tests\Support;

use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Accepte ou refuse tous les jetons, au choix du test: les regles d'acces se verifient alors sans ouvrir chaque ecran.
 */
final class SwitchableCsrfTokenManager implements CsrfTokenManagerInterface
{
    public static bool $valid = true;

    public function getToken(string $tokenId): CsrfToken
    {
        return new CsrfToken($tokenId, 'x');
    }

    public function refreshToken(string $tokenId): CsrfToken
    {
        return $this->getToken($tokenId);
    }

    public function removeToken(string $tokenId): ?string
    {
        return null;
    }

    public function isTokenValid(CsrfToken $token): bool
    {
        return self::$valid;
    }
}
