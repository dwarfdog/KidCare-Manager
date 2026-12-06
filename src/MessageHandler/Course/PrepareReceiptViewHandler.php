<?php

namespace App\MessageHandler\Course;

use App\Entity\CourseReceipt;
use App\Message\Course\PrepareReceiptView;
use App\Repository\CourseReceiptRepository;
use App\Service\Course\CourseReceiptViewer;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/** Calcule a l'avance la position des lignes d'un ticket sur son image (gardee en cache, rien en base). */
#[AsMessageHandler]
final class PrepareReceiptViewHandler
{
    public function __construct(
        private readonly CourseReceiptRepository $receipts,
        private readonly CourseReceiptViewer $viewer,
    ) {
    }

    public function __invoke(PrepareReceiptView $message): void
    {
        $receipt = $this->receipts->findOneBy(['publicId' => $message->receiptPublicId]);
        if ($receipt instanceof CourseReceipt && !$receipt->isArchived() && $receipt->getStatus() !== CourseReceipt::STATUS_PROCESSING) {
            // Ne leve jamais d'erreur: sans lecture optique, l'ecran montrera l'image sans surbrillance.
            $this->viewer->layoutOf($receipt);
        }
    }
}
