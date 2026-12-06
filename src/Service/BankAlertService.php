<?php

namespace App\Service;

use App\Entity\BankAlertSetting;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Repository\BankAlertSettingRepository;
use App\Repository\BankTransactionRepository;
use App\Repository\UserNotificationRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Alerte unique du module Bank: "operation a verifier".
 *
 * Une occurrence de recurrence ou une echeance de pret passe en "reelle" toute seule a sa date.
 * Si elle n'est toujours pas verifiee apres le delai regle, une notification est creee, une seule
 * fois pour cette operation. Elle se ferme quand l'operation est verifiee ou archivee, et ne peut
 * revenir que si la verification est retiree.
 */
final class BankAlertService
{
    private const KEY_PREFIX = 'bank_unverified:';

    public function __construct(
        private readonly BankAlertSettingRepository $settings,
        private readonly BankTransactionRepository $transactions,
        private readonly UserNotificationRepository $notifications,
        private readonly BankEncryptionService $encryption,
        private readonly EntityManagerInterface $entityManager,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    /** Reglage global de l'utilisateur, cree avec les valeurs par defaut s'il n'existe pas encore. */
    public function globalSetting(User $user): BankAlertSetting
    {
        $setting = $this->settings->findGlobalForUser($user);
        if ($setting === null) {
            $setting = (new BankAlertSetting())->setUser($user);
            $this->entityManager->persist($setting);
        }

        return $setting;
    }

    /**
     * @return list<array{key: string, kind: string, title: string, message: string, link: string}>
     */
    public function evaluate(User $user, ?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $global = $this->globalSetting($user);
        // Les operations anterieures a l'activation de l'alerte ne sont pas signalees une a une.
        $baseline = \DateTimeImmutable::createFromInterface($global->getCreatedAt())->setTime(0, 0);

        $overrides = [];
        foreach ($this->settings->findAllForUser($user) as $setting) {
            if (!$setting->isGlobal()) {
                $overrides[$setting->getTargetType() . ':' . $setting->getTargetPublicId()] = $setting;
            }
        }

        $alerts = [];
        foreach ($this->transactions->findUnverifiedGenerated($user, $today) as $transaction) {
            $date = \DateTimeImmutable::createFromInterface($transaction->getDate())->setTime(0, 0);
            if ($date < $baseline) {
                continue;
            }

            $setting = $this->settingFor($transaction, $overrides) ?? $global;
            if (!$setting->isActive() || $date > $today->modify('-' . $setting->getDelayDays() . ' days')) {
                continue;
            }

            $label = $this->encryption->decrypt($transaction->getEncryptedLabel());
            $alerts[] = [
                'key' => self::KEY_PREFIX . $transaction->getPublicId(),
                'kind' => 'warning',
                'title' => 'Opération à vérifier',
                'message' => sprintf(
                    '« %s » (%s €) est passée en réelle automatiquement le %s et n\'est toujours pas vérifiée.',
                    $label !== '' ? $label : 'Opération',
                    number_format($transaction->getAmount(), 2, ',', ' '),
                    $date->format('d/m/Y'),
                ),
                'link' => $this->urls->generate('app_bank_account_show', [
                    'publicId' => $transaction->getAccount()->getPublicId(),
                    'focus' => $transaction->getPublicId(),
                ]),
            ];
        }

        return $alerts;
    }

    /**
     * A appeler quand une operation est verifiee, de-verifiee ou archivee: la notification suit.
     * Verifiee ou archivee: la notification est marquee lue. Verification retiree: elle est
     * supprimee, pour que la situation puisse etre signalee de nouveau.
     */
    public function onTransactionChanged(User $user, BankTransaction $transaction): void
    {
        $notification = $this->notifications->findOneByDedupe($user, self::KEY_PREFIX . $transaction->getPublicId());
        if ($notification === null) {
            return;
        }

        if ($transaction->isVerified() || $transaction->isArchived()) {
            $notification->markRead();
        } else {
            $this->entityManager->remove($notification);
        }
    }

    /**
     * @param array<string, BankAlertSetting> $overrides
     */
    private function settingFor(BankTransaction $transaction, array $overrides): ?BankAlertSetting
    {
        $rule = $transaction->getRecurringRule();
        if ($rule !== null) {
            return $overrides[BankAlertSetting::TARGET_RECURRING . ':' . $rule->getPublicId()] ?? null;
        }
        $loan = $transaction->getLoanAccount();
        if ($loan !== null) {
            return $overrides[BankAlertSetting::TARGET_LOAN . ':' . $loan->getPublicId()] ?? null;
        }

        return null;
    }
}
