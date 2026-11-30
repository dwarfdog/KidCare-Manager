<?php

namespace App\Service;

use App\Entity\Care;
use App\Entity\UserNotification;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Alerte "Garde imminente": une seule par garde, et elle suit sa garde.
 *
 * Modifier une garde l'archive et en cree une nouvelle, avec un autre identifiant: sans ce suivi,
 * l'alerte deja creee resterait telle quelle et la garde modifiee en recevrait une seconde.
 *
 * - garde supprimee ou annulee: son alerte non lue disparait;
 * - garde modifiee: l'alerte non lue passe a la nouvelle garde, avec sa date et son heure;
 * - une alerte deja lue n'est jamais modifiee a l'ecran. Si la garde garde la meme date et la meme
 *   heure de debut, l'alerte lue vaut aussi pour la nouvelle garde (pas de nouvelle alerte); si
 *   l'horaire change, une nouvelle alerte sera creee a l'approche de la garde.
 *
 * Rien n'est enregistre ici: l'appelant fait le flush avec le reste de son operation.
 */
final class CareUpcomingAlerts
{
    private const PREFIX = 'care_upcoming:';

    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public static function key(Care $care): string
    {
        return self::PREFIX . $care->getPublicId();
    }

    public static function message(Care $care): string
    {
        return sprintf(
            'Une garde avec %s débute le %s à %s.',
            $care->getNannyDisplayName(),
            $care->getDate()->format('d/m/Y'),
            $care->getStartTime()->format('H:i'),
        );
    }

    /** La garde n'aura pas lieu (supprimee ou annulee): son alerte non lue disparait. */
    public function forget(Care $care): void
    {
        foreach ($this->alertsOf($care) as $alert) {
            if (!$alert->isRead()) {
                $this->entityManager->remove($alert);
            }
        }
    }

    /**
     * La garde est remplacee par $segments (meme garde, modifiee).
     *
     * @param Care[] $segments
     */
    public function follow(Care $previous, array $segments): void
    {
        $target = array_values($segments)[0] ?? null;
        if (!$target instanceof Care || $target->isCancelled()) {
            $this->forget($previous);

            return;
        }
        $sameStart = $previous->getStartDateTime() == $target->getStartDateTime();
        $carried = false;
        foreach ($this->alertsOf($previous) as $alert) {
            if ($alert->isRead()) {
                if ($sameStart && !$carried) {
                    $alert->setDedupeKey(self::key($target));
                    $carried = true;
                }
                continue;
            }
            if ($carried) {
                // Une seule alerte par garde: un eventuel doublon non lu ne suit pas.
                $this->entityManager->remove($alert);
                continue;
            }
            $alert->setDedupeKey(self::key($target))->setMessage(self::message($target));
            $carried = true;
        }
    }

    /**
     * Alertes de cette garde, les non lues d'abord, puis les plus recentes. Les alertes creees avant le
     * 29/11/2026 portaient en plus la date du jour dans leur identifiant: elles sont reconnues aussi.
     *
     * @return UserNotification[]
     */
    private function alertsOf(Care $care): array
    {
        $alerts = $this->entityManager->createQueryBuilder()
            ->select('n')
            ->from(UserNotification::class, 'n')
            ->andWhere('n.user = :user')
            ->andWhere('n.dedupeKey = :key OR n.dedupeKey LIKE :dated')
            ->setParameter('user', $care->getUser())
            ->setParameter('key', self::key($care))
            ->setParameter('dated', self::key($care) . ':%')
            ->orderBy('n.id', 'DESC')
            ->getQuery()
            ->getResult();
        usort($alerts, static fn (UserNotification $a, UserNotification $b): int => [$a->isRead(), -$a->getId()] <=> [$b->isRead(), -$b->getId()]);

        return $alerts;
    }
}
