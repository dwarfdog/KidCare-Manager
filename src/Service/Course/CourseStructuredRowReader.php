<?php

namespace App\Service\Course;

use App\Entity\CourseImportProfile;
use App\Entity\CourseProduct;
use App\Entity\CourseReceiptLine;
use App\Model\CourseParsedLine;
use League\Csv\Reader;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Lecture des exports CSV/XLSX structures a colonnes fixes (ex: export de courses en ligne type Drive).
 * Reutilise league/csv (deja utilise par l'import bancaire) et phpoffice/phpspreadsheet (deja utilise
 * pour les exports Bank). Si aucun App\Entity\CourseImportProfile ne correspond, le texte concatene des
 * cellules est renvoye pour etre analyse par CourseReceiptParser comme un ticket en texte libre.
 */
final class CourseStructuredRowReader
{
    /** @return array{delimiter:string, headers:string[], rows:array<int,array<string,string>>} */
    public function inspectCsv(string $content): array
    {
        $content = PlainTextExtractor::utf8($content);
        $first = strtok($content, "\r\n") ?: '';
        $delimiters = [';' => substr_count($first, ';'), ',' => substr_count($first, ','), "\t" => substr_count($first, "\t")];
        arsort($delimiters);
        $delimiter = (string) array_key_first($delimiters);

        $csv = Reader::fromString($content);
        $csv->setDelimiter($delimiter);
        // L'en-tete est lu ici, et non par la bibliotheque: elle refuse deux colonnes de meme nom, et une
        // cellule vide en fin d'en-tete (« Produit;Prix;; », courant dans un export de tableur) compte
        // pour une colonne en double. Le fichier entier serait alors rejete, avec un message en anglais.
        $records = array_values(iterator_to_array($csv->getRecords(), false));
        $headers = $this->headers(array_shift($records) ?? []);
        $rows = [];
        foreach ($records as $record) {
            $row = [];
            foreach ($headers as $index => $header) {
                $row[$header] = trim((string) ($record[$index] ?? ''));
            }
            $rows[] = $row;
        }

        return ['delimiter' => $delimiter, 'headers' => $headers, 'rows' => $rows];
    }

    /**
     * Noms de colonnes uniques et jamais vides: une cellule vide devient « Colonne 3 », un nom repete
     * recoit son rang (« Prix (2) »).
     *
     * @param array<int|string, mixed> $cells
     *
     * @return list<string>
     */
    private function headers(array $cells): array
    {
        $headers = [];
        foreach (array_values($cells) as $index => $cell) {
            $name = trim((string) $cell);
            if ($name === '') {
                $name = 'Colonne ' . ($index + 1);
            }
            $unique = $name;
            for ($rank = 2; in_array($unique, $headers, true); ++$rank) {
                $unique = $name . ' (' . $rank . ')';
            }
            $headers[] = $unique;
        }

        return $headers;
    }

    /** @return array{headers:string[], rows:array<int,array<string,string>>} */
    public function inspectXlsx(string $filePath): array
    {
        CourseZipGuard::assertReasonable($filePath);
        $spreadsheet = IOFactory::load($filePath);
        $sheet = $spreadsheet->getActiveSheet();
        $data = $sheet->toArray(null, true, true, false);
        if ($data === []) {
            return ['headers' => [], 'rows' => []];
        }

        $headers = $this->headers(array_shift($data));
        $rows = [];
        foreach ($data as $rawRow) {
            $row = [];
            foreach ($headers as $index => $header) {
                $row[$header] = trim((string) ($rawRow[$index] ?? ''));
            }
            if (array_filter($row, static fn ($v) => $v !== '') !== []) {
                $rows[] = $row;
            }
        }

        return ['headers' => $headers, 'rows' => $rows];
    }

    /**
     * @param array<int,array<string,string>> $rows
     * @return CourseParsedLine[]
     */
    public function mapRowsToLines(array $rows, CourseImportProfile $profile): array
    {
        return $this->mapRows($rows, $profile->getMapping());
    }

    /**
     * Colonnes reconnues a leur en-tete quand aucun profil d'import n'est choisi ("Produit", "Quantite",
     * "Prix unitaire", "Total"...). Il faut au moins le libelle et le montant, sinon null.
     *
     * @param string[] $headers
     *
     * @return array<string, string>|null
     */
    public function guessMapping(array $headers): ?array
    {
        $wanted = [
            'unitPrice' => ['prix unitaire', 'prix unit', 'pu ttc', 'pu'],
            'quantity' => ['quantite', 'qte', 'qty'],
            'unit' => ['unite'],
            'label' => ['libelle', 'designation', 'produit', 'article', 'description', 'nom'],
            'total' => ['total', 'montant', 'prix'],
        ];
        $mapping = [];
        foreach ($wanted as $field => $words) {
            foreach ($headers as $header) {
                if (in_array($header, $mapping, true)) {
                    continue;
                }
                $plain = strtr(mb_strtolower(trim((string) $header)), ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'à' => 'a', 'â' => 'a', 'î' => 'i', 'ô' => 'o', 'û' => 'u', 'ù' => 'u', 'ç' => 'c', '.' => ' ', '_' => ' ']);
                foreach ($words as $word) {
                    if (CourseProductMatcher::containsWords($plain, $word)) {
                        $mapping[$field] = $header;
                        continue 3;
                    }
                }
            }
        }

        return isset($mapping['label'], $mapping['total']) ? $mapping : null;
    }

    /**
     * @param array<int,array<string,string>> $rows
     * @param array<string, string>           $mapping
     *
     * @return CourseParsedLine[]
     */
    public function mapRows(array $rows, array $mapping): array
    {
        $lines = [];
        foreach ($rows as $row) {
            $label = trim((string) ($row[$mapping['label'] ?? ''] ?? ''));
            if ($label === '') {
                continue;
            }
            $total = CourseNumbers::parse((string) ($row[$mapping['total'] ?? ''] ?? '0'));
            $quantity = isset($mapping['quantity']) ? CourseNumbers::parse((string) ($row[$mapping['quantity']] ?? '1')) : 1.0;
            $unit = isset($mapping['unit']) ? $this->normalizeUnit((string) ($row[$mapping['unit']] ?? '')) : CourseProduct::UNIT_PIECE;
            $unitPrice = isset($mapping['unitPrice']) && ($row[$mapping['unitPrice']] ?? '') !== ''
                ? CourseNumbers::parse((string) $row[$mapping['unitPrice']])
                : ($quantity > 0 ? round($total / $quantity, 4) : null);

            $lines[] = new CourseParsedLine($label, $quantity ?: 1.0, $unit, $unitPrice, $total, CourseReceiptLine::CONFIDENCE_HIGH);
        }

        return $lines;
    }

    /**
     * Concatene les cellules en texte libre pour un fichier structure sans profil de mapping connu,
     * afin de reutiliser le meme parseur heuristique que les tickets scannes.
     *
     * @param string[] $headers
     * @param array<int,array<string,string>> $rows
     */
    public function rowsToPlainText(array $headers, array $rows): string
    {
        $lines = [implode(' ', $headers)];
        foreach ($rows as $row) {
            $lines[] = implode(' ', array_map('strval', $row));
        }

        return implode("\n", $lines);
    }

    private function normalizeUnit(string $unit): string
    {
        $unit = strtoupper(trim($unit));

        return in_array($unit, ['KG', 'G', 'L', 'ML'], true)
            ? match ($unit) { 'KG' => CourseProduct::UNIT_KG, 'G' => CourseProduct::UNIT_G, 'L' => CourseProduct::UNIT_L, default => CourseProduct::UNIT_ML }
            : CourseProduct::UNIT_PIECE;
    }
}
