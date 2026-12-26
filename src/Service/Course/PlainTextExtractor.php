<?php

namespace App\Service\Course;

final class PlainTextExtractor implements CourseTextExtractorInterface
{
    /** Taille maximale d'un ticket en texte: un long ticket en occupe quelques kilo-octets. */
    public const MAX_BYTES = 2 * 1024 * 1024;

    public function supports(string $mimeType, string $extension): bool
    {
        return $mimeType === 'text/plain' || strtolower($extension) === 'txt';
    }

    public function extract(string $filePath): string
    {
        if ((int) @filesize($filePath) > self::MAX_BYTES) {
            throw new CourseReadingException(sprintf('Ce fichier texte est trop long pour être un ticket (limite : %d Mo).', intdiv(self::MAX_BYTES, 1048576)));
        }

        return self::utf8((string) file_get_contents($filePath));
    }

    /**
     * Texte en UTF-8, quel que soit l'encodage du fichier.
     *
     * Un fichier enregistre par Windows (Windows-1252, ou UTF-16 avec marque d'ordre) perdrait sinon toutes ses lignes
     * accentuees a la lecture.
     */
    public static function utf8(string $content): string
    {
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            return substr($content, 3);
        }
        if (str_starts_with($content, "\xFF\xFE") || str_starts_with($content, "\xFE\xFF")) {
            return (string) mb_convert_encoding(substr($content, 2), 'UTF-8', str_starts_with($content, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE');
        }

        return mb_check_encoding($content, 'UTF-8') ? $content : (string) mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
    }
}
