<?php

namespace App\Message\Course;

/** Faire relire un long ticket par Claude, a la demande: plusieurs demandes, trop longues pour une page. */
final class ReadReceiptWithClaude implements CourseTask
{
    public function __construct(public readonly string $receiptPublicId)
    {
    }
}
