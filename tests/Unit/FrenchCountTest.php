<?php

namespace App\Tests\Unit;

use App\Service\FrenchCount;
use App\Twig\CourseExtension;
use PHPUnit\Framework\TestCase;

final class FrenchCountTest extends TestCase
{
    public function testTheMarksFollowTheLastCountWrittenBeforeThem(): void
    {
        $format = '%d opération(s) vérifiée(s) {garde|gardent} {sa|leur} répartition ; %d nouveau(x) relevé(s) (%s).';
        self::assertSame('1 opération vérifiée garde sa répartition ; 2 nouveaux relevés (100 %).', FrenchCount::format($format, 1, 2, '100 %'));
        self::assertSame('3 opérations vérifiées gardent leur répartition ; 0 nouveau relevé (x).', FrenchCount::format($format, 3, 0, 'x'));
    }

    public function testTheTextOfAValueIsLeftAsItIs(): void
    {
        self::assertSame('« Enfant(s) {a|b} %d » : 2 tickets, 10 %.', FrenchCount::format('« %s » : %d ticket(s), 10 %%.', 'Enfant(s) {a|b} %d', 2));
    }

    public function testElision(): void
    {
        $said = array_map(CourseExtension::of(...), ['Huile', 'Lait', 'Œufs', 'Haricots', 'Yaourt', 'Huîtres', 'Épinards', 'Hamburger']);
        self::assertSame(['d\'Huile', 'de Lait', 'd\'Œufs', 'de Haricots', 'de Yaourt', 'd\'Huîtres', 'd\'Épinards', 'de Hamburger'], $said);
    }
}
