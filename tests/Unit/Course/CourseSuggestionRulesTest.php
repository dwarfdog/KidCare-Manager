<?php

namespace App\Tests\Unit\Course;

use App\Entity\CourseProduct;
use App\Service\Course\CourseSuggestionRules;
use PHPUnit\Framework\TestCase;

/**
 * Les regles des « Rapprochements proposés »: ce qui retire une paire d'office (et l'empeche d'etre proposee), et ce
 * que valent les contenus des deux fiches l'un par rapport a l'autre.
 */
final class CourseSuggestionRulesTest extends TestCase
{
    public function testTwoGivenAndDifferentPrecisionsOrBrandsAreNeverAPair(): void
    {
        // Deux gouts, deux parfums, deux tailles.
        self::assertSame(CourseSuggestionRules::WITHDRAW_PRECISION, CourseSuggestionRules::withdrawal(['brand' => 'P\'tit Déli', 'precision' => 'framboise-cassis'], ['brand' => 'P\'tit Déli', 'precision' => 'fraise']));
        self::assertSame(CourseSuggestionRules::WITHDRAW_PRECISION, CourseSuggestionRules::withdrawal(['brand' => 'Lenor', 'precision' => 'jasmin et rose'], ['brand' => 'Lenor', 'precision' => 'ambre et orchidée']));
        self::assertSame(CourseSuggestionRules::WITHDRAW_PRECISION, CourseSuggestionRules::withdrawal(['brand' => 'babylove', 'precision' => 'taille m'], ['brand' => 'babylove', 'precision' => 'taille l']));
        self::assertSame(CourseSuggestionRules::WITHDRAW_BRAND, CourseSuggestionRules::withdrawal(['brand' => 'Milka', 'precision' => 'au lait'], ['brand' => 'Lindt', 'precision' => 'au lait']));
        // Une majuscule, un accent ou un espace en plus ne font pas deux precisions ni deux marques.
        self::assertNull(CourseSuggestionRules::withdrawal(['brand' => 'P\'TIT DELI', 'precision' => 'Framboise  Cassis'], ['brand' => 'P\'tit Déli', 'precision' => 'framboise-cassis']));
    }

    public function testAMissingPrecisionOrBrandWithdrawsNothing(): void
    {
        self::assertNull(CourseSuggestionRules::withdrawal(['brand' => 'Lenor', 'precision' => 'jasmin et rose'], ['brand' => 'Lenor', 'precision' => null]));
        self::assertNull(CourseSuggestionRules::withdrawal(['brand' => null, 'precision' => ''], ['brand' => 'Lenor', 'precision' => 'jasmin et rose']));
        self::assertNull(CourseSuggestionRules::withdrawal([], []));
    }

    public function testAnArchivedArticleWithdrawsThePairAndASharedBarcodeKeepsIt(): void
    {
        self::assertSame(CourseSuggestionRules::WITHDRAW_ARCHIVED, CourseSuggestionRules::withdrawal(['brand' => 'Milka', 'archived' => true], ['brand' => 'Milka']));
        // Meme code-barres (avec ou sans zeros devant): la paire reste proposee, quelles que soient les precisions.
        self::assertNull(CourseSuggestionRules::withdrawal(['brand' => 'Milka', 'precision' => 'au lait', 'barcode' => '07622210449283'], ['brand' => 'Milka', 'precision' => 'riz croustillant', 'barcode' => '7622210449283']));
        self::assertSame(CourseSuggestionRules::WITHDRAW_PRECISION, CourseSuggestionRules::withdrawal(['precision' => 'au lait', 'barcode' => '111'], ['precision' => 'riz croustillant', 'barcode' => '222']));
        // ... sauf si une des deux fiches est archivee.
        self::assertSame(CourseSuggestionRules::WITHDRAW_ARCHIVED, CourseSuggestionRules::withdrawal(['barcode' => '111', 'archived' => true], ['barcode' => '111']));
    }

    public function testContentsAreComparedWithoutEverMixingWeightVolumeAndPieces(): void
    {
        $content = static fn (?float $count, ?float $each, ?string $unit): array => CourseSuggestionRules::content(
            (new CourseProduct())->setUnitCount($count)->setPackageQuantity($each !== null ? $each * ($count ?? 1) : null)->setContentUnit($each !== null ? $unit : null)
        );
        $state = static fn (array $a, array $b): string => CourseSuggestionRules::contents($a, $b);

        // « 2 × 100 g » et « 100 pièces » ne se comparent pas.
        self::assertSame(CourseSuggestionRules::CONTENT_INCOHERENT, $state($content(2, 100, 'g'), $content(100, null, null)));
        self::assertSame(CourseSuggestionRules::CONTENT_INCOHERENT, $state($content(null, 500, 'g'), $content(null, 500, 'ml')));
        // Deux formats: 100 g et 2 × 100 g; 9 et 18 culottes; 6 × 1,5 l et 9 × 1 l (meme total, autre paquet).
        self::assertSame(CourseSuggestionRules::CONTENT_DIFFERENT, $state($content(null, 100, 'g'), $content(2, 100, 'g')));
        self::assertSame(CourseSuggestionRules::CONTENT_DIFFERENT, $state($content(9, null, null), $content(18, null, null)));
        self::assertSame(CourseSuggestionRules::CONTENT_DIFFERENT, $state($content(6, 1.5, 'l'), $content(9, 1, 'l')));
        // Le meme contenu, ecrit dans une autre unite ou sans le nombre d'unites.
        self::assertSame(CourseSuggestionRules::CONTENT_SAME, $state($content(null, 1.491, 'l'), $content(null, 1491, 'ml')));
        self::assertSame(CourseSuggestionRules::CONTENT_SAME, $state($content(2, 100, 'g'), $content(null, 200, 'g')));
        self::assertSame(CourseSuggestionRules::CONTENT_SAME, $state($content(9, null, null), $content(9, null, null)));
        // Un seul cote connu, ou aucun.
        self::assertSame(CourseSuggestionRules::CONTENT_MISSING, $state($content(null, 150, 'g'), $content(null, null, null)));
        self::assertSame(CourseSuggestionRules::CONTENT_UNKNOWN, $state($content(null, null, null), $content(null, null, null)));

        // La cle « meme contenu de paquet » des declinaisons: le nombre d'unites en fait partie.
        self::assertSame(CourseSuggestionRules::contentKey($content(null, 0.15, 'kg')), CourseSuggestionRules::contentKey($content(null, 150, 'g')));
        self::assertNotSame(CourseSuggestionRules::contentKey($content(2, 100, 'g')), CourseSuggestionRules::contentKey($content(null, 200, 'g')));
        self::assertNull(CourseSuggestionRules::contentKey($content(null, null, null)));
    }
}
