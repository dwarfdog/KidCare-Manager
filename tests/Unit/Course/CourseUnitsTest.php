<?php

namespace App\Tests\Unit\Course;

use App\Entity\CourseImportProfile;
use App\Service\Course\CourseProductMatcher;
use App\Service\Course\CourseStructuredRowReader;
use App\Service\Course\CourseUnits;
use PHPUnit\Framework\TestCase;

/**
 * Unites, rapprochement par mots entiers et colonnes d'un tableur reconnues a leur en-tete.
 */
final class CourseUnitsTest extends TestCase
{
    public function testQuantitiesConvertOnlyInsideTheSameFamily(): void
    {
        self::assertSame(0.5, CourseUnits::convert(500.0, 'g', 'kg'));
        self::assertSame(1500.0, CourseUnits::convert(1.5, 'l', 'ml'));
        self::assertSame(2.0, CourseUnits::convert(2.0, 'piece', 'piece'));
        // Deux pieces ne font pas deux kilos, un litre ne fait pas un kilo.
        self::assertNull(CourseUnits::convert(2.0, 'piece', 'kg'));
        self::assertNull(CourseUnits::convert(1.0, 'l', 'kg'));
    }

    /**
     * Un prix sous dix centimes qui n'est pas un centime rond: trois decimales, quatre au gramme et au millilitre.
     * Memes textes que dans le navigateur, compare au meme fichier par tests/e2e/count-phrase.spec.js.
     */
    public function testATinyPriceIsWrittenTheSameWayEverywhere(): void
    {
        $cases = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/Fixtures/unit_prices.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertGreaterThan(15, count($cases));
        $expected = array_column($cases, 'text');
        self::assertSame($expected, array_map(static fn (array $case): string => CourseUnits::price($case['price'], $case['label']), $cases));
        self::assertSame($expected, array_map(static fn (array $case): string => CourseUnits::unitPrice($case['price'], $case['unit']), $cases));
        self::assertSame(["0,0125\u{202F}€ / g", "0,045\u{202F}€"], [CourseUnits::sold(0.0125, 'g'), CourseUnits::sold(0.045, 'piece')]);
    }

    public function testQuantitiesAndPricesAreShownTheWayTheyAreRead(): void
    {
        self::assertSame('3', CourseUnits::quantity('3.000', 'piece'));
        self::assertSame('0,596 kg', CourseUnits::quantity(0.596, 'kg'));
        self::assertSame('1,5 l', CourseUnits::quantity('1.500', 'l'));
        self::assertSame('12,95 € / kg', CourseUnits::unitPrice('12.9500', 'kg'));
        self::assertSame('0,98 € / pièce', CourseUnits::unitPrice(0.98, 'piece'));
        self::assertSame('0,0125 € / g', CourseUnits::unitPrice(0.0125, 'g'));
        self::assertSame('—', CourseUnits::unitPrice(null, 'kg'));
    }

    public function testAProductNameMatchesWholeWordsOnly(): void
    {
        self::assertTrue(CourseProductMatcher::containsWords('lait demi ecreme 1l', 'lait'));
        self::assertTrue(CourseProductMatcher::containsWords('chocolat au lait', 'lait'));
        self::assertFalse(CourseProductMatcher::containsWords('laitue iceberg', 'lait'));
        self::assertFalse(CourseProductMatcher::containsWords('pains au chocolat', 'pain'));
        self::assertFalse(CourseProductMatcher::containsWords('lait', ''));
    }

    public function testSpreadsheetColumnsAreRecognisedByTheirHeader(): void
    {
        $reader = new CourseStructuredRowReader();

        $mapping = $reader->guessMapping(['Produit', 'Quantité', 'Prix unitaire', 'Total']);
        self::assertSame(['unitPrice' => 'Prix unitaire', 'quantity' => 'Quantité', 'label' => 'Produit', 'total' => 'Total'], $mapping);
        $lines = $reader->mapRows([
            ['Produit' => 'Lait demi ecreme 1L', 'Quantité' => '3', 'Prix unitaire' => '0,98', 'Total' => '2,94'],
            ['Produit' => 'Bananes vrac', 'Quantité' => '0,845', 'Prix unitaire' => '1,99', 'Total' => '1,68'],
            ['Produit' => '', 'Quantité' => '', 'Prix unitaire' => '', 'Total' => ''],
        ], $mapping);
        self::assertCount(2, $lines);
        self::assertSame(['Lait demi ecreme 1L', 3.0, 0.98, 2.94], [$lines[0]->rawLabel, $lines[0]->quantity, $lines[0]->unitPrice, $lines[0]->lineTotal]);
        self::assertSame(0.845, $lines[1]->quantity);

        // "Nombre" n'est pas un nom de produit; "Prix" seul est le montant de la ligne.
        self::assertSame(['label' => 'Désignation', 'total' => 'Prix'], $reader->guessMapping(['Nombre', 'Désignation', 'Prix']));
        // Sans libelle ou sans montant, rien n'est devine.
        self::assertNull($reader->guessMapping(['Colonne A', 'Colonne B']));
        self::assertNull($reader->guessMapping(['Produit', 'Quantité']));

        // Un profil d'import est prioritaire pour le choix des colonnes.
        $profile = (new CourseImportProfile())->setMapping(['label' => 'Colonne A', 'total' => 'Colonne B']);
        self::assertSame('Sel', $reader->mapRowsToLines([['Colonne A' => 'Sel', 'Colonne B' => '0,45']], $profile)[0]->rawLabel);
    }
}
