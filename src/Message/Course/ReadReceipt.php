<?php

namespace App\Message\Course;

/** Lire un ticket envoye, encore en attente de lecture. */
final class ReadReceipt implements CourseTask
{
    public function __construct(public readonly string $receiptPublicId)
    {
    }
}
