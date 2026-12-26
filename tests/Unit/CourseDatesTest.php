<?php

namespace App\Tests\Unit;

use App\Service\Course\CourseDates;
use PHPUnit\Framework\TestCase;

final class CourseDatesTest extends TestCase
{
    public function testADayMustExistBetweenTheBounds(): void
    {
        self::assertSame('2024-02-29', CourseDates::day('2024-02-29')?->format('Y-m-d'));
        self::assertSame(['2000-01-01', '2099-12-31'], [CourseDates::day('2000-01-01')?->format('Y-m-d'), CourseDates::day('2099-12-31')?->format('Y-m-d')]);
        foreach (['', '2026-02-31', '2026-13-01', '0026-11-07', '1999-12-31', '2100-01-01', '26-11-07', '07/11/2026', "2026-11-07\n", ' 2026-11-07', null, 20261107, ['2026-11-07']] as $refused) {
            self::assertNull(CourseDates::day($refused), var_export($refused, true));
        }
    }

    public function testAPurchaseIsNotInTheFuture(): void
    {
        $today = new \DateTimeImmutable('today');
        self::assertEquals($today, CourseDates::purchase($today));
        self::assertNull(CourseDates::purchase($today->modify('+2 days')));
        self::assertNull(CourseDates::purchase(null));
    }
}
