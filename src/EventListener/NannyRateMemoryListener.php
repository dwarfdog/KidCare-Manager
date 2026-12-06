<?php

namespace App\EventListener;

use App\Entity\NannyRate;
use App\Repository\NannyRateRepository;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnClearEventArgs;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * Les tarifs gardes en memoire par NannyRateRepository (un chargement par nounou au lieu d'une requete par garde)
 * sont oublies des qu'un tarif est ajoute, modifie ou retire, et quand le gestionnaire d'entites est vide:
 * la demande suivante relit la base.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::onClear)]
final class NannyRateMemoryListener
{
    public function __construct(private readonly NannyRateRepository $rates)
    {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $unitOfWork = $args->getObjectManager()->getUnitOfWork();
        foreach ([$unitOfWork->getScheduledEntityInsertions(), $unitOfWork->getScheduledEntityUpdates(), $unitOfWork->getScheduledEntityDeletions()] as $entities) {
            foreach ($entities as $entity) {
                if ($entity instanceof NannyRate) {
                    $this->rates->forgetApplicableRates();

                    return;
                }
            }
        }
    }

    public function onClear(OnClearEventArgs $args): void
    {
        $this->rates->forgetApplicableRates();
    }
}
