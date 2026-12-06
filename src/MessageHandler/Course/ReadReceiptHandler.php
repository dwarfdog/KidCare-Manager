<?php

namespace App\MessageHandler\Course;

use App\Entity\CourseReceipt;
use App\Message\Course\ReadReceipt;
use App\Repository\CourseReceiptRepository;
use App\Service\Course\Ai\CourseProductResearchLauncher;
use App\Service\Course\CourseQueue;
use App\Service\Course\CourseReceiptImportService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Lit un ticket en attente. Un verrou par ticket garantit qu'il n'est lu qu'une fois, meme si deux
 * ouvriers tournent ou si l'utilisateur appuie sur « Lire maintenant » au meme moment. Une erreur
 * inattendue remonte: la file reessaie (voir config/packages/messenger.yaml), puis le ticket passe au statut
 * « Echec de l'analyse » (App\EventSubscriber\CourseQueueSubscriber).
 */
#[AsMessageHandler]
final class ReadReceiptHandler
{
    public function __construct(
        private readonly CourseReceiptRepository $receipts,
        private readonly CourseReceiptImportService $importService,
        private readonly CourseProductResearchLauncher $researchLauncher,
        private readonly CourseQueue $queue,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(ReadReceipt $message): void
    {
        $lock = $this->queue->receiptLock($message->receiptPublicId);
        if (!$lock->acquire()) {
            // Deja en cours de lecture ailleurs.
            return;
        }
        try {
            $receipt = $this->receipts->findOneBy(['publicId' => $message->receiptPublicId]);
            if (!$receipt instanceof CourseReceipt || $receipt->getStatus() !== CourseReceipt::STATUS_PROCESSING || $receipt->isArchived()) {
                return;
            }
            $this->importService->readPending($receipt);
            $this->entityManager->flush();
            // L'image et la position des lignes sont pretes avant que l'ecran de relecture ne les demande.
            $this->queue->prepareView($receipt);
            foreach ($this->importService->siblings() as $sibling) {
                $this->queue->prepareView($sibling);
            }
            // Les produits crees par un ticket confirme sans relecture sont recherches a leur tour, si c'est active.
            if ($receipt->getUser() !== null) {
                $this->researchLauncher->launchIfDue($receipt->getUser());
            }
        } finally {
            $lock->release();
        }
    }
}
