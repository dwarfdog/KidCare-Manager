<?php

namespace App\MessageHandler\Course;

use App\Message\Course\FindDayPrices;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/** Prix du jour d'une liste: la commande app:courses:day-prices, qui n'en laisse tourner qu'une a la fois par liste. */
#[AsMessageHandler]
final class FindDayPricesHandler
{
    public function __construct(
        private readonly CourseCommandRunner $runner,
    ) {
    }

    public function __invoke(FindDayPrices $message): void
    {
        $this->runner->run(['command' => 'app:courses:day-prices', '--list' => $message->listPublicId, '--store' => array_slice($message->storePublicIds, 0, 6)]);
    }
}
