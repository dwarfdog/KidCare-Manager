<?php

namespace App\MessageHandler\Course;

use App\Entity\CourseReceipt;
use App\Message\Course\ReadReceiptWithClaude;
use App\Repository\CourseReceiptRepository;
use App\Service\Course\Ai\CourseAiException;
use App\Service\Course\CourseQueue;
use App\Service\Course\CourseReceiptImportService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * Relecture d'un long ticket par Claude, demandee depuis l'ecran de relecture. Le ticket reste a relire pendant ce
 * temps; ses lignes sont remplacees a la fin. Un echec laisse une remarque sur le ticket et ne se rejoue jamais seul:
 * chaque demande est payante.
 */
#[AsMessageHandler]
final class ReadReceiptWithClaudeHandler
{
    /** Attente d'une autre demande a Claude en cours pour le meme ticket, en secondes. */
    private const WAIT = 120.0;

    public function __construct(
        private readonly CourseReceiptRepository $receipts,
        private readonly CourseReceiptImportService $importService,
        private readonly CourseQueue $queue,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(ReadReceiptWithClaude $message): void
    {
        $lock = $this->queue->receiptLock($message->receiptPublicId);
        if (!CourseQueue::waitFor($lock, self::WAIT)) {
            throw new UnrecoverableMessageHandlingException('Une autre lecture de ce ticket est en cours.');
        }
        try {
            $receipt = $this->receipts->findOneBy(['publicId' => $message->receiptPublicId]);
            $user = $receipt?->getUser();
            if (!$receipt instanceof CourseReceipt || $user === null || $receipt->isArchived() || $receipt->isConfirmed() || $receipt->getStatus() === CourseReceipt::STATUS_PROCESSING) {
                return;
            }
            try {
                $this->importService->rereadWithAiFromAttachment($user, $receipt);
            } catch (CourseAiException $exception) {
                if (!$receipt->isArchived() && !$receipt->isConfirmed()) {
                    CourseReceiptImportService::noteFailedReading($receipt, $exception->getMessage());
                }
            }
            $this->entityManager->flush();
        } catch (\Throwable $error) {
            // Pas de nouvel essai: les demandes deja envoyees seraient payees une seconde fois.
            throw new UnrecoverableMessageHandlingException('Relecture par Claude interrompue.', 0, $error);
        } finally {
            $lock->release();
        }
        $this->queue->prepareView($receipt);
    }
}
