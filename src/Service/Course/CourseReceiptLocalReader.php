<?php

namespace App\Service\Course;

use App\Model\CourseParsedReceipt;
use App\Service\Course\Reader\CourseReceiptReaderInterface;

/**
 * Lecture d'un fichier de ticket par l'application seule: texte extrait (PDF, lecture optique), puis
 * lignes lues par le lecteur de l'enseigne. Ni base de donnees, ni Claude.
 *
 * C'est la lecture que fait l'import (App\Service\Course\CourseReceiptImportService) avant toute
 * relecture par Claude, et celle que rejoue le jeu de tickets de reference
 * (App\Command\CourseCorpusCommand): les deux passent par ici, pour que le jeu de reference mesure
 * bien ce que l'application fait.
 */
final class CourseReceiptLocalReader
{
    public function __construct(
        private readonly CourseReceiptExtractorResolver $extractorResolver,
        private readonly CourseReceiptParser $parser,
    ) {
    }

    /**
     * @param CourseReceiptReaderInterface[] $custom formats regles par l'utilisateur, essayes avant ceux de l'application
     *
     * @return array{text: string, parts: non-empty-list<CourseParsedReceipt>} le texte retenu et les tickets du fichier, dans l'ordre
     *
     * @throws \RuntimeException format non reconnu, ou aucun texte extrait
     */
    public function read(string $filePath, string $mimeType, string $extension, array $custom = []): array
    {
        $extractor = $this->extractorResolver->resolve($mimeType, $extension);
        if ($extractor === null) {
            throw new \RuntimeException(sprintf("Format de fichier non reconnu (%s). Formats acceptés : photo, PDF, TXT, DOCX, CSV, XLSX.", $extension !== '' ? '.' . $extension : $mimeType));
        }

        $rawText = $extractor->extract($filePath);
        $parts = $this->parser->parseAll($rawText, $custom);

        // La premiere lecture ne tombe pas juste avec le total: on essaie les autres lectures du meme
        // fichier (ticket coupe en deux morceaux, image adoucie) et on garde celle qui explique le mieux le total.
        if (self::quality($parts) < 2.0 && $extractor instanceof CourseAlternativeTextExtractorInterface) {
            foreach ($extractor->alternatives($filePath) as $alternative) {
                if (trim($alternative) === '') {
                    continue;
                }
                $candidate = $this->parser->parseAll($alternative, $custom);
                if (self::quality($candidate) > self::quality($parts) || trim($rawText) === '') {
                    $parts = $candidate;
                    $rawText = $alternative;
                }
                if (self::quality($parts) >= 2.0) {
                    break;
                }
            }
        }
        if (trim($rawText) === '') {
            throw new \RuntimeException("Aucun texte n'a pu être extrait de ce fichier. Vérifiez la qualité de la photo ou du scan, ou complétez le ticket à la main.");
        }

        return ['text' => $rawText, 'parts' => $parts];
    }

    /**
     * Note d'une lecture de fichier: celle de son ticket le moins bien lu (2 quand tous tombent juste).
     *
     * @param CourseParsedReceipt[] $parts
     */
    public static function quality(array $parts): float
    {
        return $parts === [] ? 0.0 : min(array_map(static fn (CourseParsedReceipt $part): float => $part->quality(), $parts));
    }
}
