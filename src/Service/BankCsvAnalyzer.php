<?php

namespace App\Service;

use App\Model\BankIncomingLine;

/**
 * Lit un fichier d'operations exporte par une banque, quel que soit son format: reconnait le separateur,
 * l'encodage, la ligne d'en-tete, la colonne et le format des dates, le libelle et le ou les montants.
 * Le resultat de la detection est toujours montre a l'utilisateur, qui peut le corriger avant l'import.
 */
final class BankCsvAnalyzer
{
    public const MAX_SIZE = 5_000_000;
    public const DATE_FORMATS = [
        'd/m/Y' => 'jj/mm/aaaa',
        'd/m/y' => 'jj/mm/aa',
        'Y-m-d' => 'aaaa-mm-jj',
        'd-m-Y' => 'jj-mm-aaaa',
        'd.m.Y' => 'jj.mm.aaaa',
        'm/d/Y' => 'mm/jj/aaaa',
        'Ymd' => 'aaaammjj',
    ];
    private const DELIMITERS = [';', ',', "\t", '|'];
    private const SAMPLE = 60;

    /**
     * Detecte la structure du fichier.
     *
     * @return array{delimiter: string, header_row: int, columns: list<string>, date_column: ?int, date_format: string, label_column: ?int, amount_mode: string, amount_column: ?int, debit_column: ?int, credit_column: ?int, invert: bool, signature: string, preview: list<list<string>>}
     */
    public function detect(string $content): array
    {
        $content = $this->toUtf8($content);
        $delimiter = $this->detectDelimiter($content);
        $rows = $this->rows($content, $delimiter, self::SAMPLE + 15);
        $width = $this->modalWidth($rows);
        $headerRow = $this->detectHeaderRow($rows, $width);
        $data = array_values(array_filter(array_slice($rows, $headerRow + 1), static fn (array $row): bool => count($row) === $width));
        $columns = [];
        for ($index = 0; $index < $width; ++$index) {
            $name = $headerRow >= 0 ? trim((string) ($rows[$headerRow][$index] ?? '')) : '';
            $columns[] = $name !== '' ? $name : 'Colonne ' . ($index + 1);
        }

        [$dateColumn, $dateFormat] = $this->detectDate($data, $columns, $width);
        $numeric = $this->numericColumns($data, $width, $dateColumn, $columns);
        $debit = $this->findColumn($columns, '/d[ée]bit/iu', $numeric);
        $credit = $this->findColumn($columns, '/cr[ée]dit/iu', $numeric);
        $amount = $this->findColumn($columns, '/montant|amount|somme/iu', $numeric) ?? ($numeric[0] ?? null);
        $split = $debit !== null && $credit !== null && $debit !== $credit;
        $label = $this->detectLabel($data, $columns, $width, array_merge($numeric, $dateColumn !== null ? [$dateColumn] : []));

        return [
            'delimiter' => $delimiter,
            'header_row' => $headerRow,
            'columns' => $columns,
            'date_column' => $dateColumn,
            'date_format' => $dateFormat,
            'label_column' => $label,
            'amount_mode' => $split ? 'split' : 'single',
            'amount_column' => $split ? null : $amount,
            'debit_column' => $split ? $debit : null,
            'credit_column' => $split ? $credit : null,
            'invert' => false,
            'signature' => $this->signature($columns),
            'preview' => array_slice($data, 0, 5),
        ];
    }

    /**
     * Lit toutes les lignes du fichier avec un reglage donne.
     *
     * @param array<string, mixed> $config reglage issu de detect(), eventuellement corrige
     *
     * @return array{lines: list<BankIncomingLine>, errors: list<string>}
     */
    public function parse(string $content, array $config): array
    {
        $content = $this->toUtf8($content);
        $delimiter = (string) ($config['delimiter'] ?? ';');
        if (!in_array($delimiter, self::DELIMITERS, true)) {
            throw new \InvalidArgumentException('Séparateur de colonnes inconnu.');
        }
        $format = (string) ($config['date_format'] ?? 'd/m/Y');
        if (!isset(self::DATE_FORMATS[$format])) {
            throw new \InvalidArgumentException('Format de date inconnu.');
        }
        $dateColumn = $this->column($config['date_column'] ?? null);
        $labelColumn = $this->column($config['label_column'] ?? null);
        $split = ($config['amount_mode'] ?? 'single') === 'split';
        $amountColumn = $this->column($config['amount_column'] ?? null);
        $debitColumn = $this->column($config['debit_column'] ?? null);
        $creditColumn = $this->column($config['credit_column'] ?? null);
        if ($dateColumn === null || $labelColumn === null || ($split ? ($debitColumn === null || $creditColumn === null) : $amountColumn === null)) {
            throw new \InvalidArgumentException('Indiquez la colonne de la date, celle du libellé et celle du montant (ou celles du débit et du crédit).');
        }
        $invert = (bool) ($config['invert'] ?? false);
        $headerRow = (int) ($config['header_row'] ?? -1);

        $lines = [];
        $errors = [];
        foreach ($this->rows($content, $delimiter) as $number => $row) {
            if ($number <= $headerRow || trim(implode('', $row)) === '') {
                continue;
            }
            $rawDate = trim((string) ($row[$dateColumn] ?? ''));
            $date = $this->parseDate($rawDate, $format);
            if ($date === null) {
                // Les lignes sans date (totaux, soldes, mentions) ne sont pas des operations.
                if ($rawDate !== '') {
                    $errors[] = sprintf('Ligne %d : date « %s » illisible.', $number + 1, $rawDate);
                }
                continue;
            }
            if ($split) {
                $debit = self::number((string) ($row[$debitColumn] ?? ''));
                $credit = self::number((string) ($row[$creditColumn] ?? ''));
                if ($debit === null && $credit === null) {
                    $errors[] = sprintf('Ligne %d : ni débit ni crédit.', $number + 1);
                    continue;
                }
                $amount = abs($credit ?? 0.0) - abs($debit ?? 0.0);
            } else {
                $amount = self::number((string) ($row[$amountColumn] ?? ''));
                if ($amount === null) {
                    $errors[] = sprintf('Ligne %d : montant illisible.', $number + 1);
                    continue;
                }
            }
            if ($invert) {
                $amount = -$amount;
            }
            if (abs($amount) < 0.005) {
                continue;
            }
            $label = trim((string) preg_replace('/\s+/u', ' ', (string) ($row[$labelColumn] ?? '')));
            $lines[] = new BankIncomingLine($date, round($amount, 2), $label !== '' ? mb_substr($label, 0, 255) : 'Opération importée');
        }

        return ['lines' => $lines, 'errors' => $errors];
    }

    /**
     * Empreinte de l'en-tete: deux fichiers de la meme banque la partagent.
     *
     * @param list<string> $columns
     */
    public function signature(array $columns): string
    {
        return hash('sha256', implode('|', array_map(static fn (string $column): string => BankTransactionFinder::normalize($column), $columns)));
    }

    /** Lit un nombre ecrit a la francaise ou a l'anglaise ("1 234,56", "-12.5", "(12,30)", "+7"). */
    public static function number(string $raw): ?float
    {
        $value = str_replace(["\u{00A0}", "\u{202F}", ' ', '€', 'EUR', '"'], '', trim($raw));
        if ($value === '') {
            return null;
        }
        $negative = false;
        if (preg_match('/^\((.+)\)$/', $value, $matches) === 1) {
            $negative = true;
            $value = $matches[1];
        }
        if (str_ends_with($value, '-')) {
            $negative = true;
            $value = substr($value, 0, -1);
        }
        $lastComma = strrpos($value, ',');
        $lastDot = strrpos($value, '.');
        if ($lastComma !== false && $lastDot !== false) {
            // Le dernier des deux signes est la virgule decimale; l'autre separe les milliers.
            $value = $lastComma > $lastDot ? str_replace(['.', ','], ['', '.'], $value) : str_replace(',', '', $value);
        } elseif ($lastComma !== false) {
            $value = str_replace(',', '.', $value);
        }
        if (preg_match('/^[+-]?\d+(\.\d+)?$/', $value) !== 1) {
            return null;
        }

        return $negative ? -abs((float) $value) : (float) $value;
    }

    private function toUtf8(string $content): string
    {
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }

        return mb_check_encoding($content, 'UTF-8') ? $content : mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
    }

    private function detectDelimiter(string $content): string
    {
        $best = ';';
        $bestScore = 0;
        foreach (self::DELIMITERS as $delimiter) {
            $rows = $this->rows($content, $delimiter, 30);
            $width = $this->modalWidth($rows);
            if ($width < 2) {
                continue;
            }
            $score = count(array_filter($rows, static fn (array $row): bool => count($row) === $width)) * 100 + $width;
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $delimiter;
            }
        }

        return $best;
    }

    /** @return list<list<string>> */
    private function rows(string $content, string $delimiter, ?int $limit = null): array
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new \RuntimeException('Lecture du fichier impossible.');
        }
        fwrite($stream, $content);
        rewind($stream);
        $rows = [];
        while (($row = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            $rows[] = array_map(static fn (mixed $cell): string => (string) $cell, $row);
            if ($limit !== null && count($rows) >= $limit) {
                break;
            }
        }
        fclose($stream);

        return $rows;
    }

    /** @param list<list<string>> $rows */
    private function modalWidth(array $rows): int
    {
        $counts = array_count_values(array_map('count', $rows));
        arsort($counts);

        return (int) (array_key_first($counts) ?? 0);
    }

    /**
     * Ligne d'en-tete: la premiere ligne complete qui ne contient ni date ni montant et que suit une ligne de donnees.
     *
     * @param list<list<string>> $rows
     */
    private function detectHeaderRow(array $rows, int $width): int
    {
        foreach (array_slice($rows, 0, 15, true) as $index => $row) {
            if (count($row) !== $width) {
                continue;
            }
            $filled = array_filter($row, static fn (string $cell): bool => trim($cell) !== '');
            if (count($filled) < max(2, (int) ceil($width / 2))) {
                continue;
            }
            foreach ($filled as $cell) {
                if (self::number($cell) !== null || $this->anyDate($cell)) {
                    // Premiere ligne complete deja faite de donnees: le fichier n'a pas d'en-tete.
                    return $index - 1 >= 0 && count($rows[$index - 1]) === $width ? $index - 1 : -1;
                }
            }

            return $index;
        }

        return -1;
    }

    /**
     * @param list<list<string>> $data
     * @param list<string>       $columns
     *
     * @return array{0: ?int, 1: string}
     */
    private function detectDate(array $data, array $columns, int $width): array
    {
        $best = [null, 'd/m/Y'];
        $bestScore = 0.0;
        for ($column = 0; $column < $width; ++$column) {
            $values = array_values(array_filter(array_map(static fn (array $row): string => trim($row[$column] ?? ''), $data), static fn (string $value): bool => $value !== ''));
            if ($values === []) {
                continue;
            }
            foreach (array_keys(self::DATE_FORMATS) as $format) {
                $parsed = count(array_filter($values, fn (string $value): bool => $this->parseDate($value, $format) !== null));
                $score = $parsed / count($values);
                // A egalite, la colonne "date d'operation" passe avant une "date de valeur", et la premiere colonne avant les suivantes.
                if (preg_match('/valeur|value/iu', $columns[$column]) === 1) {
                    $score -= 0.05;
                }
                if ($score > $bestScore + 0.0001) {
                    $bestScore = $score;
                    $best = [$column, $format];
                }
            }
        }

        return $bestScore >= 0.8 ? $best : [null, 'd/m/Y'];
    }

    /**
     * Colonnes de montants: presque toutes leurs valeurs sont des nombres. Les colonnes de solde sont ecartees.
     *
     * @param list<list<string>> $data
     * @param list<string>       $columns
     *
     * @return list<int>
     */
    private function numericColumns(array $data, int $width, ?int $dateColumn, array $columns): array
    {
        $numeric = [];
        for ($column = 0; $column < $width; ++$column) {
            if ($column === $dateColumn || preg_match('/solde|balance/iu', $columns[$column]) === 1) {
                continue;
            }
            $values = array_values(array_filter(array_map(static fn (array $row): string => trim($row[$column] ?? ''), $data), static fn (string $value): bool => $value !== ''));
            if ($values === []) {
                continue;
            }
            $numbers = array_filter($values, static fn (string $value): bool => self::number($value) !== null);
            if (count($numbers) / count($values) >= 0.9 && !$this->looksLikeDates($values)) {
                $numeric[] = $column;
            }
        }

        return $numeric;
    }

    /** @param list<string> $values */
    private function looksLikeDates(array $values): bool
    {
        return count(array_filter($values, fn (string $value): bool => $this->anyDate($value))) / count($values) >= 0.8;
    }

    /**
     * @param list<list<string>> $data
     * @param list<string>       $columns
     * @param list<int>          $excluded
     */
    private function detectLabel(array $data, array $columns, int $width, array $excluded): ?int
    {
        $named = $this->findColumn($columns, '/libell|label|description|intitul|d[ée]tail|communication|motif/iu', array_values(array_diff(range(0, max(0, $width - 1)), $excluded)));
        if ($named !== null) {
            return $named;
        }
        $best = null;
        $bestLength = 0.0;
        for ($column = 0; $column < $width; ++$column) {
            if (in_array($column, $excluded, true)) {
                continue;
            }
            $lengths = array_map(static fn (array $row): int => mb_strlen(trim($row[$column] ?? '')), $data);
            $average = $lengths !== [] ? array_sum($lengths) / count($lengths) : 0.0;
            if ($average > $bestLength) {
                $bestLength = $average;
                $best = $column;
            }
        }

        return $best;
    }

    /**
     * @param list<string> $columns
     * @param list<int>    $among
     */
    private function findColumn(array $columns, string $pattern, array $among): ?int
    {
        foreach ($among as $index) {
            if (isset($columns[$index]) && preg_match($pattern, $columns[$index]) === 1) {
                return $index;
            }
        }

        return null;
    }

    private function anyDate(string $value): bool
    {
        foreach (array_keys(self::DATE_FORMATS) as $format) {
            if ($this->parseDate(trim($value), $format) !== null) {
                return true;
            }
        }

        return false;
    }

    private function parseDate(string $value, string $format): ?\DateTimeImmutable
    {
        // Certaines banques ajoutent l'heure apres la date: seule la date est lue.
        $value = trim((string) preg_replace('/[T ]\d{1,2}:\d{2}(:\d{2})?.*$/', '', $value));
        $date = \DateTimeImmutable::createFromFormat('!' . $format, $value);
        if (!$date || $date->format($format) !== $value) {
            return null;
        }
        $year = (int) $date->format('Y');

        return $year >= 1990 && $year <= 2100 ? $date : null;
    }

    private function column(mixed $value): ?int
    {
        return $value !== null && $value !== '' && is_numeric($value) && (int) $value >= 0 ? (int) $value : null;
    }
}
