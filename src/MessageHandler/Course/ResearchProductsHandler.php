<?php

namespace App\MessageHandler\Course;

use App\Message\Course\ResearchProducts;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Recherche des produits par Claude: la commande app:courses:research-products, qui n'en laisse tourner qu'une a la
 * fois par compte.
 */
#[AsMessageHandler]
final class ResearchProductsHandler
{
    public function __construct(
        private readonly CourseCommandRunner $runner,
    ) {
    }

    public function __invoke(ResearchProducts $message): void
    {
        $this->runner->run(['command' => 'app:courses:research-products', '--user' => (string) $message->userId] + ($message->auto ? ['--auto' => true] : []));
    }
}
