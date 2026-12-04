<?php

namespace App\Tests\Unit\Course;

use App\Service\Course\CourseNumbers;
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
            // Ecrit a l'anglaise: la relecture d'un ticket en faisait 1,23456.
            '1,234.56' => 1234.56,
            "\u{2212}3,10" => -3.1,
            '-0,5' => -0.5,
            ' 7 ' => 7.0,
        ] as $written => $expected) {
            self::assertSame($expected, CourseNumbers::parse((string) $written), (string) $written);
            self::assertSame($expected, CourseNumbers::tryParse((string) $written), (string) $written);
        }
        // Ce qui n'est pas un nombre: zero pour un calcul, rien pour une saisie a controler.
        self::assertSame(0.0, CourseNumbers::parse(''));
        self::assertSame(0.0, CourseNumbers::parse('abc'));
        self::assertNull(CourseNumbers::tryParse(''));
        self::assertNull(CourseNumbers::tryParse('abc'));
        self::assertNull(CourseNumbers::tryParse('12 €'));
    }
}
