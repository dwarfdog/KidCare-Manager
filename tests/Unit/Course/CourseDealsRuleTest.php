<?php

namespace App\Tests\Unit\Course;

use App\Service\Course\CourseDeals;
use PHPUnit\Framework\TestCase;

/** La regle de « Bonnes affaires »: prix le plus bas releve, dernier prix paye, gain dit a l'ecran. */
final class CourseDealsRuleTest extends TestCase
{
    private const THREE_DAYS = [[11.0, '2026-09-01'], [10.8, '2026-10-01'], [10.0, '2026-11-01']];

    public function testARecordIsTenPercentUnderTheLastPriceAndTheLowestKnown(): void
    {
        self::assertTrue(self::record(9.0, 10.0, self::THREE_DAYS));
        self::assertFalse(self::record(9.01, 10.0, self::THREE_DAYS));
        // Deja vu moins cher dans les 12 mois: pas un prix le plus bas. Au meme prix: il l'est toujours.
        self::assertFalse(self::record(9.0, 10.0, [...self::THREE_DAYS, [8.99, '2026-03-01']]));
        self::assertTrue(self::record(9.0, 10.0, [...self::THREE_DAYS, [9.0, '2026-03-01']]));
    }

    public function testARecordNeedsThreeOtherDays(): void
    {
        self::assertFalse(self::record(8.0, 10.0, []));
        self::assertFalse(self::record(8.0, 10.0, array_slice(self::THREE_DAYS, 0, 2)));
        // Deux prix le meme jour ne font qu'un jour, et le jour du prix lui-meme ne compte pas.
        self::assertFalse(self::record(8.0, 10.0, [[11.0, '2026-09-01'], [12.0, '2026-09-01'], [10.0, '2026-11-01'], [8.0, '2026-12-20']]));
    }

    public function testTheLastPaidPriceIsTheLowestOfTheLastPurchaseDay(): void
    {
        $price = static fn (?float $price, string $day, string $source = 'ticket'): array => ['price' => $price, 'day' => $day, 'source' => $source];
        self::assertNull(CourseDeals::lastPaid([]));
        self::assertSame(10.5, CourseDeals::lastPaid([$price(9.0, '2026-11-01'), $price(12.0, '2026-12-01'), $price(10.5, '2026-12-01'), $price(7.0, '2026-12-10', 'shelf')])['price'] ?? null);
        // Le dernier achat ne se ramene pas a l'unite: un achat plus ancien n'est pas pris a sa place.
        self::assertNull(CourseDeals::lastPaid([$price(9.0, '2026-11-01'), $price(null, '2026-12-01')]));
    }

    public function testTheSavingIsSaidPerUnit(): void
    {
        self::assertSame('8,90 € / kg au lieu de 10,50 € / kg (-15 %)', CourseDeals::saving(8.9, 10.5, 'kg'));
        self::assertSame('10,50 € / kg, comme votre dernier prix payé', CourseDeals::saving(10.5, 10.5, 'kg'));
        self::assertSame('0,33 € / œuf, 10 % de plus que votre dernier prix payé', CourseDeals::saving(0.33, 0.3, 'œuf'));
    }

    /** @param list<array{0: float, 1: string}> $others */
    private static function record(float $price, float $last, array $others): bool
    {
        return CourseDeals::isRecord($price, '2026-12-20', $last, array_map(static fn (array $one): array => ['price' => $one[0], 'day' => $one[1]], $others));
    }
}
