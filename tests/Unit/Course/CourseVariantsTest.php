<?php

namespace App\Tests\Unit\Course;

use App\Service\Course\CourseVariants;
use PHPUnit\Framework\TestCase;

/**
 * Les declinaisons d'un meme produit (autre gout, parfum ou taille) dans un type: meme marque, meme contenu connu,
 * precisions differentes; plus les paires ayant recu la reponse « Déclinaison différente ».
 */
final class CourseVariantsTest extends TestCase
{
    private const GOURDE = 'mass:150:';

    public function testVariantsArePutTogetherWhereTheFirstOneStands(): void
    {
        $rows = array_map(static fn (string $id): array => ['id' => $id], ['a', 'c', 'x', 'b', 'y']);
        self::assertSame(['a', 'b', 'c', 'x', 'y'], array_column(CourseVariants::together($rows, [['ids' => ['b', 'c', 'absent']]]), 'id'));
        self::assertSame($rows, CourseVariants::together($rows, []));
    }

    public function testArticlesOfTheSameBrandAndContentWithDifferentPrecisionsAreVariants(): void
    {
        $groups = CourseVariants::group([
            3 => ['brand' => 'p tit deli', 'precision' => 'fraise', 'content' => self::GOURDE],
            1 => ['brand' => 'p tit deli', 'precision' => 'framboise cassis', 'content' => self::GOURDE],
            2 => ['brand' => 'p tit deli', 'precision' => 'pomme', 'content' => self::GOURDE],
            // Autre marque, autre contenu, contenu inconnu: pas des declinaisons des premiers.
            4 => ['brand' => 'andros', 'precision' => 'fraise', 'content' => self::GOURDE],
            5 => ['brand' => 'p tit deli', 'precision' => 'abricot', 'content' => 'mass:600:4'],
            6 => ['brand' => 'p tit deli', 'precision' => 'poire', 'content' => null],
        ]);
        self::assertSame([[1, 2, 3]], $groups);
    }

    public function testNeverTwoArticlesOfTheSamePrecisionNorAnArticleWithoutBrandOrPrecision(): void
    {
        // Meme precision: c'est peut-etre un doublon, pas une declinaison. Sans marque: jamais.
        self::assertSame([], CourseVariants::group([
            1 => ['brand' => 'lenor', 'precision' => 'jasmin et rose', 'content' => 'volume:1491:'],
            2 => ['brand' => 'lenor', 'precision' => 'jasmin et rose', 'content' => 'volume:1491:'],
            3 => ['brand' => '', 'precision' => 'ambre et orchidee', 'content' => 'volume:1491:'],
            4 => ['brand' => '', 'precision' => 'jasmin et rose', 'content' => 'volume:1491:'],
            5 => ['brand' => 'lenor', 'precision' => '', 'content' => 'volume:1491:'],
        ]));
        // Un doublon (2) d'une declinaison (1) ne rejoint pas le groupe: il n'y a jamais deux fois la meme precision.
        self::assertSame([[1, 3]], CourseVariants::group([
            1 => ['brand' => 'lenor', 'precision' => 'jasmin et rose', 'content' => 'volume:1491:'],
            2 => ['brand' => 'lenor', 'precision' => 'jasmin et rose', 'content' => 'volume:1491:'],
            3 => ['brand' => 'lenor', 'precision' => 'ambre et orchidee', 'content' => 'volume:1491:'],
        ]));
    }

    public function testAPairAnsweredAsVariantsIsGroupedEvenWhenAContentIsMissing(): void
    {
        $articles = [
            1 => ['brand' => 'babylove', 'precision' => 'taille m', 'content' => 'count::9'],
            2 => ['brand' => 'babylove', 'precision' => 'taille l', 'content' => null],
            3 => ['brand' => 'babylove', 'precision' => '', 'content' => null],
            4 => ['brand' => '', 'precision' => 'taille xl', 'content' => 'count::9'],
            5 => ['brand' => 'babylove', 'precision' => 'taille m', 'content' => null],
        ];
        self::assertSame([], CourseVariants::group($articles), 'Sans reponse, un contenu manquant ne fait pas une declinaison.');
        // « Déclinaison différente » sur 1-2 et sur 2-3 (precision absente d'un cote): un seul groupe.
        self::assertSame([[1, 2, 3]], CourseVariants::group($articles, [[2, 1], [3, 2]]));
        // Jamais sans marque (4), jamais la meme precision (5 et 1), jamais un article d'un autre type (99).
        self::assertSame([], CourseVariants::group($articles, [[1, 4], [5, 1], [1, 99], [1, 1]]));
        // Une reponse qui mettrait deux « taille m » dans le meme groupe est laissee de cote.
        self::assertSame([[1, 2]], CourseVariants::group($articles, [[1, 2], [2, 5]]));
    }

    public function testSeveralGroupsInOneTypeStayApart(): void
    {
        self::assertSame([[1, 3], [2, 4]], CourseVariants::group([
            1 => ['brand' => 'milka', 'precision' => 'au lait', 'content' => 'mass:100:'],
            2 => ['brand' => 'lindt', 'precision' => 'noir 70', 'content' => 'mass:100:'],
            3 => ['brand' => 'milka', 'precision' => 'noisettes', 'content' => 'mass:100:'],
            4 => ['brand' => 'lindt', 'precision' => 'noir 85', 'content' => 'mass:100:'],
        ]));
    }
}
