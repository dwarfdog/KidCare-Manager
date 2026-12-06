<?php

namespace App\Security;

use Scheb\TwoFactorBundle\Model\Totp\TotpConfiguration;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfigurationInterface;
use Scheb\TwoFactorBundle\Model\Totp\TwoFactorInterface;

/**
 * Ce que la bibliotheque de codes a six chiffres a besoin de savoir d'un compte: son identifiant et son
 * secret en clair. Le secret n'est en clair qu'ici, le temps d'un controle: il est chiffre dans la base et
 * n'est jamais porte par l'entite User (qui est recopiee dans la session).
 */
final class SecondStepSubject implements TwoFactorInterface
{
    public function __construct(
        private readonly string $username,
        private readonly string $secret,
    ) {
    }

    public function isTotpAuthenticationEnabled(): bool
    {
        return true;
    }

    public function getTotpAuthenticationUsername(): string
    {
        return $this->username;
    }

    public function getTotpAuthenticationConfiguration(): TotpConfigurationInterface|null
    {
        // Les reglages que toutes les applications d'authentification comprennent: SHA-1, 30 secondes, 6 chiffres.
        return new TotpConfiguration($this->secret, TotpConfiguration::ALGORITHM_SHA1, 30, 6);
    }
}
