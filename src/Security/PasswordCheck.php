<?php

namespace App\Security;

use App\Entity\User;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * Mot de passe redemande a un utilisateur deja connecte, avant un geste sensible (changer de mot de passe,
 * supprimer le compte, activer ou retirer la seconde etape, changer les codes de secours).
 *
 * Les essais faux sont comptes par compte: au-dela de la limite (framework.rate_limiter.password_check),
 * plus aucun mot de passe n'est examine jusqu'a la fin du delai. Sans cela, une session ou un cookie
 * « se souvenir de moi » tombe en d'autres mains permettait d'essayer des mots de passe sans fin. Ce compteur
 * est distinct de celui de la connexion et de celui des codes de la seconde etape.
 */
final class PasswordCheck
{
    public const OK = 'ok';
    public const WRONG = 'wrong';
    public const BLOCKED = 'blocked';

    public function __construct(
        private readonly UserPasswordHasherInterface $hasher,
        private readonly RateLimiterFactory $passwordCheckLimiter,
    ) {
    }

    /**
     * @return self::OK|self::WRONG|self::BLOCKED
     */
    public function check(User $user, string $password): string
    {
        if ($this->blockedMinutes($user) > 0) {
            return self::BLOCKED;
        }
        if ($this->hasher->isPasswordValid($user, $password)) {
            $this->limiter($user)->reset();

            return self::OK;
        }
        $this->limiter($user)->consume(1);

        return self::WRONG;
    }

    /** Minutes a attendre quand trop de mots de passe faux ont ete donnes pour ce compte; 0: un essai est permis. */
    public function blockedMinutes(User $user): int
    {
        // consume(0) ne prend rien: il dit ce qui reste, et quand un essai redeviendra possible.
        $state = $this->limiter($user)->consume(0);

        return $state->getRemainingTokens() > 0 ? 0 : max(1, (int) ceil(($state->getRetryAfter()->getTimestamp() - time()) / 60));
    }

    public function blockedMessage(User $user): string
    {
        $minutes = $this->blockedMinutes($user);

        return sprintf('Trop de mots de passe faux : plus aucun n\'est accepté ici pendant %d minute%s.', max(1, $minutes), $minutes > 1 ? 's' : '');
    }

    private function limiter(User $user): LimiterInterface
    {
        return $this->passwordCheckLimiter->create('compte-' . (int) $user->getId());
    }
}
