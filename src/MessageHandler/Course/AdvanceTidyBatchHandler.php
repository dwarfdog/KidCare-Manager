<?php

namespace App\MessageHandler\Course;

use App\Message\Course\AdvanceTidyBatch;
use App\Service\Course\Ai\CourseTidyBatch;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Reprend les rangements complets envoyes par lot; un seul passage a la fois par compte (verrou de CourseTidyBatch).
 */
#[AsMessageHandler]
final class AdvanceTidyBatchHandler
{
    public function __construct(private readonly CourseTidyBatch $batch)
    {
    }

    public function __invoke(AdvanceTidyBatch $message): void
    {
        $this->batch->advanceAll();
    }
}
