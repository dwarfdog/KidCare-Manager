<?php

/*
 * Remplit un releve de prix comme une saisie dans un tableur, pour la suite de bout en bout:
 * php fill_price_survey.php vide.xlsx rempli.xlsx [sans-date]
 *
 * Dans le premier magasin: un prix proche de l'ancien (texte avec virgule et signe euro) sur chaque ligne qui en a un,
 * puis une virgule oubliee et une case illisible.
 */

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[, $from, $to] = $argv;
$book = IOFactory::createReader('Xlsx')->load($from);
$sheet = $book->getActiveSheet();
if (($argv[3] ?? '') !== 'sans-date') {
    $sheet->setCellValueExplicit('F5', (new DateTimeImmutable('-1 day'))->format('d/m/Y'), DataType::TYPE_STRING);
}
$filled = 0;
for ($line = 7; $line <= $sheet->getHighestDataRow(); ++$line) {
    $old = $sheet->getCell('D' . $line)->getValue();
    if (!is_numeric($old)) {
        if ($sheet->getCell('A' . $line)->getValue() !== null && !isset($unreadable)) {
            $unreadable = $line;
            $sheet->setCellValue('F' . $line, 'rupture');
        }
        continue;
    }
    ++$filled;
    $sheet->setCellValueExplicit('F' . $line, number_format($old * ($filled === 1 ? 100 : 1.05), 2, ',', '') . ' €', DataType::TYPE_STRING);
}
(new Xlsx($book))->save($to);
echo $filled;
