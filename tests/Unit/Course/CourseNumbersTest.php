<?php

namespace App\Tests\Unit\Course;

use App\Service\BankCsvAnalyzer;
use App\Service\BankSyncService;
use App\Service\Course\Ai\CourseAiReader;
use App\Service\Course\CourseNumbers;
use App\Service\Course\CoursePriceSurveyReader;
use PHPUnit\Framework\TestCase;

/**
 * Un nombre saisi ou lu dans un fichier se lit de la meme facon partout: relecture d'un ticket, total
 * saisi, colonnes d'un fichier CSV ou XLSX.
 */
final class CourseNumbersTest extends TestCase
{
    public function testANumberIsReadTheSameWayHoweverItIsWritten(): void
    {
        foreach ([
            '12,5' => 12.5,
            '12.5' => 12.5,
            '1 234,56' => 1234.56,
            "1\u{00A0}234,56" => 1234.56,
            "1\u{202F}234,56" => 1234.56,
            '1.234,56' => 1234.56,
            // Ecrit a l'anglaise: lu 1234,56, et non 1,23456.
            '1,234.56' => 1234.56,
            "\u{2212}3,10" => -3.1,
            '-0,5' => -0.5,
            ' 7 ' => 7.0,
            "1\u{00A0}234,56\u{202F}€" => 1234.56,
        ] as $written => $expected) {
            self::assertSame($expected, CourseNumbers::parse((string) $written), (string) $written);
            self::assertSame($expected, CourseNumbers::tryParse((string) $written), (string) $written);
        }
        // Ce qui n'est pas un nombre: zero pour un calcul, rien pour une saisie a controler.
        self::assertSame(0.0, CourseNumbers::parse(''));
        self::assertSame(0.0, CourseNumbers::parse('abc'));
        // Un nombre trop grand n'en est pas un.
        foreach (['1e309', '-1e309', str_repeat('9', 400)] as $endless) {
            self::assertSame(0.0, CourseNumbers::parse($endless));
            self::assertNull(CourseNumbers::tryParse($endless));
            self::assertNull(CoursePriceSurveyReader::price(['value' => $endless, 'formula' => false]));
            self::assertNull(BankCsvAnalyzer::number($endless));
        }
        // Meme regle pour une operation de la banque et pour une lecture de Claude.
        $bank = (new \ReflectionClass(BankSyncService::class))->newInstanceWithoutConstructor();
        $operation = ['booking_date' => '2026-12-02', 'credit_debit_indicator' => 'DBIT', 'remittance_information' => ['MAGASIN']];
        self::assertNull($bank->line($operation + ['transaction_amount' => ['amount' => '1e309']]));
        self::assertSame(-12.5, $bank->line($operation + ['transaction_amount' => ['amount' => '12.50']])?->amount);
        $reader = (new \ReflectionClass(CourseAiReader::class))->newInstanceWithoutConstructor();
        $receipt = (new \ReflectionMethod($reader, 'toParsedReceipt'))->invoke($reader, json_decode('{"total_to_pay":1e309,"lines":[{"label":"PAIN","line_total":1e309,"quantity":1e309,"unit_price":1e309}]}', true), 'modele', []);
        self::assertNull($receipt->total);
        self::assertSame([0.0, 1.0], [$receipt->lines[0]->lineTotal, $receipt->lines[0]->quantity]);
        self::assertNull(CourseNumbers::tryParse(''));
        self::assertNull(CourseNumbers::tryParse('abc'));
        self::assertNull(CourseNumbers::tryParse('12 kg'));
    }
}
