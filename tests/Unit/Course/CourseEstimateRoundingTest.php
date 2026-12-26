<?php

namespace App\Tests\Unit\Course;

use App\Service\Course\CourseUnits;
use PHPUnit\Framework\TestCase;

/**
 * Montants estimes d'une liste de courses, au centime: un demi-centime compte pour un centime entier.
 *
 * Les totaux attendus sont dans tests/Fixtures/estimate_cents.json, calcules en nombres entiers;
 * tests/e2e/estimate-rounding.spec.js y compare le calcul de l'appareil.
 */
final class CourseEstimateRoundingTest extends TestCase
{
    public function testEveryPriceAndQuantityGivesTheExpectedCents(): void
    {
        $pairs = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/Fixtures/estimate_cents.json'), true, 512, JSON_THROW_ON_ERROR);
        $wrong = [];
        $count = 0;
        foreach ($pairs['prices'] as $row => $price) {
            foreach ($pairs['quantities'] as $column => $quantity) {
                ++$count;
                if (CourseUnits::cents($price * $quantity) !== (float) $pairs['cents'][$row][$column] / 100) {
                    $wrong[] = $price . ' x ' . $quantity . ' = ' . CourseUnits::cents($price * $quantity) . ', attendu ' . $pairs['cents'][$row][$column] / 100;
                }
            }
        }
        self::assertGreaterThan(22000, $count);
        self::assertSame([], array_slice($wrong, 0, 10), count($wrong) . ' écarts');
    }

    public function testAHalfCentGoesUpAndADifferenceMayBeNegative(): void
    {
        self::assertSame(0.67, CourseUnits::cents(1.9 * 0.35));
        self::assertSame(1.01, CourseUnits::cents(1.005));
        self::assertSame(0.66, CourseUnits::cents(0.6649));
        self::assertSame(0.0, CourseUnits::cents(0.0));
        self::assertSame(-0.3, CourseUnits::cents(0.1 - 0.4));
    }
}
