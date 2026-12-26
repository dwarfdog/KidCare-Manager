<?php

namespace App\Tests\Unit\Course;

use App\Service\Course\ImageTextExtractor;
use App\Service\Course\Label\CourseLabelParser;
use App\Service\Course\Label\CourseLabelReader;
use PHPUnit\Framework\TestCase;

/**
 * Lecture d'une etiquette de rayon: les prix et ce que l'etiquette en dit, le prix de base ramene au kilo ou au litre,
 * le contenu, la consigne jamais proposee.
 *
 * Etiquettes inventees; les images sont celles de tests/Fixtures/labels.
 */
final class CourseLabelParserTest extends TestCase
{
    /**
     * @dataProvider labels
     *
     * @param list<array{0: float, 1: string}>            $prices
     * @param array{value: float, unit: string}|null     $base
     * @param array{0: ?float, 1: float, 2: string}|null $content
     */
    public function testWhatALabelSays(string $text, array $prices, ?array $base, ?array $content, ?float $deposit = null, bool $promo = false): void
    {
        $read = CourseLabelParser::parse(self::words($text));
        self::assertSame($prices, array_map(static fn (array $price): array => [$price['value'], $price['kind']], $read['prices']));
        self::assertEquals($base, $read['base']);
        self::assertEquals($content, $read['content'] !== null ? [$read['content']['count'], $read['content']['each'], $read['content']['unit']] : null);
        self::assertSame($deposit, $read['deposit']);
        self::assertSame($promo, $read['promo']);
    }

    /** @return iterable<string, array<int, mixed>> */
    public static function labels(): iterable
    {
        yield 'francaise simple' => ["COQUILLETTES 500 g\n1,89 €\nPrix au kg : 3,78 €", [[1.89, 'main']], ['value' => 3.78, 'unit' => 'kg'], [null, 500.0, 'g']];
        yield 'le litre' => ["JUS D'ORANGE 6 x 20 cl\n2,40 €\nle litre 2,00 €", [[2.4, 'main']], ['value' => 2.0, 'unit' => 'l'], [6.0, 200.0, 'ml']];
        yield 'euro barre oblique kg' => ["RIZ 1 kg\n2,15€\n2,15 €/kg", [[2.15, 'main']], ['value' => 2.15, 'unit' => 'kg'], [null, 1.0, 'kg']];
        yield 'allemande' => ["Haferflocken 500 g\n0.99\n1 kg = 1.98 €", [[0.99, 'main']], ['value' => 1.98, 'unit' => 'kg'], [null, 500.0, 'g']];
        yield 'grundpreis pour 100 g' => ["Frischkäse 200 g\n1,49\nGrundpreis je 100 g 0,75 €", [[1.49, 'main']], ['value' => 7.5, 'unit' => 'kg'], [null, 200.0, 'g']];
        yield '100 g = entre parentheses' => ["Salami 80 g\n1,59\n(100 g = 1,99 €)", [[1.59, 'main']], ['value' => 19.9, 'unit' => 'kg'], [null, 80.0, 'g']];
        yield 'pfand jamais un prix' => ["Mineralwasser 6 x 1,5 l\n2,94\nzzgl. Pfand 1,50 €\n1 l = 0,33 €", [[2.94, 'main']], ['value' => 0.33, 'unit' => 'l'], [6.0, 1.5, 'l'], 1.5];
        yield 'pfand ecrit au-dessus' => ["Limo 1 l\n0,79\nzzgl. Pfand\n0,25 €", [[0.79, 'main']], null, [null, 1.0, 'l'], 0.25];
        yield 'consigne' => ["Limonade 75 cl\n1,95 €\nconsigne 0,20 €", [[1.95, 'main']], null, [null, 750.0, 'ml'], 0.2];
        yield 'carte' => ["YAOURTS 12 x 125 g\nSans la carte 2,40 €\nAvec la carte 1,92 €", [[2.4, 'nocard'], [1.92, 'card']], null, [12.0, 125.0, 'g']];
        yield 'karte' => ["Brot 750 g\nohne K-Card 2,29\nmit K-Card 1,79", [[2.29, 'nocard'], [1.79, 'card']], null, [null, 750.0, 'g']];
        yield 'statt' => ["Kaffee 500 g\nAktion\n4,99\nstatt 6,99", [[4.99, 'main'], [6.99, 'old']], null, [null, 500.0, 'g'], null, true];
        yield 'deux prix sans un mot' => ["CAFE 250 g\nPROMO -25%\n2,99 €\n3,99 €", [[2.99, 'main'], [3.99, 'other']], null, [null, 250.0, 'g'], null, true];
        yield 'economie jamais un prix' => ["LESSIVE 1,5 l\n5,90 €\nsoit 1,00 € d'economie\nvotre economie 1,00 €", [[5.9, 'main'], [1.0, 'other']], null, [null, 1.5, 'l']];
        yield 'vendu au poids' => ["TOMATES RONDES\n2,99 € le kg", [[2.99, 'weight']], ['value' => 2.99, 'unit' => 'kg'], null];
        yield 'code et date ne sont pas des prix' => ["PATES 500 g\n1,20 €\n3 256 540 001 234\n12.05.2026", [[1.2, 'main']], null, [null, 500.0, 'g']];
        yield 'rien de lisible' => ["PRODUIT\nabc", [], null, null];
    }

    public function testCentsWrittenSmallAndHighJoinTheirEuros(): void
    {
        $word = static fn (string $text, int $left, int $top, int $width, int $height, string $line = '1'): array => compact('text', 'left', 'top', 'width', 'height', 'line');
        foreach (['€90', '90', ',90'] as $cents) {
            $read = CourseLabelParser::parse([$word('6', 500, 220, 85, 127), $word($cents, 611, 217, 124, 57)]);
            self::assertSame([6.9], array_column($read['prices'], 'value'), $cents);
        }
        // « 6 » et « 90 » de meme taille, ou loin l'un de l'autre: pas un prix.
        self::assertSame([], CourseLabelParser::parse([$word('6', 500, 220, 85, 127), $word('90', 611, 220, 124, 127)])['prices']);
        self::assertSame([], CourseLabelParser::parse([$word('6', 10, 220, 85, 127), $word('90', 611, 217, 124, 57)])['prices']);
        // « 189 » en tres grand, sans virgule: montre, avec le doute.
        $doubt = CourseLabelParser::parse([$word('PATES', 0, 0, 90, 30), $word('500', 0, 40, 50, 25, '2'), $word('g', 60, 40, 15, 25, '2'), $word('189', 300, 100, 200, 120, '3')]);
        self::assertSame([[1.89, false]], array_map(static fn (array $price): array => [$price['value'], $price['sure']], $doubt['prices']));
    }

    public function testTheBasePriceOnlyChecksThePrice(): void
    {
        $price = static fn (float $value): array => ['value' => $value, 'unit' => 'piece', 'kind' => 'main', 'sure' => true, 'size' => 1];
        $content = ['count' => null, 'each' => 500.0, 'unit' => 'g', 'quantity' => 500.0];
        self::assertSame(['computed' => 3.78, 'agrees' => true], CourseLabelParser::check($price(1.89), $content, ['value' => 3.78, 'unit' => 'kg']));
        self::assertSame(['computed' => 3.38, 'agrees' => false], CourseLabelParser::check($price(1.69), $content, ['value' => 3.78, 'unit' => 'kg']));
        self::assertNull(CourseLabelParser::check($price(1.69), $content, ['value' => 3.78, 'unit' => 'l']));
        self::assertNull(CourseLabelParser::check($price(1.69), null, ['value' => 3.78, 'unit' => 'kg']));
    }

    /**
     * Le vrai Tesseract sur les etiquettes dessinees: cela ne dit rien de la justesse sur de vraies photos.
     *
     * @dataProvider images
     *
     * @param list<float> $prices
     */
    public function testTheRealTesseractReadsTheDrawnLabels(string $name, array $prices, float $quantity, ?float $deposit = null): void
    {
        $reader = new CourseLabelReader(new ImageTextExtractor((string) (getenv('TESSERACT_BINARY_PATH') ?: 'tesseract'), 'fra'));
        try {
            $read = $reader->read(__DIR__ . '/../../Fixtures/labels/' . $name . '.jpg', str_starts_with($name, 'de') ? 'DE' : 'FR');
        } catch (\RuntimeException $exception) {
            self::markTestSkipped($exception->getMessage());
        }
        $found = array_column($read['prices'], 'value');
        sort($found);
        self::assertSame($prices, $found);
        self::assertSame($quantity, $read['content']['quantity'] ?? null);
        self::assertSame($deposit, $read['deposit']);
        // Au moins un prix lu concorde avec le prix de base de l'etiquette.
        self::assertContains(true, array_map(static fn (array $price): bool => CourseLabelParser::check($price, $read['content'], $read['base'])['agrees'] ?? false, $read['prices']));
    }

    /** @return iterable<string, array<int, mixed>> */
    public static function images(): iterable
    {
        yield 'fr-simple' => ['fr-simple', [1.89], 500.0];
        yield 'fr-exposant' => ['fr-exposant', [6.9], 750.0];
        yield 'fr-barre' => ['fr-barre', [2.99, 3.99], 250.0];
        yield 'fr-carte' => ['fr-carte', [1.92, 2.4], 1500.0];
        yield 'de-simple' => ['de-simple', [0.99], 500.0];
        yield 'de-exposant' => ['de-exposant', [1.49], 200.0];
        yield 'de-pfand' => ['de-pfand', [2.94], 9.0, 1.5];
        yield 'de-karte' => ['de-karte', [1.79, 2.29], 750.0];
    }

    public function testAMissingLanguageOrProgramIsSaidPlainly(): void
    {
        self::assertSame('deu', CourseLabelReader::language('DE'));
        self::assertSame('fra', CourseLabelReader::language('FR'));
        self::assertSame('fra', CourseLabelReader::language(null));
        $extractor = new ImageTextExtractor('tesseract', 'fra');
        (new \ReflectionProperty($extractor, 'installed'))->setValue($extractor, ['fra', 'osd']);
        try {
            $extractor->words(__FILE__, 'deu');
            self::fail('La langue absente devait etre dite.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('allemand n\'est pas installée sur le serveur (paquet tesseract-ocr-deu)', $exception->getMessage());
        }
        $this->expectExceptionMessage('La lecture des étiquettes ne fonctionne pas sur le serveur');
        (new ImageTextExtractor('programme-absent', 'fra'))->words(__FILE__, 'fra');
    }

    /** @return list<array{text: string, left: int, top: int, width: int, height: int, line: string}> */
    private static function words(string $text): array
    {
        $words = [];
        foreach (explode("\n", $text) as $row => $line) {
            $left = 0;
            foreach (explode(' ', $line) as $word) {
                $words[] = ['text' => $word, 'left' => $left, 'top' => $row * 30, 'width' => 10 * mb_strlen($word), 'height' => 20, 'line' => (string) $row];
                $left += 10 * mb_strlen($word) + 10;
            }
        }

        return $words;
    }
}
