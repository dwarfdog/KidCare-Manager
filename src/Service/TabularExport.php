<?php

namespace App\Service;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Ecrit une ligne d'un export CSV ou Excel. Un texte saisi ou venu d'une banque (« =… », « +… », « -… », « @… ») reste
 * un texte: un tableur ne le calcule pas a l'ouverture du fichier.
 */
final class TabularExport
{
    /** Un montant ecrit en texte (« -12,50 ») n'est pas une formule: il reste un nombre pour le tableur. */
    private const NUMBER = '/^[+-]?\d+(?:[.,]\d+)?$/D';

    /**
     * Le caractere d'echappement de fputcsv est vide: avec « \ », un guillemet du texte fermerait la case, et la suite
     * du texte passerait dans la case voisine.
     *
     * @param resource $handle
     * @param array<int, mixed> $cells
     */
    public static function csv($handle, array $cells): void
    {
        fputcsv($handle, array_map(static fn (mixed $cell): mixed => is_string($cell) ? self::text(FrenchNumber::plain($cell)) : $cell, $cells), ';', '"', '');
    }

    /**
     * Les textes sont ecrits comme textes, les nombres comme nombres; une case nulle reste vide.
     *
     * @param array<int, string|int|float|null> $cells
     */
    public static function xlsx(Worksheet $sheet, int $line, array $cells): void
    {
        foreach (array_values($cells) as $index => $cell) {
            if ($cell !== null && $cell !== '') {
                $sheet->setCellValueExplicit([$index + 1, $line], is_string($cell) ? FrenchNumber::plain($cell) : $cell, is_string($cell) ? DataType::TYPE_STRING : DataType::TYPE_NUMERIC);
            }
        }
    }

    /** L'apostrophe est la marque de texte des tableurs. */
    private static function text(string $cell): string
    {
        return preg_match('/^\s*[=+\-@]|^[\t\r\n]/u', $cell) === 1 && preg_match(self::NUMBER, $cell) !== 1 ? "'" . $cell : $cell;
    }
}
