<?php

namespace App\MessageHandler\Course;

use App\Message\Course\FindDayPrices;
use App\Service\Course\CourseQueue;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/** Prix du jour d'une liste (commande app:courses:day-prices), une seule recherche a la fois par liste. */
#[AsMessageHandler]
final class FindDayPricesHandler
{
    public function __construct(
        private readonly CourseCommandRunner $runner,
        private readonly CourseQueue $queue,
    ) {
    }

    public function __invoke(FindDayPrices $message): void
    {
        $lock = $this->queue->taskLock('day_prices_' . $message->listPublicId);
        if (!$lock->acquire()) {
            return;
        }
        try {
            $this->runner->run(['command' => 'app:courses:day-prices', '--list' => $message->listPublicId, '--store' => array_slice($message->storePublicIds, 0, 6)]);
        } finally {
            $lock->release();
        }
    }
}
