<?php

namespace App\Message\Course;

/** Retrouver a l'avance la position des lignes d'un ticket sur son image, pour l'ecran de relecture. */
final class PrepareReceiptView implements CourseTask
{
    public function __construct(public readonly string $receiptPublicId)
    {
    }
}
