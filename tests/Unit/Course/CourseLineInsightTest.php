<?php

namespace App\Tests\Unit\Course;

use App\Service\Course\CourseLineInsight;
use PHPUnit\Framework\TestCase;

/** Bouteille ou pack: le prix de la ligne compare au dernier prix de l'article choisi et de ses freres. */
final class CourseLineInsightTest extends TestCase
{
    private const SIBLINGS = [['key' => 'pack', 'last' => 3.19], ['key' => 'magnum', 'last' => 1.05]];

    public function testAPriceCloseToASiblingAndFarFromTheChosenArticlePointsToTheSibling(): void
    {
        // 3,24 EUR sous le libelle de la bouteille (dernier prix 0,54 EUR): c'est le prix du pack (3,19 EUR).
        self::assertSame('pack', CourseLineInsight::plausibleSibling(3.24, 0.54, self::SIBLINGS));
        // Et l'inverse: 0,55 EUR sous l'article « pack ».
        self::assertSame('bottle', CourseLineInsight::plausibleSibling(0.55, 3.19, [['key' => 'bottle', 'last' => 0.54]]));
        // Le frere le plus proche l'emporte.
        self::assertSame('magnum', CourseLineInsight::plausibleSibling(1.10, 0.54, self::SIBLINGS));
    }

    public function testNothingIsSaidWhenThePriceFitsTheChosenArticle(): void
    {
        self::assertNull(CourseLineInsight::plausibleSibling(0.56, 0.54, self::SIBLINGS));
        // Une hausse d'un quart au plus reste « le meme prix », dans un sens comme dans l'autre.
        self::assertNull(CourseLineInsight::plausibleSibling(0.67, 0.54, self::SIBLINGS));
        self::assertNull(CourseLineInsight::plausibleSibling(0.44, 0.54, self::SIBLINGS));
    }

    public function testNothingIsSaidWithoutAKnownPriceOrWithoutACloseSibling(): void
    {
        // Dernier prix de l'article choisi inconnu: rien ne permet de dire que le prix ne lui correspond pas.
        self::assertNull(CourseLineInsight::plausibleSibling(3.24, null, self::SIBLINGS));
        // Prix loin de tout: une alerte de prix, pas une confusion entre deux contenus.
        self::assertNull(CourseLineInsight::plausibleSibling(9.90, 0.54, self::SIBLINGS));
        self::assertNull(CourseLineInsight::plausibleSibling(3.24, 0.54, []));
        self::assertNull(CourseLineInsight::plausibleSibling(0.0, 0.54, self::SIBLINGS));
    }
}
