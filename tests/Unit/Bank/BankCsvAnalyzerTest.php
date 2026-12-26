<?php

namespace App\Tests\Unit\Bank;

use App\Service\BankCsvAnalyzer;
use PHPUnit\Framework\TestCase;

final class BankCsvAnalyzerTest extends TestCase
{
    public function testDetectsASignedAmountFileWithIsoDates(): void
    {
        $content = "dateOp;dateVal;label;category;amount;accountbalance\n"
            . "2026-11-03;2026-11-03;\"CARTE 02/11/26 AUCHAN\";\"Alimentation\";-45,20;1 204,33\n"
            . "2026-11-04;2026-11-04;\"VIR SEPA SALAIRE\";\"Revenus\";2 150,00;3 354,33\n";
        $analyzer = new BankCsvAnalyzer();
        $config = $analyzer->detect($content);

        self::assertSame(';', $config['delimiter']);
        self::assertSame(0, $config['header_row']);
        self::assertSame(0, $config['date_column']);
        self::assertSame('Y-m-d', $config['date_format']);
        self::assertSame(2, $config['label_column']);
        self::assertSame('single', $config['amount_mode']);
        self::assertSame(4, $config['amount_column'], 'La colonne du solde ne doit pas etre prise pour le montant.');

        $parsed = $analyzer->parse($content, $config);
        self::assertSame([], $parsed['errors']);
        self::assertCount(2, $parsed['lines']);
        self::assertSame(-45.2, $parsed['lines'][0]->amount);
        self::assertSame('CARTE 02/11/26 AUCHAN', $parsed['lines'][0]->label);
        self::assertSame(2150.0, $parsed['lines'][1]->amount);
        self::assertSame('2026-11-04', $parsed['lines'][1]->date->format('Y-m-d'));
    }

    public function testDetectsDebitAndCreditColumnsBehindAPreambleInWindowsEncoding(): void
    {
        $utf8 = "Relevé de compte;;;;\n"
            . "Date;Date de valeur;Libellé;Débit;Crédit\n"
            . "05/11/2026;06/11/2026;PRLV EDF;89,90;\n"
            . "06/11/2026;06/11/2026;VIREMENT REÇU;;1 500,00\n"
            . ";;Solde;;1 410,10\n";
        $content = mb_convert_encoding($utf8, 'Windows-1252', 'UTF-8');
        $analyzer = new BankCsvAnalyzer();
        $config = $analyzer->detect($content);

        self::assertSame(1, $config['header_row']);
        self::assertSame('Libellé', $config['columns'][2]);
        self::assertSame(0, $config['date_column'], 'La date d\'operation passe avant la date de valeur.');
        self::assertSame('d/m/Y', $config['date_format']);
        self::assertSame('split', $config['amount_mode']);
        self::assertSame(3, $config['debit_column']);
        self::assertSame(4, $config['credit_column']);

        $parsed = $analyzer->parse($content, $config);
        self::assertCount(2, $parsed['lines'], 'La ligne de solde, sans date, n\'est pas une operation.');
        self::assertSame(-89.9, $parsed['lines'][0]->amount);
        self::assertSame(1500.0, $parsed['lines'][1]->amount);
        self::assertSame('VIREMENT REÇU', $parsed['lines'][1]->label);
    }

    public function testDetectsACommaSeparatedFileAndCanInvertTheSign(): void
    {
        $content = "Date,Description,Montant\n03/11/2026,Station service,\"52.30\"\n04/11/2026,Librairie,\"18.00\"\n";
        $analyzer = new BankCsvAnalyzer();
        $config = $analyzer->detect($content);
        self::assertSame(',', $config['delimiter']);
        self::assertSame(1, $config['label_column']);
        self::assertSame(2, $config['amount_column']);

        $parsed = $analyzer->parse($content, ['invert' => true] + $config);
        self::assertSame(-52.3, $parsed['lines'][0]->amount);
        self::assertSame($config['signature'], $analyzer->signature(['date', 'DESCRIPTION', 'Montant']));
    }

    /** @dataProvider numbers */
    public function testReadsNumbersWrittenInSeveralWays(string $raw, ?float $expected): void
    {
        self::assertSame($expected, BankCsvAnalyzer::number($raw));
    }

    /** @return iterable<string, array{string, ?float}> */
    public static function numbers(): iterable
    {
        yield 'francais' => ['1 234,56', 1234.56];
        yield 'anglais' => ['1,234.56', 1234.56];
        yield 'points de milliers' => ['1.234,56', 1234.56];
        yield 'negatif' => ['-12.5', -12.5];
        yield 'parentheses' => ['(12,30)', -12.3];
        yield 'signe plus' => ['+7', 7.0];
        yield 'euro' => ['45,00 €', 45.0];
        yield 'signe apres le symbole' => ['12,30- €', -12.3];
        yield 'groupe de deux chiffres' => ['12.5,0', null];
        yield 'espace hors des milliers' => ['12 95', null];
        yield 'point final' => ['3,50.', null];
        yield 'vide' => ['', null];
        yield 'texte' => ['abc', null];
    }
}
