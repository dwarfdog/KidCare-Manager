<?php

namespace App\Security;

use App\Entity\User;
use App\Service\BankEncryptionService;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * Seconde etape de connexion, facultative, activable par chaque utilisateur dans son compte.
 *
 *  - Un code a six chiffres d'une application d'authentification (TOTP), demande apres le mot de passe a chaque
 *    connexion par mot de passe; pas au retour par « se souvenir de moi » (config/packages/scheb_2fa.yaml).
 *  - Dix codes de secours a usage unique, montres une seule fois, regenerables.
 *  - Le secret est chiffre dans la base (cle des donnees bancaires); des codes de secours, la base ne garde qu'une
 *    empreinte calculee avec le secret de l'application.
 *  - Les codes faux sont comptes par compte: au-dela de la limite (framework.rate_limiter.second_step), plus aucun code
 *    n'est accepte jusqu'a la fin du delai, a la connexion comme dans l'ecran du compte.
 */
final class SecondStep
{
    public const BACKUP_CODES = 10;
    /** Sans 0, O, 1 ni I: un code de secours se recopie a la main. */
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public const OK = 'ok';
    public const WRONG = 'wrong';
    public const BLOCKED = 'blocked';

    public function __construct(
        private readonly TotpAuthenticatorInterface $totp,
        private readonly BankEncryptionService $encryption,
        private readonly RateLimiterFactory $secondStepLimiter,
        private readonly string $appSecret,
    ) {
    }

    public function isEnabled(User $user): bool
    {
        return $user->getTotpSecret() !== null;
    }

    /** Secret neuf, a montrer a l'application d'authentification avant d'etre enregistre par enable(). */
    public function newSecret(): string
    {
        return $this->totp->generateSecret();
    }

    /** Adresse otpauth:// que l'application d'authentification lit (QR code ou saisie). */
    public function uri(User $user, string $secret): string
    {
        return $this->totp->getQRContent(new SecondStepSubject((string) $user->getUsername(), $secret));
    }

    /** Le QR code en SVG, a poser tel quel dans la page. */
    public function qrSvg(string $uri): string
    {
        $svg = (new Writer(new ImageRenderer(new RendererStyle(220, 2), new SvgImageBackEnd())))->writeString($uri);

        return preg_replace('/^<\?xml[^>]*\?>\s*/', '', $svg) ?? $svg;
    }

    /** Vrai quand ce code a six chiffres est celui du moment pour ce secret. Les essais ne sont pas comptes ici. */
    public function checkSecret(User $user, string $secret, string $code): bool
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';

        return $secret !== '' && preg_match('/^\d{6}$/', $code) === 1
            && $this->totp->checkCode(new SecondStepSubject((string) $user->getUsername(), $secret), $code);
    }

    /** Vrai quand ce code a six chiffres est celui du moment pour ce compte. Les essais ne sont pas comptes ici. */
    public function checkCode(User $user, string $code): bool
    {
        $secret = $this->secret($user);

        return $secret !== null && $this->checkSecret($user, $secret, $code);
    }

    /**
     * Controle demande par un ecran du compte (retrait, nouveaux codes de secours): code a six chiffres ou
     * code de secours (alors consomme), essais comptes. A enregistrer par l'appelant.
     *
     * @return self::OK|self::WRONG|self::BLOCKED
     */
    public function confirm(User $user, string $code): string
    {
        if ($this->blockedMinutes($user) > 0) {
            return self::BLOCKED;
        }
        if ($this->checkCode($user, $code)) {
            return self::OK;
        }
        if ($this->isBackupCode($user, $code)) {
            $this->useBackupCode($user, $code);

            return self::OK;
        }
        $this->recordFailure($user);

        return self::WRONG;
    }

    /**
     * Active la seconde etape avec ce secret (deja verifie par un code) et rend les dix codes de secours, en
     * clair pour la seule fois. A enregistrer par l'appelant.
     *
     * @return list<string>
     */
    public function enable(User $user, string $secret): array
    {
        $user->setTotpSecret($this->encryption->encrypt($secret));

        return $this->regenerate($user);
    }

    /**
     * Remplace les codes de secours: les anciens ne valent plus rien. A enregistrer par l'appelant.
     *
     * @return list<string>
     */
    public function regenerate(User $user): array
    {
        $codes = [];
        for ($i = 0; $i < self::BACKUP_CODES; ++$i) {
            $code = '';
            for ($j = 0; $j < 10; ++$j) {
                $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            $codes[] = substr($code, 0, 5) . '-' . substr($code, 5);
        }
        $user->setBackupCodeHashes(array_map($this->hash(...), $codes));

        return $codes;
    }

    /** Retire la seconde etape d'un compte: secret et codes de secours effaces. A enregistrer par l'appelant. */
    public function disable(User $user): void
    {
        $user->setTotpSecret(null)->setBackupCodeHashes([]);
        $this->clearFailures($user);
    }

    public function backupCodesLeft(User $user): int
    {
        return count($user->getBackupCodeHashes());
    }

    public function isBackupCode(User $user, string $code): bool
    {
        if (!$this->isEnabled($user)) {
            return false;
        }
        $hash = $this->hash($code);
        foreach ($user->getBackupCodeHashes() as $known) {
            if (hash_equals($known, $hash)) {
                return true;
            }
        }

        return false;
    }

    /** Un code de secours ne sert qu'une fois. A enregistrer par l'appelant. */
    public function useBackupCode(User $user, string $code): void
    {
        $hash = $this->hash($code);
        $user->setBackupCodeHashes(array_values(array_filter($user->getBackupCodeHashes(), static fn (string $known): bool => !hash_equals($known, $hash))));
    }

    /** Minutes a attendre quand trop de codes faux ont ete donnes pour ce compte; 0: un essai est permis. */
    public function blockedMinutes(User $user): int
    {
        // consume(0) ne prend rien: il dit ce qui reste, et quand un essai redeviendra possible.
        $state = $this->limiter($user)->consume(0);

        return $state->getRemainingTokens() > 0 ? 0 : max(1, (int) ceil(($state->getRetryAfter()->getTimestamp() - time()) / 60));
    }

    public function recordFailure(User $user): void
    {
        $this->limiter($user)->consume(1);
    }

    public function clearFailures(User $user): void
    {
        $this->limiter($user)->reset();
    }

    public static function blockedMessage(int $minutes): string
    {
        return sprintf('Trop de codes faux : plus aucun code n\'est accepté pour ce compte pendant %d minute%s.', $minutes, $minutes > 1 ? 's' : '');
    }

    private function limiter(User $user): LimiterInterface
    {
        return $this->secondStepLimiter->create('compte-' . (int) $user->getId());
    }

    private function secret(User $user): ?string
    {
        if ($user->getTotpSecret() === null) {
            return null;
        }
        try {
            $secret = $this->encryption->decrypt($user->getTotpSecret());
        } catch (\RuntimeException) {
            return null;
        }

        return $secret !== '' ? $secret : null;
    }

    /** Empreinte d'un code de secours: majuscules, sans tiret ni espace, avec le secret de l'application. */
    private function hash(string $code): string
    {
        return hash_hmac('sha256', strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? ''), $this->appSecret);
    }
}
