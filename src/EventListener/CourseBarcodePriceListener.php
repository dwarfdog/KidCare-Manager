<?php

namespace App\EventListener;

use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Service\Course\CourseBarcodeLookup;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * Retire les prix publics d'un article dont le code-barres change ou disparait: ils ont ete releves pour l'ancien code,
 * donc pour un autre produit.
 *
 * Tout passe par ici, quel que soit l'ecran ou la commande a l'origine du changement. Les prix du nouveau code
 * s'obtiennent en les cherchant (CourseExternalPriceService::refreshPrices()). Avant CoursePriceObservationListener, qui
 * fait relire le releve apres un prix retire.
 */
#[AsDoctrineListener(event: Events::onFlush, priority: 10)]
final class CourseBarcodePriceListener
{
    public function onFlush(OnFlushEventArgs $event): void
    {
        $manager = $event->getObjectManager();
        $work = $manager->getUnitOfWork();
        foreach ($work->getScheduledEntityUpdates() as $product) {
            $change = $product instanceof CourseProduct ? ($work->getEntityChangeSet($product)['barcode'] ?? null) : null;
            // Le meme code ecrit avec ou sans zeros devant reste le meme code.
            if ($change === null || ($change[0] !== null && $change[1] !== null && CourseBarcodeLookup::same((string) $change[0], (string) $change[1]))) {
                continue;
            }
            foreach ($manager->getRepository(CoursePriceObservation::class)->findBy(['product' => $product, 'source' => CoursePriceObservation::SOURCE_PUBLIC]) as $price) {
                // Un prix deja passe a un autre article dans ce meme enregistrement le suit.
                if ($price->getProduct() === $product) {
                    $manager->remove($price);
                }
            }
        }
    }
}
