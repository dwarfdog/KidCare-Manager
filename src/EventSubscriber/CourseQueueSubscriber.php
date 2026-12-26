<?php

namespace App\EventSubscriber;

use App\Entity\CourseReceipt;
use App\Entity\CourseShoppingList;
use App\Message\Course\FindDayPrices;
use App\Message\Course\ReadReceipt;
use App\Message\Course\ReadReceiptWithClaude;
use App\Service\Course\CourseQueue;
use App\Service\Course\CourseReceiptImportService;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;

/**
 * La file des Courses, cote ouvrier: l'ouvrier lance a la demande (app:courses:work) s'arrete quand la
 * file est vide, et un travail abandonne apres ses essais laisse une trace lisible a l'ecran (ticket
 * au statut « Échec de l'analyse », recherche des prix refermee) au lieu de rester « en cours » pour toujours.
 */
final class CourseQueueSubscriber implements EventSubscriberInterface
{
    /** Mis a vrai par app:courses:work; un ouvrier permanent (messenger:consume) ne s'arrete pas seul. */
    public bool $stopWhenEmpty = false;

    public function __construct(
        private readonly CourseQueue $queue,
        private readonly ManagerRegistry $doctrine,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            WorkerRunningEvent::class => 'onRunning',
            WorkerMessageFailedEvent::class => 'onFailed',
        ];
    }

    public function onRunning(WorkerRunningEvent $event): void
    {
        // Un travail en attente de reprise compte encore: l'ouvrier l'attend.
        if ($this->stopWhenEmpty && $event->isWorkerIdle() && $this->queue->pendingCount() === 0) {
            $event->getWorker()->stop();
        }
    }

    public function onFailed(WorkerMessageFailedEvent $event): void
    {
        if ($event->willRetry()) {
            return;
        }
        $message = $event->getEnvelope()->getMessage();
        if (!$message instanceof ReadReceipt && !$message instanceof ReadReceiptWithClaude && !$message instanceof FindDayPrices) {
            return;
        }
        try {
            $manager = $this->doctrine->getManager();
            if (method_exists($manager, 'isOpen') && !$manager->isOpen()) {
                $this->doctrine->resetManager();
                $manager = $this->doctrine->getManager();
            }
            // Rien de ce que le travail avait commence n'est enregistre: seul son etat final l'est.
            $manager->clear();
            if ($message instanceof ReadReceipt) {
                $receipt = $manager->getRepository(CourseReceipt::class)->findOneBy(['publicId' => $message->receiptPublicId]);
                if ($receipt instanceof CourseReceipt && $receipt->getStatus() === CourseReceipt::STATUS_PROCESSING) {
                    $receipt->setStatus(CourseReceipt::STATUS_FAILED)->setProcessingErrors(['La lecture de ce ticket s\'est arrêtée sur une erreur inattendue, après plusieurs essais. Vous pouvez saisir ses lignes à la main, ou renvoyer le fichier.']);
                }
            } elseif ($message instanceof ReadReceiptWithClaude) {
                $receipt = $manager->getRepository(CourseReceipt::class)->findOneBy(['publicId' => $message->receiptPublicId]);
                if ($receipt instanceof CourseReceipt && !$receipt->isConfirmed() && !$receipt->isArchived()) {
                    CourseReceiptImportService::noteFailedReading($receipt, 'erreur inattendue');
                }
            } else {
                $list = $manager->getRepository(CourseShoppingList::class)->findOneBy(['publicId' => $message->listPublicId]);
                if ($list instanceof CourseShoppingList && $list->isRefreshingPrices()) {
                    $list->markPricesRefreshed('La recherche des prix s\'est arrêtée sur une erreur. Rien n\'a été changé.');
                }
            }
            $manager->flush();
        } catch (\Throwable) {
            // La file garde le travail dans ses echecs (messenger:failed:show): rien de plus a faire ici.
        }
    }
}
