<?php

namespace App\EventListener;

use App\Entity\CourseOffer;
use App\Entity\CoursePriceObservation;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Service\Course\CoursePriceObservationWriter;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * Garde le releve des prix a jour sans que personne n'ait a y penser: des qu'un ticket, une de ses lignes
 * ou une offre est enregistre, modifie ou supprime, ses prix sont refaits juste apres l'enregistrement.
 *
 * Tout passe par ici, quel que soit l'ecran ou la commande a l'origine du changement (confirmation,
 * correction d'un ticket confirme, archivage, reprise d'une ligne...). Seules les mises a jour en masse
 * ecrites en DQL (fusion de deux produits ou de deux magasins) n'y passent pas: elles deplacent elles-memes
 * les lignes du releve.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class CoursePriceObservationListener
{
    /** @var array<int, true> */
    private array $receiptIds = [];

    /** @var array<int, CourseReceipt> tickets pas encore numerotes quand ils sont reperes */
    private array $newReceipts = [];

    /** @var array<int, true> */
    private array $offerIds = [];

    /** @var array<int, CourseOffer> */
    private array $newOffers = [];

    /** Un prix public ou du web vient d'etre ecrit par Doctrine: les lecteurs doivent relire le releve. */
    private bool $observed = false;

    public function __construct(private readonly CoursePriceObservationWriter $writer)
    {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $unitOfWork = $args->getObjectManager()->getUnitOfWork();
        foreach ([...$unitOfWork->getScheduledEntityInsertions(), ...$unitOfWork->getScheduledEntityUpdates(), ...$unitOfWork->getScheduledEntityDeletions()] as $entity) {
            $receipt = $entity instanceof CourseReceipt ? $entity : ($entity instanceof CourseReceiptLine ? $entity->getReceipt() : null);
            if ($receipt !== null) {
                if ($receipt->getId() !== null) {
                    $this->receiptIds[$receipt->getId()] = true;
                } else {
                    $this->newReceipts[spl_object_id($receipt)] = $receipt;
                }
            }
            $this->observed = $this->observed || $entity instanceof CoursePriceObservation;
            if ($entity instanceof CourseOffer) {
                if ($entity->getId() !== null) {
                    $this->offerIds[$entity->getId()] = true;
                } else {
                    $this->newOffers[spl_object_id($entity)] = $entity;
                }
            }
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        foreach ($this->newReceipts as $receipt) {
            if ($receipt->getId() !== null) {
                $this->receiptIds[$receipt->getId()] = true;
            }
        }
        foreach ($this->newOffers as $offer) {
            if ($offer->getId() !== null) {
                $this->offerIds[$offer->getId()] = true;
            }
        }
        [$receiptIds, $offerIds] = [array_keys($this->receiptIds), array_keys($this->offerIds)];
        $this->receiptIds = $this->newReceipts = $this->offerIds = $this->newOffers = [];
        if ($receiptIds !== []) {
            $this->writer->syncReceipts($receiptIds);
        }
        if ($offerIds !== []) {
            $this->writer->syncOffers($offerIds);
        }
        if ($this->observed) {
            $this->observed = false;
            $this->writer->touch();
        }
    }
}
