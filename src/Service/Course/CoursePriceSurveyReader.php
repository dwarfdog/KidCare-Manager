<?php

namespace App\Service\Course;

use App\Service\Course\CoursePriceSurveyFormat as Format;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Relit un fichier « Relevé de prix » rempli. Il ne dit que ce que le fichier contient: a qui sont les articles
 * et les magasins, et ce qui peut etre enregistre, se decide dans CoursePriceSurveyImporter.
 *
 * @phpstan-type SurveyCell array{ref: string, value: float|string, formula: bool}
 * @phpstan-type SurveyStore array{id: string, name: string, intact: bool, moved: bool, date: SurveyCell|null}
 * @phpstan-type SurveyRow array{line: int, id: ?string, unit: string, label: string, intact: bool, moved: bool, cells: array<int, SurveyCell>}
 * @phpstan-type Survey array{account: string, articles: int, storeCount: int, stores: list<SurveyStore>, rows: list<SurveyRow>}
 */
final class CoursePriceSurveyReader
{
    public const MAX_UPLOAD = 5 * 1024 * 1024;
    /** Taille maximale une fois decompresse: un releve de la plus grande taille permise en est loin. */
    private const MAX_UNPACKED = 25 * 1024 * 1024;
    private const MAX_LINES = 20000;
    private const MAX_COLUMNS = 400;
    private const MAX_CELLS = 150_000;
    private const NOT_OURS = 'Ce fichier n\'est pas un relevé de prix de l\'application, ou sa ligne et sa colonne masquées ont été supprimées. Repartez du fichier téléchargé ici.';

    /**
     * @return Survey
     *
     * @throws \DomainException message pour l'utilisateur, quand le fichier est refuse
     */
    public function read(string $path): array
    {
        $this->guard($path);
        try {
            $reader = new Xlsx();
            $reader->setReadDataOnly(true)->setReadEmptyCells(false)->setReadFilter(new CourseCellLimit(self::MAX_CELLS, self::MAX_LINES, self::MAX_COLUMNS));
            $book = $reader->load($path);
        } catch (CourseReadingException $error) {
            throw new \DomainException($error->getMessage());
        } catch (\Throwable) {
            throw new \DomainException('Ce fichier .xlsx n\'a pas pu être lu : il est peut-être abîmé ou protégé par un mot de passe.');
        }
        try {
            foreach ($book->getAllSheets() as $sheet) {
                $survey = $this->sheet($sheet);
                if ($survey !== null) {
                    return $survey;
                }
            }
        } finally {
            $book->disconnectWorksheets();
        }
        throw new \DomainException(self::NOT_OURS);
    }

    /**
     * Le prix ecrit dans une case: « 1,89 », « 1.89 », « 1,89 € »… null quand ce n'est pas un nombre.
     *
     * @param SurveyCell $cell
     */
    public static function price(array $cell): ?float
    {
        if ($cell['formula']) {
            return null;
        }
        if (is_float($cell['value'])) {
            return $cell['value'];
        }
        $text = (string) preg_replace('/(?:€|eur|euros?)$/iu', '', (string) preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', $cell['value']));

        $number = preg_match('/^[+-]?\d+(?:[.,]\d+)?$/', $text) === 1 ? (float) str_replace(',', '.', $text) : null;

        return $number !== null && is_finite($number) ? $number : null;
    }

    /**
     * La date ecrite dans une case; null quand elle est illisible.
     *
     * @param SurveyCell $cell
     */
    public static function date(array $cell): ?\DateTimeImmutable
    {
        if ($cell['formula']) {
            return null;
        }
        $date = null;
        if (is_float($cell['value'])) {
            // Du 01/01/2000 au 31/12/2099, en numero de jour des tableurs.
            if ($cell['value'] < 36526 || $cell['value'] >= 73051) {
                return null;
            }
            $date = new \DateTimeImmutable(ExcelDate::excelToDateTimeObject(floor($cell['value']))->format('Y-m-d'));
        } elseif (preg_match('#^\s*(\d{1,2})[/.\- ](\d{1,2})[/.\- ](\d{2}|\d{4})\s*$#', $cell['value'], $part) === 1) {
            $date = CourseDates::of((int) $part[3] + (strlen($part[3]) === 2 ? 2000 : 0), (int) $part[2], (int) $part[1]);
        } elseif (preg_match('#^\s*(\d{4})-(\d{1,2})-(\d{1,2})\s*$#', $cell['value'], $part) === 1) {
            $date = CourseDates::of((int) $part[1], (int) $part[2], (int) $part[3]);
        }

        return $date;
    }

    /** Refuse, avant toute lecture, ce qui n'est pas un classeur .xlsx simple et de taille raisonnable. */
    private function guard(string $path): void
    {
        $size = @filesize($path);
        if ($size === false || $size === 0) {
            throw new \DomainException('Ce fichier est vide.');
        }
        if ($size > self::MAX_UPLOAD) {
            throw new \DomainException(sprintf('Ce fichier est trop lourd (limite : %d Mo).', intdiv(self::MAX_UPLOAD, 1048576)));
        }
        try {
            CourseZipGuard::assertReasonable($path);
        } catch (CourseReadingException $error) {
            throw new \DomainException($error->getMessage());
        }
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            throw new \DomainException('Seul un fichier Excel .xlsx est accepté (pas .xls, .ods, .csv ni .pdf). Dans votre tableur, enregistrez au format « Classeur Excel (.xlsx) ».');
        }
        $total = 0;
        $names = [];
        for ($index = 0; $index < $zip->numFiles; ++$index) {
            $entry = $zip->statIndex($index);
            $total += (int) ($entry['size'] ?? 0);
            $names[] = strtolower((string) ($entry['name'] ?? ''));
        }
        $types = in_array('[content_types].xml', $names, true) && $total <= self::MAX_UNPACKED ? (string) $zip->getFromName('[Content_Types].xml') : '';
        $zip->close();
        if ($total > self::MAX_UNPACKED) {
            throw new \DomainException('Ce fichier est trop volumineux une fois décompressé pour être un relevé de prix.');
        }
        if (stripos($types, 'macroEnabled') !== false || array_filter($names, static fn (string $name): bool => str_contains($name, 'vbaproject') || str_contains($name, 'macrosheets/')) !== []) {
            throw new \DomainException('Ce fichier contient des macros : il est refusé. Enregistrez-le au format « Classeur Excel (.xlsx) », sans macros.');
        }
        if ($types === '' || !in_array('xl/workbook.xml', $names, true)) {
            throw new \DomainException('Seul un fichier Excel .xlsx est accepté. Dans votre tableur, enregistrez au format « Classeur Excel (.xlsx) ».');
        }
    }

    /** @return Survey|null null quand la feuille n'est pas un releve */
    private function sheet(Worksheet $sheet): ?array
    {
        // Tout en memoire une fois: lignes, puis colonnes.
        $grid = [];
        $marker = null;
        foreach ($sheet->getCoordinates(false) as $ref) {
            $cell = $sheet->getCell($ref);
            $read = self::cell($cell);
            if ($read === null) {
                continue;
            }
            $column = Coordinate::columnIndexFromString($cell->getColumn());
            $grid[$cell->getRow()][$column] = $read;
            if ($marker === null && is_string($read['value']) && str_starts_with($read['value'], Format::MARKER . '|')) {
                $marker = [$cell->getRow(), $column, explode('|', $read['value'])];
            }
        }
        if ($marker === null) {
            return null;
        }
        ksort($grid);
        [$idsLine, $idColumn, $head] = $marker;
        if (($head[1] ?? '') !== Format::VERSION) {
            throw new \DomainException('Ce relevé vient d\'une autre version de l\'application : téléchargez un nouveau fichier.');
        }

        $heads = [];
        foreach ($grid as $line => $cells) {
            $value = $cells[$idColumn]['value'] ?? null;
            if (is_string($value) && in_array($value, [Format::ROW_STORE, Format::ROW_DATE, Format::ROW_HEADINGS], true)) {
                $heads[$value] ??= $line;
            }
        }
        if (count($heads) !== 3) {
            throw new \DomainException(self::NOT_OURS);
        }

        // Colonnes « Nouveau prix », reconnues par leur identifiant ou qu'elles soient.
        $ids = $grid[$idsLine];
        ksort($ids);
        $names = [];
        foreach ($ids as $column => $cell) {
            $part = explode('|', (string) $cell['value']);
            if ($part[0] === 'old' && isset($part[1])) {
                $names[$part[1]] ??= $column;
            }
        }
        $stores = [];
        $ranks = [];
        foreach ($ids as $column => $cell) {
            $part = explode('|', (string) $cell['value']);
            if ($part[0] !== 'new' || count($part) !== 4) {
                continue;
            }
            $nameColumn = $names[$part[1]] ?? null;
            $name = $nameColumn !== null ? self::string($grid[$heads[Format::ROW_STORE]][$nameColumn] ?? null) : '';
            $stores[$column] = [
                'id' => $part[1],
                'name' => $name,
                'intact' => Format::check($part[1], $part[2], $name) === $part[3],
                // Les trois colonnes d'un magasin vont ensemble.
                'moved' => $nameColumn === null || $column - $nameColumn !== 2,
                'date' => $grid[$heads[Format::ROW_DATE]][$column] ?? null,
            ];
            $ranks[$column] = (int) $part[2];
        }
        if ($stores === []) {
            throw new \DomainException(self::NOT_OURS);
        }
        foreach (Format::moved($ranks) as $column => $_) {
            $stores[$column]['moved'] = true;
        }

        $first = min(array_keys($stores));
        $rows = [];
        $ranks = [];
        foreach ($grid as $line => $cells) {
            if ($line <= $heads[Format::ROW_HEADINGS]) {
                continue;
            }
            $part = explode('|', self::string($cells[$idColumn] ?? null));
            $prices = [];
            foreach (array_keys($stores) as $index => $column) {
                if (isset($cells[$column])) {
                    $prices[$index] = $cells[$column];
                }
            }
            $texts = [];
            foreach ([$idColumn + 1, $idColumn + 2] as $column) {
                if ($column < $first && isset($cells[$column])) {
                    $texts[] = self::string($cells[$column]);
                }
            }
            $label = implode("\n", $texts);
            if (count($part) === 4) {
                $ranks[count($rows)] = (int) $part[2];
                $rows[] = [
                    'line' => $line, 'id' => $part[0], 'unit' => $part[1], 'label' => $label, 'moved' => false, 'cells' => $prices,
                    'intact' => in_array($part[1], Format::UNITS, true) && Format::check($part[0], $part[1] . '|' . $part[2], $label) === $part[3],
                ];
            } elseif ($prices !== []) {
                // Ligne ajoutee a la main, ou dont l'identifiant a disparu.
                $rows[] = ['line' => $line, 'id' => null, 'unit' => '', 'label' => $label, 'moved' => false, 'cells' => $prices, 'intact' => false];
            }
        }
        foreach (Format::moved($ranks) as $index => $_) {
            $rows[$index]['moved'] = true;
        }

        return ['account' => $head[2] ?? '', 'articles' => (int) ($head[3] ?? 0), 'storeCount' => (int) ($head[4] ?? 0), 'stores' => array_values($stores), 'rows' => array_values($rows)];
    }

    /** @return SurveyCell|null null pour une case vide */
    private static function cell(Cell $cell): ?array
    {
        $value = $cell->getValue();
        $value = $value instanceof RichText ? $value->getPlainText() : $value;
        if ($value === null || (is_string($value) && preg_match('/^[\s\x{00A0}\x{202F}]*$/u', $value) === 1)) {
            return null;
        }

        return [
            'ref' => $cell->getCoordinate(),
            'value' => is_int($value) || is_float($value) ? (float) $value : (is_scalar($value) ? (is_bool($value) ? ($value ? 'VRAI' : 'FAUX') : (string) $value) : '?'),
            'formula' => $cell->getDataType() === DataType::TYPE_FORMULA,
        ];
    }

    /** @param SurveyCell|null $cell */
    private static function string(?array $cell): string
    {
        return $cell !== null ? (string) $cell['value'] : '';
    }
}
