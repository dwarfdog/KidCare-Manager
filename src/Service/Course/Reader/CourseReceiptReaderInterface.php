<?php

namespace App\Service\Course\Reader;

use App\Model\CourseParsedReceipt;

/**
 * Lecteur d'une forme de ticket (une enseigne, un support). Travaille sur le texte deja extrait.
 */
interface CourseReceiptReaderInterface
{
    public function name(): string;

    /** @param string[] $lines lignes non vides, espaces reduits */
    public function supports(array $lines, string $text): bool;

    /** @param string[] $lines */
    public function read(array $lines): CourseParsedReceipt;
}
