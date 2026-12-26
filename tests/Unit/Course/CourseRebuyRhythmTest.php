<?php

namespace App\Tests\Unit\Course;

use App\Service\Course\CourseHabit;
use App\Service\Course\CourseRebuy;
use PHPUnit\Framework\TestCase;

/** La regle de « À racheter bientôt »: jours d'achat, rythme, bornes, quantite habituelle; et celle de « habituel ». */
final class CourseRebuyRhythmTest extends TestCase
{
    private const TODAY = '2026-12-23';

    public function testARhythmNeedsThreeDifferentDays(): void
    {
        self::assertNull(self::rhythm([['2026-12-01', 1], ['2026-12-10', 1]]));
        // Quatre lignes, mais deux jours seulement.
        self::assertNull(self::rhythm([['2026-12-01', 1], ['2026-12-01', 1], ['2026-12-10', 1], ['2026-12-10', 3]]));
        self::assertSame(['every' => 9.0, 'last' => '2026-12-19', 'days' => 3, 'quantity' => 1.0, 'unit' => 'piece'], self::rhythm([['2026-12-19', 1], ['2026-12-01', 1], ['2026-12-10', 1]]));
    }

    public function testOnlyTheLastTwelveMonthsCount(): void
    {
        self::assertNull(self::rhythm([['2025-12-22', 1], ['2026-12-01', 1], ['2026-12-10', 1]]));
        self::assertSame(3, self::rhythm([['2025-12-23', 1], ['2026-12-01', 1], ['2026-12-10', 1]])['days'] ?? null);
        // Un ticket date d'apres aujourd'hui (date mal lue) ne fait pas un dernier achat.
        self::assertNull(self::rhythm([['2026-12-01', 1], ['2026-12-10', 1], ['2027-01-05', 1]]));
    }

    public function testTheRhythmIsTheMedianGap(): void
    {
        // Ecarts 7, 7, 60: une longue absence ne change pas le rythme. Ecarts 7 et 10: le milieu des deux.
        self::assertSame(7.0, self::rhythm([['2026-10-01', 1], ['2026-10-08', 1], ['2026-10-15', 1], ['2026-12-14', 1]])['every'] ?? null);
        self::assertSame(8.5, self::rhythm([['2026-10-01', 1], ['2026-10-08', 1], ['2026-10-18', 1]])['every'] ?? null);
        // Le changement d'heure du 25 octobre ne compte pas pour un jour.
        self::assertSame(7.0, self::rhythm([['2026-10-17', 1], ['2026-10-24', 1], ['2026-10-31', 1]])['every'] ?? null);
    }

    public function testATypeIsProposedFromEightyPercentToThreeTimesTheRhythm(): void
    {
        $due = static fn (string $today): bool => CourseRebuy::due(10.0, '2026-12-01', $today);
        self::assertFalse($due('2026-12-08'));
        self::assertTrue($due('2026-12-09'));
        self::assertTrue($due('2026-12-31'));
        self::assertFalse($due('2027-01-01'));
        // 80 % de 9 jours: 7,2 jours, donc le huitieme jour.
        self::assertFalse(CourseRebuy::due(9.0, '2026-12-01', '2026-12-08'));
        self::assertTrue(CourseRebuy::due(9.0, '2026-12-01', '2026-12-09'));
        self::assertFalse(CourseRebuy::due(1.0, '2026-12-01', '2026-12-01'));
    }

    public function testTheUsualQuantityIsTheMedianOfTheDayTotalsInOneUnit(): void
    {
        // 6, 4 + 2, 2: les totaux par jour, pas les lignes.
        self::assertSame([6.0, 'piece'], self::quantity([['2026-12-01', 6], ['2026-12-08', 4], ['2026-12-08', 2], ['2026-12-15', 2]]));
        self::assertSame([1.2, 'kg'], self::quantity([['2026-12-01', 0.8, 'kg'], ['2026-12-08', 1.204, 'kg'], ['2026-12-15', 1.5, 'kg']]));
        // Une piece ne se coupe pas.
        self::assertSame([2.0, 'piece'], self::quantity([['2026-12-01', 1], ['2026-12-08', 2], ['2026-12-12', 1], ['2026-12-15', 2]]));
        // Des unites melangees, meme un seul jour: aucune quantite n'est inventee.
        self::assertSame([null, null], self::quantity([['2026-12-01', 1], ['2026-12-08', 0.5, 'kg'], ['2026-12-15', 1]]));
        self::assertSame([null, null], self::quantity([['2026-12-01', 1], ['2026-12-08', 1], ['2026-12-15', 1], ['2026-12-15', 0.5, 'kg']]));
    }

    public function testHabitualMeansTwoDifferentDays(): void
    {
        self::assertFalse(CourseHabit::isUsual(1));
        self::assertTrue(CourseHabit::isUsual(2));
        self::assertSame('2026-06-23', CourseHabit::since(new \DateTimeImmutable(self::TODAY))->format('Y-m-d'));
    }

    /**
     * @param list<array{0: string, 1: int|float, 2?: string}> $purchases
     *
     * @return array{every: float, last: string, days: int, quantity: ?float, unit: ?string}|null
     */
    private static function rhythm(array $purchases): ?array
    {
        return CourseRebuy::rhythm(array_map(static fn (array $one): array => ['day' => $one[0], 'quantity' => (float) $one[1], 'unit' => $one[2] ?? 'piece'], $purchases), new \DateTimeImmutable(self::TODAY));
    }

    /**
     * @param list<array{0: string, 1: int|float, 2?: string}> $purchases
     *
     * @return array{0: ?float, 1: ?string}
     */
    private static function quantity(array $purchases): array
    {
        $rhythm = self::rhythm($purchases);

        return [$rhythm['quantity'] ?? null, $rhythm['unit'] ?? null];
    }
}
