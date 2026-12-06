<?php

namespace App\MessageHandler\Course;

use App\Message\Course\ResearchProducts;
use App\Service\Course\CourseQueue;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/** Recherche des produits par Claude (commande app:courses:research-products), une seule a la fois par compte. */
#[AsMessageHandler]
final class ResearchProductsHandler
{
    public function __construct(
        private readonly CourseCommandRunner $runner,
        private readonly CourseQueue $queue,
    ) {
    }

    public function __invoke(ResearchProducts $message): void
    {
        $lock = $this->queue->taskLock('research_' . $message->userId);
        if (!$lock->acquire()) {
            return;
        }
        try {
            $this->runner->run(['command' => 'app:courses:research-products', '--user' => (string) $message->userId] + ($message->auto ? ['--auto' => true] : []));
        } finally {
            $lock->release();
        }
    }
}
