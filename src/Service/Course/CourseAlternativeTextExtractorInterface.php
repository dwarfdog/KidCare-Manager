<?php

namespace App\Service\Course;

/**
 * Un extracteur qui sait relire le meme fichier autrement (decoupe en colonnes, image adoucie).
 * Ces lectures de rechange ne sont demandees que si la premiere ne tombe pas juste avec le total.
 */
interface CourseAlternativeTextExtractorInterface
{
    /** @return iterable<string> textes de rechange, du plus probable au moins probable */
    public function alternatives(string $filePath): iterable;
}
