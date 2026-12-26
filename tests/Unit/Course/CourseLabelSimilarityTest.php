<?php

namespace App\Tests\Unit\Course;

use App\Service\Course\CourseLabelSimilarity;
use PHPUnit\Framework\TestCase;

/**
 * Ressemblance de deux libelles de ticket (sans IA): ce qui doit etre rapproche malgre la lecture optique, les
 * abreviations et les troncatures, et ce qui ne doit jamais l'etre (deux tailles differentes).
 */
final class CourseLabelSimilarityTest extends TestCase
{
    /** @return iterable<string, array{0: string, 1: string}> */
    public static function sameArticle(): iterable
    {
        yield 'lettre mal lue (GT pour ST)' => ['ST YORRE EAU GAZEU..', 'GT YORRE EAU GAZEU..'];
        yield 'libelle tronque « .. »' => ['ST YORRE EAU GAZEU..', 'ST YORRE EAU GAZEUSE 1,15L'];
        yield 'abreviation allemande et point' => ['KLC.Mandeln gemahl', 'KLC MANDELN GEMAHLEN 200G'];
        yield 'mot compose allemand colle ou separe' => ['VOLLMILCH SCHOKOLADE', 'VOLLMILCHSCHOKOLADE 100G'];
        yield 'mot compose avec tiret' => ['K-Bio Haferdrink', 'K-Bio Hafer Drink 1L'];
        yield 'singulier et pluriel' => ['COQUILLETTE 500G', 'COQUILLETTES 500G'];
        yield 'chiffre lu pour une lettre' => ['Y0RRE EAU GAZEUSE', 'YORRE EAU GAZEUSE'];
        yield 'abreviation avec point' => ['PANZANI COQUIL.', 'PANZANI COQUILLETTES 500G'];
        yield 'lettre doublee oubliee, espace dans la taille' => ['MOZZARELLA 125G', 'MOZARELLA 125 G'];
        yield 'meme taille ecrite en litres et en centilitres' => ['COCA COLA 1,5L', 'COCA-COLA 150CL'];
        yield 'meme taille ecrite en millilitres' => ['COCA COLA 1,5L', 'COCA COLA 1500 ML'];
        yield 'casse, accents et taille en plus' => ['LAIT DEMI ECREME 1L', 'Lait demi-écrémé'];
    }

    /** @dataProvider sameArticle */
    public function testVariantsOfTheSameLabelAreClose(string $a, string $b): void
    {
        $score = CourseLabelSimilarity::score($a, $b);
        self::assertGreaterThanOrEqual(0.90, $score, sprintf('« %s » et « %s »: %.3f', $a, $b, $score));
        self::assertEqualsWithDelta($score, CourseLabelSimilarity::score($b, $a), 0.05, 'La note ne depend presque pas du sens de la comparaison.');
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function differentSizes(): iterable
    {
        yield 'pack de six petites et grande bouteille' => ['COCA COLA 6X50CL', 'COCA COLA 1,5L'];
        yield 'lot de 4 et lot de 8' => ['YAOURT NATURE X4', 'YAOURT NATURE X8'];
        yield '250 g et 500 g' => ['JAMBON EXTRA 250G', 'JAMBON EXTRA 500G'];
        yield 'bouteille et pack de la meme eau' => ['ST YORRE 1,15L', 'ST YORRE 6X1,15L'];
        yield 'grammes et litres' => ['CREME 200G', 'CREME 200ML'];
    }

    /** @dataProvider differentSizes */
    public function testTwoKnownDifferentSizesNeverMatch(string $a, string $b): void
    {
        $compared = CourseLabelSimilarity::compare(CourseLabelSimilarity::parse($a), CourseLabelSimilarity::parse($b));
        self::assertSame(CourseLabelSimilarity::SIZES_DIFFERENT, $compared['sizes']);
        self::assertSame(0.0, $compared['score'], 'Quel que soit le texte, deux tailles differentes ne sont pas le meme article.');
    }

    public function testASizeKnownOnOneSideOnlySaysNothing(): void
    {
        $compared = CourseLabelSimilarity::compare(CourseLabelSimilarity::parse('ST YORRE EAU GAZEU..'), CourseLabelSimilarity::parse('ST YORRE EAU GAZEUSE 1,15L'));
        self::assertSame(CourseLabelSimilarity::SIZES_UNKNOWN, $compared['sizes']);
        self::assertGreaterThan(0.9, $compared['score']);
    }

    public function testTheSizeIsReadWhateverItsWriting(): void
    {
        $measure = static fn (string $label): ?array => CourseLabelSimilarity::parse($label)['measure'];
        self::assertSame(['count' => 6.0, 'total' => 6900.0, 'family' => 'volume'], $measure('ST YORRE 6X1,15L'));
        self::assertSame(['count' => 16.0, 'total' => 2000.0, 'family' => 'mass'], $measure('YAOURTS 16 x 125 g'));
        self::assertSame(['count' => 6.0, 'total' => 1980.0, 'family' => 'volume'], $measure('BIERE 33CL X6'));
        self::assertSame(['count' => null, 'total' => 1000.0, 'family' => 'mass'], $measure('FARINE 1.000 G'));
        self::assertSame(['count' => 10.0, 'total' => null, 'family' => null], $measure('OEUFS PLEIN AIR X10'));
        self::assertNull($measure('BANANES VRAC'));
    }

    public function testADifferentNumberThatIsNotASizeKeepsTwoLabelsApart(): void
    {
        // « T55 » et « T45 », « 30% » et « 15% »: deux articles, jamais au-dessus de 0,5.
        self::assertLessThanOrEqual(0.5, CourseLabelSimilarity::score('FARINE T55 1KG', 'FARINE T45 1KG'));
        self::assertLessThanOrEqual(0.5, CourseLabelSimilarity::score('CREME FRAICHE 30%', 'CREME FRAICHE 15%'));
        self::assertSame(1.0, CourseLabelSimilarity::score('FARINE T55 1KG', 'Farine T55'));
    }

    public function testUnrelatedOrTooShortLabelsAreNotClose(): void
    {
        // Un mot commun ne suffit pas, une seule lettre d'ecart sur un mot court non plus.
        self::assertLessThan(0.6, CourseLabelSimilarity::score('LAIT', 'LAIT DEMI ECREME'));
        self::assertLessThan(0.6, CourseLabelSimilarity::score('CHOCOLAT AU LAIT 100G', 'Lait'));
        self::assertLessThan(0.6, CourseLabelSimilarity::score('Tomaten gehackt', 'Tomaten passiert'));
        self::assertSame(0.0, CourseLabelSimilarity::score('PAIN', 'BAIN'));
        self::assertSame(0.0, CourseLabelSimilarity::score('OEUFS X6', '6X1,15L'));
        self::assertSame(0.0, CourseLabelSimilarity::score('', 'LAIT'));
        // Entre les deux: assez proche pour etre propose, pas assez pour etre preselectionne.
        $bread = CourseLabelSimilarity::score('Bio Dinkel Vollkornbrot', 'Bio Dinkelbrot');
        self::assertGreaterThanOrEqual(0.6, $bread);
        self::assertLessThan(0.9, $bread);
        $pack = CourseLabelSimilarity::score('ST YORRE EAU GAZEU..', 'ST YORRE 6X1,15L');
        self::assertGreaterThanOrEqual(0.6, $pack);
        self::assertLessThan(0.9, $pack);
    }

    public function testLabelsWithoutACommonKeyAreNotEvenCompared(): void
    {
        $parse = CourseLabelSimilarity::parse(...);
        self::assertTrue(CourseLabelSimilarity::near($parse('BANANES'), $parse('RANANES')), 'Une premiere lettre mal lue garde la fin du libelle en commun.');
        self::assertTrue(CourseLabelSimilarity::near($parse('ST YORRE EAU GAZEU..'), $parse('GT YORRE EAU GAZEU..')));
        self::assertFalse(CourseLabelSimilarity::near($parse('PAIN'), $parse('BAIN')));
        self::assertFalse(CourseLabelSimilarity::near($parse('SAVON LIQUIDE'), $parse('BANANES VRAC')));
    }

    public function testTheContentOfAnArticleFileReplacesTheSizeReadInItsText(): void
    {
        $pack = CourseLabelSimilarity::parseWith('Eau gazeuse Saint-Yorre pack', 6.0, ['quantity' => 6.9, 'unit' => 'l']);
        $bottle = CourseLabelSimilarity::parseWith('Eau gazeuse Saint-Yorre bouteille', 1.0, ['quantity' => 1.15, 'unit' => 'l']);
        $line = CourseLabelSimilarity::parse('EAU GAZEUSE SAINT YORRE 6X1,15L');
        self::assertSame(CourseLabelSimilarity::SIZES_SAME, CourseLabelSimilarity::compare($line, $pack)['sizes']);
        self::assertSame(0.0, CourseLabelSimilarity::compare($line, $bottle)['score']);
    }
}
