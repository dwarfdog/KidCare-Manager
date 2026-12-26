<?php

namespace App\Service\Course;

use PhpOffice\PhpWord\Element\AbstractContainer;
use PhpOffice\PhpWord\Element\Link;
use PhpOffice\PhpWord\Element\Row;
use PhpOffice\PhpWord\Element\Table;
use PhpOffice\PhpWord\Element\Text;
use PhpOffice\PhpWord\Element\TextBreak;
use PhpOffice\PhpWord\Element\TextRun;
use PhpOffice\PhpWord\Element\Title;
use PhpOffice\PhpWord\IOFactory;

final class DocxTextExtractor implements CourseTextExtractorInterface
{
    /** Nombre de balises au plus dans une partie du document: chacune occupe environ un kilo-octet une fois lue. */
    private const MAX_TAGS = 80_000;

    public function supports(string $mimeType, string $extension): bool
    {
        return $mimeType === 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
            || strtolower($extension) === 'docx';
    }

    public function extract(string $filePath): string
    {
        CourseZipGuard::assertReasonable($filePath);
        CourseZipGuard::assertFewTags($filePath, self::MAX_TAGS);
        $phpWord = IOFactory::load($filePath, 'Word2007');
        $lines = [];
        foreach ($phpWord->getSections() as $section) {
            $this->collectText($section, $lines);
        }

        // La bibliotheque rend le texte avec ses caracteres speciaux codes (« &amp; » pour « & », « &#039; » pour une apostrophe).
        $lines = array_map(static fn (string $line): string => htmlspecialchars_decode($line, ENT_QUOTES), $lines);

        return implode("\n", array_filter($lines, static fn (string $l) => trim($l) !== ''));
    }

    /** @param string[] $lines */
    private function collectText(AbstractContainer $container, array &$lines): void
    {
        foreach ($container->getElements() as $element) {
            if ($element instanceof Title) {
                $title = $element->getText();
                array_push($lines, ...($title instanceof TextRun ? $this->runLines($title) : [(string) $title]));
            } elseif ($element instanceof Text || $element instanceof Link) {
                $lines[] = (string) $element->getText();
            } elseif ($element instanceof TextBreak) {
                $lines[] = '';
            } elseif ($element instanceof TextRun) {
                array_push($lines, ...$this->runLines($element));
            } elseif ($element instanceof Table) {
                foreach ($element->getRows() as $row) {
                    array_push($lines, ...$this->rowLines($row));
                }
            } elseif ($element instanceof AbstractContainer) {
                $this->collectText($element, $lines);
            }
        }
    }

    /**
     * Lignes d'un paragraphe: un retour a la ligne en commence une autre.
     *
     * @return list<string>
     */
    private function runLines(TextRun $run): array
    {
        $text = '';
        foreach ($run->getElements() as $child) {
            if ($child instanceof Text || $child instanceof Link) {
                $text .= $child->getText();
            } elseif ($child instanceof TextBreak) {
                $text .= "\n";
            }
        }

        return explode("\n", $text);
    }

    /**
     * Lignes d'une rangee de tableau: les cellules cote a cote font une meme ligne (« libelle prix »). Quand elles portent
     * plusieurs lignes, la premiere de chacune va avec la premiere des autres, et ainsi de suite.
     *
     * @return list<string>
     */
    private function rowLines(Row $row): array
    {
        $cells = [];
        foreach ($row->getCells() as $cell) {
            $cellLines = [];
            $this->collectText($cell, $cellLines);
            $cells[] = $cellLines;
        }
        $lines = [];
        for ($index = 0, $count = max([0, ...array_map(count(...), $cells)]); $index < $count; ++$index) {
            $lines[] = trim(implode(' ', array_filter(array_map(static fn (array $cell): string => trim($cell[$index] ?? ''), $cells), static fn (string $text): bool => $text !== '')));
        }

        return $lines;
    }
}
