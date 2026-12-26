<?php

namespace App\Tests\Unit\Course;

use App\Entity\CourseProduct;
use App\Service\Course\CoursePriceOutliers;
use App\Service\Course\CourseUnits;
use PHPUnit\Framework\TestCase;

/** La regle de « Prix à vérifier »: loin des autres articles du type, promotions hors des reperes. */
final class CoursePriceOutliersTest extends TestCase
{
    /**
     * @dataProvider cases
     *
     * @param array<string, float> $prices
     * @param list<string>         $promotions
     * @param list<string>         $expected
     */
    public function testTheRule(array $prices, array $promotions, array $expected): void
    {
        $articles = [];
        foreach ($prices as $key => $price) {
            $articles[$key] = ['price' => $price, 'promotion' => in_array($key, $promotions, true)];
        }
        self::assertSame($expected, array_keys(CoursePriceOutliers::far($articles)));
    }

    /** @return iterable<string, array{array<string, float>, list<string>, list<string>}> */
    public static function cases(): iterable
    {
        yield 'plus de trois fois la mediane des autres' => [['a' => 73.05, 'b' => 19.0, 'c' => 19.9, 'd' => 21.0], [], ['a']];
        yield 'moins du tiers' => [['a' => 6.0, 'b' => 19.0, 'c' => 19.9, 'd' => 21.0], [], ['a']];
        yield 'exactement trois fois: pas encore' => [['a' => 30.0, 'b' => 10.0, 'c' => 10.0], [], []];
        yield 'exactement le tiers: pas encore' => [['a' => 10.0, 'b' => 30.0, 'c' => 30.0], [], []];
        yield 'deux articles, rapport de cinq: pas encore' => [['a' => 50.0, 'b' => 10.0], [], []];
        yield 'deux articles, plus de cinq: les deux' => [['a' => 51.0, 'b' => 10.0], [], ['a', 'b']];
        yield 'un article seul' => [['a' => 500.0], [], []];
        yield 'une promotion ne sert pas de repere' => [['a' => 20.0, 'b' => 2.0], ['b'], ['b']];
        yield 'que des promotions: aucun repere' => [['a' => 20.0, 'b' => 2.0], ['a', 'b'], []];
    }

    public function testTheMedianIsTheOneOfTheOthers(): void
    {
        $far = CoursePriceOutliers::far(['a' => ['price' => 73.05, 'promotion' => false], 'b' => ['price' => 18.0, 'promotion' => false], 'c' => ['price' => 20.0, 'promotion' => false]]);
        self::assertSame(['a' => ['around' => 19.0, 'others' => 2]], $far);
    }

    public function testTheReasonGivesBothFiguresAndSaysWhereToCorrect(): void
    {
        $good = [$this->article('b', 3.98, 200), $this->article('c', 3.98, 200), $this->article('d', 3.98, 200)];
        $rows = (new CoursePriceOutliers())->rows(['g' => $this->entry([$this->article('a', 7.305, 100), ...$good])]);
        self::assertCount(1, $rows);
        self::assertSame('73,05 € / kg, alors que les 3 autres articles de ce type sont autour de 19,90 € / kg : le contenu enregistré (100 g) est peut-être faux.', $rows[0]['reason']);
        self::assertSame('article', $rows[0]['fix']);

        $rows = (new CoursePriceOutliers())->rows(['g' => $this->entry([$this->article('a', 7.305, 100, ['contentSource' => 'label']), ...$good])]);
        self::assertStringEndsWith('le contenu lu dans le libellé du ticket (100 g) est peut-être faux.', $rows[0]['reason']);
        self::assertSame('ticket', $rows[0]['fix']);

        // Pese en caisse: pris en compte aussi, mais aucun contenu a corriger.
        $rows = (new CoursePriceOutliers())->rows(['g' => $this->entry([$this->article('a', 73.05, null, ['unit' => 'kg']), ...$good])]);
        self::assertStringContainsString('il est vendu au poids', $rows[0]['reason']);
        self::assertSame('none', $rows[0]['fix']);

        // Une promotion n'est pas un repere, et le dit.
        $rows = (new CoursePriceOutliers())->rows(['g' => $this->entry([$this->article('a', 7.305, 100), $good[0], $good[1], $this->article('p', 0.5, 200, ['promo' => 0.4])])]);
        self::assertStringContainsString('les 2 autres articles de ce type dont le prix normal est connu sont autour de 19,90 € / kg', $rows[1]['reason'] ?? $rows[0]['reason']);
    }

    public function testAConfirmedPriceLeavesTheListUntilItsContentChanges(): void
    {
        $wrong = $this->article('a', 7.305, 100);
        $entries = fn (): array => ['g' => $this->entry([$wrong, $this->article('b', 3.98, 200), $this->article('c', 3.98, 200)])];
        $product = $wrong['product'];
        $product->markPriceChecked();
        self::assertSame([], (new CoursePriceOutliers())->rows($entries()));
        // Le meme contenu enregistre de nouveau ne rouvre rien; un autre, si.
        $product->setPackageQuantity(100)->setContentUnit('g')->setUnitCount(null);
        self::assertSame([], (new CoursePriceOutliers())->rows($entries()));
        $product->setPackageQuantity(90);
        self::assertCount(1, (new CoursePriceOutliers())->rows($entries()));
        $product->markPriceChecked()->setUnitCount(2);
        self::assertNull($product->getPriceCheckedAt());
        $product->markPriceChecked()->setContentUnit('kg');
        self::assertNull($product->getPriceCheckedAt());
    }

    public function testAnotherTypeReopensTheCheckAndTheSameOneDoesNot(): void
    {
        $type = new \App\Entity\CourseProductGroup();
        $product = (new CourseProduct())->setGroup($type)->markPriceChecked()->setGroup($type);
        self::assertNotNull($product->getPriceCheckedAt());
        self::assertNull($product->setGroup(new \App\Entity\CourseProductGroup())->getPriceCheckedAt());
        self::assertNull($product->markPriceChecked()->setGroup(null)->getPriceCheckedAt());
    }

    /**
     * @dataProvider purchases
     *
     * @param list<array{0: string, 1: float, 2: ?string, 3?: array<string, mixed>}> $bought date d'achat, prix au kilo, confirmation du ticket
     */
    public function testAPurchaseFarFromTheConfirmedPriceReopensTheCheck(array $bought, ?float $validated, ?float $since): void
    {
        $change = CoursePriceOutliers::boughtSince($this->history($bought), new \DateTimeImmutable('2026-12-23 14:00'), 'kg');
        self::assertSame([$validated, $since], [$change['validated']['compare']['price'] ?? null, $change['bought']['compare']['price'] ?? null]);
    }

    /**
     * @return iterable<string, array{list<array{0: string, 1: float, 2: ?string, 3?: array<string, mixed>}>, ?float, ?float}>
     */
    public static function purchases(): iterable
    {
        $known = ['2026-12-20', 19.9, '2026-12-20 18:00'];
        yield 'plus de trois fois' => [[$known, ['2026-12-28', 73.05, '2026-12-28 18:00']], 19.9, 73.05];
        yield 'moins du tiers' => [[$known, ['2026-12-28', 6.0, '2026-12-28 18:00']], 19.9, 6.0];
        yield 'exactement trois fois: non' => [[['2026-12-20', 20.0, null], ['2026-12-28', 60.0, null]], null, null];
        yield 'proche: non' => [[$known, ['2026-12-28', 25.0, '2026-12-28 18:00']], null, null];
        yield 'en promotion: non' => [[$known, ['2026-12-28', 5.0, '2026-12-28 18:00', ['promo' => 4.0]]], null, null];
        yield 'prix vu ailleurs que sur un ticket: ce n\'est pas un achat' => [[$known, ['2026-12-28', 73.05, null, ['source' => 'web']]], null, null];
        yield 'achat du meme jour, ticket confirme apres' => [[$known, ['2026-12-23', 73.05, '2026-12-23 19:00']], 19.9, 73.05];
        yield 'achat du meme jour, deja connu: c\'est lui le prix confirme' => [[$known, ['2026-12-23', 73.05, '2026-12-23 09:00']], null, null];
        yield 'vieux ticket importe apres' => [[$known, ['2026-11-02', 73.05, '2026-12-28 18:00']], null, null];
        yield 'le plus recent des achats tres differents' => [[$known, ['2026-12-26', 90.0, null], ['2026-12-28', 73.05, null], ['2026-12-29', 20.0, null]], 19.9, 73.05];
        yield 'ticket reconfirme depuis: son achat reste le prix confirme' => [[['2026-12-20', 19.9, '2026-12-30 10:00'], ['2026-12-28', 73.05, '2026-12-28 18:00']], 19.9, 73.05];
        yield 'aucun prix connu alors' => [[['2026-12-28', 73.05, null]], null, null];
    }

    public function testTheRowSaysBothPrices(): void
    {
        $article = $this->article('a', 7.305, 100);
        $article['product']->markPriceChecked();
        $article['history'] = $this->history([['2026-12-01', 19.9, '2026-12-01 10:00'], [date('Y-m-d', strtotime('+2 days')), 73.05, date('Y-m-d H:i', strtotime('+2 days'))]]);
        $rows = (new CoursePriceOutliers())->rows(['g' => $this->entry([$article])]);
        self::assertCount(1, $rows);
        self::assertSame('Validé à 19,90 € / kg le ' . date('d/m/Y') . ', acheté depuis à 73,05 € / kg : le contenu enregistré (100 g) est peut-être faux.', $rows[0]['reason']);
    }

    /**
     * @param list<array{0: string, 1: float, 2: ?string, 3?: array<string, mixed>}> $bought
     *
     * @return list<array<string, mixed>>
     */
    private function history(array $bought): array
    {
        $prices = [];
        foreach ($bought as $index => $one) {
            $prices[] = ($one[3] ?? []) + ['unitPrice' => $one[1] / 10, 'unit' => 'piece', 'content' => ['quantity' => 100.0, 'unit' => 'g'], 'contentSource' => 'article', 'count' => null, 'date' => new \DateTimeImmutable($one[0]), 'source' => 'ticket', 'promo' => null, 'storeId' => 1, 'lineId' => $index + 1,
                'knownAt' => $one[2] !== null ? new \DateTimeImmutable($one[2]) : null, 'compare' => ['price' => $one[1], 'unit' => 'kg', 'label' => 'kg', 'exact' => true]];
        }

        return $prices;
    }

    public function testATypeWithoutComparisonUnitIsNotChecked(): void
    {
        $entry = $this->entry([$this->article('a', 50.0, 100), $this->article('b', 1.0, 200)]);
        self::assertCount(2, (new CoursePriceOutliers())->rows(['g' => $entry]));
        self::assertSame([], (new CoursePriceOutliers())->rows(['g' => ['compareUnit' => null, 'unit' => 'piece'] + $entry]));
    }

    /**
     * @param array<string, mixed> $more
     *
     * @return array<string, mixed>
     */
    private function article(string $id, float $unitPrice, ?float $grams, array $more = []): array
    {
        $content = $grams !== null ? ['quantity' => $grams, 'unit' => 'g'] : null;
        $price = $more + ['unitPrice' => $unitPrice, 'unit' => 'piece', 'content' => $content, 'contentSource' => $content !== null ? 'article' : null, 'count' => null, 'date' => new \DateTimeImmutable('2026-12-01'), 'source' => 'ticket', 'promo' => null, 'storeId' => 1];
        $price['compare'] = CourseUnits::compare($price['unitPrice'], $price['unit'], $content, null, 'kg');

        return ['id' => $id, 'product' => (new CourseProduct())->setPackageQuantity($grams)->setContentUnit($grams !== null ? 'g' : null), 'count' => null, 'prices' => [1 => $price]];
    }

    /**
     * Un article seul dans son type: compare a la mediane de sa sous-categorie, dans la meme unite, a partir de trois
     * articles.
     */
    public function testAnArticleAloneInItsTypeIsComparedWithItsSubcategory(): void
    {
        $alone = fn (array $article, array $more = []): array => $more + ['sub' => 7, 'subName' => 'Produits ménagers', 'group' => new \App\Entity\CourseProductGroup()] + $this->entry([$article]);
        $rows = fn (array $entries, float $factor = 10.0, int $min = 3): array => (new CoursePriceOutliers($factor, $min))->rows($entries);
        $others = ['b' => $alone($this->article('b', 2.0, 200)), 'c' => $alone($this->article('c', 2.0, 200)), 'd' => $alone($this->article('d', 2.2, 200))];

        // 1 000 € / kg pour 10 € / kg autour: signale, avec les deux chiffres.
        $found = $rows(['a' => $alone($this->article('a', 2.0, 2))] + $others);
        self::assertSame(['a'], array_map(static fn (array $row): string => $row['article']['id'], $found));
        self::assertStringContainsString('seul article de son type', $found[0]['reason']);
        self::assertStringContainsString('« Produits ménagers »', $found[0]['reason']);
        self::assertStringContainsString('10,00 € / kg', $found[0]['reason']);

        // Exactement dix fois: pas encore; deux reperes seulement, autre sous-categorie, ou « Ce prix est juste »:
        // rien.
        self::assertSame([], $rows(['a' => $alone($this->article('a', 20.0, 200))] + $others));
        self::assertSame([], $rows(['a' => $alone($this->article('a', 2.0, 2)), 'b' => $others['b'], 'c' => $others['c']]));
        self::assertCount(1, $rows(['a' => $alone($this->article('a', 2.0, 2)), 'b' => $others['b'], 'c' => $others['c']], 10.0, 2));
        self::assertSame([], $rows(['a' => $alone($this->article('a', 2.0, 2), ['sub' => 8])] + $others));
        self::assertSame([], $rows(['a' => $alone($this->article('a', 2.0, 2), ['unit' => 'l', 'unitLabel' => 'l'])] + $others));
        $right = $this->article('a', 2.0, 2);
        $right['product']->markPriceChecked();
        self::assertSame([], $rows(['a' => $alone($right)] + $others));
    }

    /**
     * @param list<array<string, mixed>> $articles
     *
     * @return array<string, mixed>
     */
    private function entry(array $articles): array
    {
        return ['name' => 'Bonbons de chocolat', 'articles' => $articles, 'compareUnit' => 'kg', 'unit' => 'kg', 'unitLabel' => 'kg'];
    }
}
