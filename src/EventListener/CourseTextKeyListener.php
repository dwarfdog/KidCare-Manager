<?php

namespace App\EventListener;

use App\Entity\CourseChain;
use App\Entity\CourseProduct;
use App\Entity\CourseProductAlias;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseStoreAlias;
use App\Service\Course\CourseTextKey;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * Tient a jour l'empreinte des textes chiffres cherches ou compares en base, chaque fois que leur fiche est
 * enregistree.
 */
#[AsDoctrineListener(event: Events::onFlush)]
final class CourseTextKeyListener
{
    public function __construct(private readonly CourseTextKey $keys)
    {
    }

    public function onFlush(OnFlushEventArgs $event): void
    {
        $manager = $event->getObjectManager();
        $work = $manager->getUnitOfWork();
        foreach ([...$work->getScheduledEntityInsertions(), ...$work->getScheduledEntityUpdates()] as $entity) {
            if (!$entity instanceof CourseStoreAlias && !$entity instanceof CourseProductAlias && !$entity instanceof CourseChain && !$entity instanceof CourseProduct && !$entity instanceof CourseReceiptLine) {
                continue;
            }
            if ($entity->refreshTextKey($this->keys)) {
                $work->recomputeSingleEntityChangeSet($manager->getClassMetadata($entity::class), $entity);
            }
        }
    }
}
