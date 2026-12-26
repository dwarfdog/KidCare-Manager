<?php

namespace App\Tests\Unit\Course;

use App\Entity\CourseProduct;
use App\Entity\CourseProductGroup;
use App\Entity\CourseReceiptLine;
use App\Service\Course\CourseOrder;
use App\Service\Course\CoursePriceBook;
use App\Service\Course\CourseUnits;
use PHPUnit\Framework\TestCase;

/**
 * Catalogue par type de produit: une seule comparaison « à l'unité » (l'ancienne « à la pièce » y est fondue),
 * le contenu d'un paquet et le nom d'un article dits d'une seule facon, l'ordre commun des familles, et la
 * priorite des trois sources du contenu d'un achat (ligne du ticket, libelle, article).
 */
final class CourseCatalogueModelTest extends TestCase
{
    public function testPerUnitDividesThePriceByTheNumberOfUnitsInThePack(): void
    {
        // 3,00 € les 12 oeufs: 0,25 € l'oeuf.
        $eggs = CourseUnits::compare(3.00, 'piece', null, 12.0, 'unit', 'œuf');
        self::assertSame([0.25, 'unit', 'œuf', true], [$eggs['price'], $eggs['unit'], $eggs['label'], $eggs['exact']]);
        // L'ancien reglage « à la pièce » se lit de la meme facon, sans nom d'unite.
        $legacy = CourseUnits::compare(3.00, 'piece', null, 12.0, 'piece');
        self::assertSame([0.25, 'unit', 'pièce'], [$legacy['price'], $legacy['unit'], $legacy['label']]);
        // Un ancien « lot de 6 » tient lieu de nombre d'unites.
        self::assertSame(0.5, CourseUnits::compare(3.00, 'piece', ['quantity' => 6.0, 'unit' => 'piece'], null, 'unit', null)['price']);
    }

    public function testAMissingCountIsOneUnitOnlyWhenTheUnitHasNoName(): void
    {
        // Sans nom d'unite (« pièce »): un paquet sans nombre compte pour une piece.
        self::assertSame([7.99, 'pièce'], [CourseUnits::compare(7.99, 'piece', null, null, 'unit', null)['price'], CourseUnits::compare(7.99, 'piece', null, null, 'unit', null)['label']]);
        self::assertSame(7.99, CourseUnits::compare(7.99, 'piece', null, null, 'unit', 'Pièce')['price']);
        // Unite nommee: le nombre manque, rien n'est suppose.
        self::assertNull(CourseUnits::compare(7.99, 'piece', null, null, 'unit', 'œuf'));
        // Un prix au kilo ne se ramene pas a l'unite.
        self::assertNull(CourseUnits::compare(12.90, 'kg', null, null, 'unit', null));
        // Au kilo et au litre: par le contenu total du paquet.
        self::assertSame(0.6, CourseUnits::compare(4.14, 'piece', ['quantity' => 6.9, 'unit' => 'l'], 6.0, 'l')['price']);
        self::assertNull(CourseUnits::compare(4.14, 'piece', ['quantity' => 6.9, 'unit' => 'l'], 6.0, 'kg'));
    }

    public function testAPackIsSaidInOneWay(): void
    {
        self::assertSame('6 × 1,15 l', CourseUnits::pack(6, 6.9, 'l'));
        self::assertSame('6 × 330 ml', CourseUnits::pack(6, 1.98, 'l'));
        self::assertSame('12 œufs', CourseUnits::pack(12, null, null, 'œuf'));
        self::assertSame('250 g', CourseUnits::pack(null, 250, 'g'));
        self::assertSame('1,5 l', CourseUnits::pack(1, 1.5, 'l'));
        self::assertSame('4 pièces', CourseUnits::pack(4, null, null));
        self::assertSame('1 œuf', CourseUnits::pack(1, null, null, 'œuf'));
        // Rien de connu, ou un paquet d'une piece: rien a dire.
        self::assertSame(['', ''], [CourseUnits::pack(null, null, null), CourseUnits::pack(1, null, null)]);
        // Ancien « lot de 10 »: un nombre d'unites.
        self::assertSame('10 pièces', CourseUnits::pack(null, 10, 'piece'));
        self::assertSame(['œufs', 'rouleaux', 'rouleaux de papier', 'pièce', 'noix'], [CourseUnits::plural('œuf', 12), CourseUnits::plural('rouleau', 6), CourseUnits::plural('rouleau de papier', 2), CourseUnits::plural('pièce', 1), CourseUnits::plural('noix', 3)]);
    }

    public function testAnArticleIsNamedBrandPrecisionContent(): void
    {
        self::assertSame('Président · râpé · 250 g', CourseUnits::article('Président', 'râpé', '250 g', 'EMMENTAL RAPE 250G'));
        self::assertSame('Cristaline · 6 × 1,15 l', CourseUnits::article('Cristaline', null, '6 × 1,15 l', 'CRISTALINE'));
        // Sans marque: la precision suffit, sans « Sans marque connue ».
        self::assertSame('demi-sel · 250 g', CourseUnits::article(null, 'demi-sel', '250 g', 'BEURRE'));
        // Ni marque ni precision: le libelle du produit tient lieu de nom.
        self::assertSame('OEUFS SOL · 12 œufs', CourseUnits::article('', '  ', '12 œufs', 'OEUFS SOL'));
        self::assertSame('OEUFS SOL', CourseUnits::article(null, null, '', 'OEUFS SOL'));
    }

    public function testFamiliesAndSubcategoriesAreOrderedAToZWithCatchAllsLast(): void
    {
        $sorted = CourseOrder::sort(['Viandes & Poissons', 'Autres', 'épicerie sucrée', 'Boissons', 'Divers', 'Épicerie salée', 'bébé', 'Animalerie'], static fn (string $name): string => $name);
        self::assertSame(['Animalerie', 'bébé', 'Boissons', 'Épicerie salée', 'épicerie sucrée', 'Viandes & Poissons', 'Autres', 'Divers'], $sorted);
        self::assertLessThan(0, CourseOrder::compare('Zèbres', 'Autres'));
        self::assertGreaterThan(0, CourseOrder::compare('divers', 'Yaourts'));
        self::assertSame(0, CourseOrder::compare('Divers', 'Divers'));
    }

    public function testTheLegacyPerPieceSettingsAreReadAsPerUnit(): void
    {
        $group = (new CourseProductGroup())->setCompare('piece', 'ancien');
        self::assertSame(['unit', null], [$group->getCompareUnit(), $group->getCompareLabel()]);
        self::assertNull((new CourseProductGroup())->setCompare('unit', 'Pièce')->getCompareLabel());
        self::assertSame('œuf', (new CourseProductGroup())->setCompare('unit', ' œuf ')->getCompareLabel());
        self::assertNull((new CourseProductGroup())->setCompare('kg', 'œuf')->getCompareLabel());
        self::assertSame(['kg', 'l', 'unit'], CourseProductGroup::COMPARE_UNITS);

        $article = (new CourseProduct())->setCompareUnit('piece');
        self::assertSame(['unit', null], [$article->getCompareUnit(), $article->getCompareLabel()]);
        self::assertSame('rouleau', (new CourseProduct())->setCompareUnit('unit', 'rouleau')->getCompareLabel());
        // Un ancien « lot de N » recu apres coup devient le nombre d'unites, sans ecraser celui qui est connu.
        $lot = (new CourseProduct())->setPackageQuantity(10)->setContentUnit('piece');
        self::assertSame([10.0, null, null], [$lot->getUnitCount(), $lot->getPackageQuantity(), $lot->getContentUnit()]);
        $known = (new CourseProduct())->setUnitCount(6)->setPackageQuantity(10)->setContentUnit('piece');
        self::assertSame([6.0, null], [$known->getUnitCount(), $known->getPackageQuantity()]);
        self::assertNull((new CourseProduct())->setPackageQuantity(3)->setContentUnit('boîte')->getContentUnit());
    }

    public function testALineKeepsItsOwnContentOnlyWhenItIsUsable(): void
    {
        $line = (new CourseReceiptLine())->setContent('385', 'g');
        self::assertSame([385.0, 'g'], [$line->getContentQuantity(), $line->getContentUnit()]);
        self::assertSame([6.0, 'piece'], [$line->setContent(6, 'piece')->getContentQuantity(), $line->getContentUnit()]);
        foreach ([['', 'g'], [null, 'g'], [0, 'g'], [-2, 'kg'], [2, 'lot'], [2, null]] as [$quantity, $unit]) {
            $line->setContent($quantity, $unit);
            self::assertSame([null, null], [$line->getContentQuantity(), $line->getContentUnit()]);
        }
    }

    public function testTheContentOfAPurchaseComesFromTheLineThenTheLabelThenTheArticle(): void
    {
        $article = ['quantity' => 200.0, 'unit' => 'g'];
        // Saisi sur la ligne: passe devant le libelle et devant l'article.
        $typed = CoursePriceBook::measure('MIMOLETTE 250G', 'piece', 4.62, $article, ['quantity' => 385.0, 'unit' => 'g']);
        self::assertSame(['line', 385.0, false, 12.0, 'kg'], [$typed['contentSource'], $typed['content']['quantity'], $typed['contentFromLabel'], round((float) $typed['referencePrice'], 2), $typed['referenceUnit']]);
        // Ecrit dans le libelle: passe devant l'article.
        $label = CoursePriceBook::measure('MIMOLETTE 250G', 'piece', 3.00, $article);
        self::assertSame(['label', 250.0, true, 12.0], [$label['contentSource'], $label['content']['quantity'], $label['contentFromLabel'], round((float) $label['referencePrice'], 2)]);
        // Rien sur le ticket: l'article.
        $known = CoursePriceBook::measure('MIMOLETTE', 'piece', 3.00, $article);
        self::assertSame(['article', 200.0, false, 15.0], [$known['contentSource'], $known['content']['quantity'], $known['contentFromLabel'], round((float) $known['referencePrice'], 2)]);
        // Un nombre d'unites lu dans le libelle ne dit rien du poids: il est rendu a part.
        $count = CoursePriceBook::measure('OEUFS X10', 'piece', 2.50, null);
        self::assertSame([null, null, 10.0, null], [$count['contentSource'], $count['content'], $count['count'], $count['referencePrice']]);
        // Un nombre colle a une taille donne le total et le nombre d'unites.
        foreach (['COLA 12X33CL' => [3960.0, 12.0], 'EAU 6x1,5L' => [9.0, 6.0], 'BEURRE 2x250g' => [500.0, 2.0], 'COLA 33CL X6' => [1980.0, 6.0], 'BEURRE 250G' => [250.0, null], 'PRINCE X3 900G' => [900.0, null]] as $written => $expected) {
            $read = CoursePriceBook::measure($written, 'piece', 2.50, null);
            self::assertSame($expected, [$read['content']['quantity'] ?? null, $read['count']], $written);
        }
        $both = CoursePriceBook::measure('YAOURTS X4', 'piece', 2.00, ['quantity' => 500.0, 'unit' => 'g']);
        self::assertSame(['article', 4.0, 4.0], [$both['contentSource'], $both['count'], round((float) $both['referencePrice'], 2)]);
    }

    public function testWhatAPriceBuysIsWrittenInCorrectFrench(): void
    {
        $said = static fn (?float $count, ?float $quantity, ?string $unit, ?string $label = null): string => CourseUnits::phrase($count, $quantity, $unit, $label);
        self::assertSame(['le kg', 'le litre', 'les 500 g', 'pour 1,5 l', 'pour 0,5 kg', 'pour 1,5 l'], [$said(null, 1.0, 'kg'), $said(1.0, 1.0, 'l'), $said(null, 500.0, 'g'), $said(null, 1.5, 'l'), $said(null, 0.5, 'kg'), $said(1.0, 1.5, 'l')]);
        self::assertSame(['pour 2,5 œufs', "pour 1\u{00A0}500,5 g"], [$said(2.5, null, null, 'œuf'), $said(null, 1500.5, 'g')]);
        self::assertSame(['la tablette', 'le rouleau de papier', 'l\'œuf', 'l\'éponge', 'pour 1 bidule', 'la Tablette'], array_map(static fn (string $label): string => $said(1.0, null, null, $label), ['tablette', 'rouleau de papier', 'œuf', 'éponge', 'bidule', 'Tablette']));
        self::assertSame(['les 6 œufs', 'les 3 pièces', 'les 6 × 1,15 l', '', ''], [$said(6.0, null, null, 'œuf'), $said(3.0, null, null), $said(6.0, 6.9, 'l'), $said(1.0, null, null), $said(null, null, null, 'œuf')]);
    }

    /** Memes textes que assets/lib/count-phrase.js, compare au meme fichier par tests/e2e/count-phrase.spec.js. */
    public function testACountedPackIsWrittenAsInTheBrowser(): void
    {
        $cases = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/Fixtures/count_phrases.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertGreaterThan(10, count($cases));
        self::assertSame(array_column($cases, 'text'), array_map(static fn (array $case): string => CourseUnits::phrase($case['count'], null, null, $case['label']), $cases));
    }

    /** Memes textes que countedPrice() de assets/lib/count-phrase.js, compare au meme fichier par tests/e2e/count-phrase.spec.js. */
    public function testAPriceForOneUnitIsWrittenAsInTheBrowser(): void
    {
        $cases = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/Fixtures/counted_prices.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertGreaterThan(15, count($cases));
        self::assertSame(array_column($cases, 'text'), array_map(static function (array $case): string {
            $compare = CourseUnits::compare((float) $case['price'], CourseProduct::UNIT_PIECE, null, $case['count'] !== null ? (float) $case['count'] : null, 'unit', $case['label']);

            return CourseUnits::price($compare['price'] ?? null, $compare['label'] ?? '');
        }, $cases));
    }

    public function testKnownDifferentCountsAreComparedByTheUnitWithoutAChosenUnit(): void
    {
        $price = static fn (float $unitPrice, ?float $count, ?array $content = null): array => ['unitPrice' => $unitPrice, 'unit' => 'piece', 'content' => $content, 'count' => $count];
        self::assertTrue(CourseUnits::severalCounts([$price(2.0, 1.0), $price(2.6, 3.0)]));
        self::assertFalse(CourseUnits::severalCounts([$price(2.0, 3.0), $price(2.6, 3.0), $price(1.0, null)]));
        // Un poids connu: ces prix se comparent au kilo.
        self::assertFalse(CourseUnits::severalCounts([$price(2.0, 1.0), $price(2.6, 3.0, ['quantity' => 300.0, 'unit' => 'g'])]));
        self::assertSame([0.8667, 'unit', 'pièce'], array_slice(array_values(CourseUnits::compare(2.6, 'piece', null, 3.0, null, null, true) ?? []), 0, 3));
        self::assertSame([2.6, 'piece', 'pièce'], array_slice(array_values(CourseUnits::compare(2.6, 'piece', null, 3.0, null) ?? []), 0, 3));
        self::assertSame([2.6, 'piece', 'pièce'], array_slice(array_values(CourseUnits::compare(2.6, 'piece', null, null, null, null, true) ?? []), 0, 3));
    }
}
