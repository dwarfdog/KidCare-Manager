<?php

namespace App\Security;

use App\Entity\User;
use Scheb\TwoFactorBundle\Security\TwoFactor\AuthenticationContextInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\DefaultTwoFactorFormRenderer;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\TwoFactorFormRendererInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\TwoFactorProviderInterface;
use Twig\Environment;

/**
 * Branche la seconde etape de l'application (App\Security\SecondStep) dans la connexion: apres un mot de
 * passe juste, un compte qui l'a activee doit donner son code avant d'entrer.
 */
final class SecondStepProvider implements TwoFactorProviderInterface
{
    public function __construct(
        private readonly SecondStep $secondStep,
        private readonly Environment $twig,
    ) {
    }

    public function beginAuthentication(AuthenticationContextInterface $context): bool
    {
        $user = $context->getUser();

        return $user instanceof User && $this->secondStep->isEnabled($user);
    }

    public function prepareAuthentication(object $user): void
    {
    }

    public function validateAuthenticationCode(object $user, string $authenticationCode): bool
    {
        return $user instanceof User && $this->secondStep->checkCode($user, $authenticationCode);
    }

    public function getFormRenderer(): TwoFactorFormRendererInterface
    {
        return new DefaultTwoFactorFormRenderer($this->twig, 'security/second_step.html.twig');
    }
}
