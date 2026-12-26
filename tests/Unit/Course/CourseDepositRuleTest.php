<?php

namespace App\Tests\Unit\Course;

use App\Entity\CourseReceiptLine;
use App\Model\CourseParsedLine;
use App\Service\Course\CourseDepositRule;
use App\Service\Course\CourseReceiptParser;
use PHPUnit\Framework\TestCase;

/**
 * La regle unique des consignes: ce qu'elle reconnait, et ce qu'en font les lecteurs de tickets.
 *
 * Tickets inventes.
 */
final class CourseDepositRuleTest extends TestCase
{
    /**
     * Debut et fin d'un ticket de chaque enseigne; %s: les lignes de la consigne; et le code de taxe en bout de ligne.
     */
    private const RECEIPTS = [
        'kaufland' => ["Kaufland Exempelstadt\n99000 Exempelstadt\nPreis EUR\nCola 1,5L 1,29 B\n%s\nSumme 9,99\nKartenzahlung 9,99\nSteuer", ' B'],
        'lidl' => ["Lidl\nFR-99000 Exempleville\nArticle P.U. EUR Qte EUR\nCola 1,5L 1,29 1 1,29 B\n%s\nA payer 9,99\nCarte 9,99\nTVA\nlidl.fr", ' B'],
        'dm' => ["dm-drogerie markt\n99000 Exempelstadt\nBELEG 1\nCola 1,5L 1,29 1\n%s\nSUMME EUR 9,99\nVISA EUR 9,99", ' 1'],
        'norma' => ["NORMA\nLu - Sa 8h\nCola 1,5L 1,29 1\n%s\nS/Total\nTotal", ' 1'],
        'super_u' => ["SUPER U\nCola 1,5L 1,29\n%s\nTOTAL [2] Articles 9,99", ''],
        'autre' => ["EDEKA MUSTER\nCola 1,5L 1,29\n%s\nTOTAL 9,99", ''],
    ];

    private const FORMS = ['Pfand 0,25' => 0.25, 'Pfandartikel 1,50' => 1.5, 'DPG Pfand 0,25' => 0.25, 'Einwegpfand 0,25' => 0.25, 'Mehrwegpfand 0,08' => 0.08, '6 x 0,25 PFAND 1,50' => 1.5, 'Consigne 0,20' => 0.2];

    /** @return iterable<string, array{string, string, float}> */
    public static function paidForms(): iterable
    {
        foreach (self::RECEIPTS as $reader => $unused) {
            foreach (self::FORMS as $form => $amount) {
                yield $reader . ', ' . $form => [$reader, (string) $form, $amount];
            }
        }
    }

    /** @dataProvider paidForms */
    public function testAPaidDepositIsNeverAnArticleNorPartOfOne(string $reader, string $form, float $amount): void
    {
        [$text, $tax] = self::RECEIPTS[$reader];
        $lines = (new CourseReceiptParser())->parse(sprintf($text, $form . $tax))->lines;

        $products = array_values(array_filter($lines, static fn (CourseParsedLine $line): bool => $line->kind === CourseReceiptLine::KIND_PRODUCT));
        $deposits = array_values(array_filter($lines, static fn (CourseParsedLine $line): bool => $line->kind === CourseReceiptLine::KIND_DEPOSIT));
        self::assertCount(1, $products, 'La consigne n\'est pas un article.');
        self::assertSame([1.29, 0.0], [$products[0]->lineTotal, $products[0]->discount], 'Le prix de l\'article ne change pas.');
        self::assertCount(1, $deposits);
        self::assertEqualsWithDelta($amount, $deposits[0]->lineTotal, 0.001);
    }

    public function testACountedDepositWithoutAmountIsComputed(): void
    {
        [$text, $tax] = self::RECEIPTS['kaufland'];
        $deposit = (new CourseReceiptParser())->parse(sprintf($text, '6 x 0,25 PFAND' . $tax))->lines[1];
        self::assertSame([CourseReceiptLine::KIND_DEPOSIT, 6.0, 0.25, 1.5], [$deposit->kind, $deposit->quantity, $deposit->unitPrice, $deposit->lineTotal]);
    }

    public function testAReturnedDepositDoesNotLowerThePreviousArticle(): void
    {
        [$text, $tax] = self::RECEIPTS['dm'];
        $lines = (new CourseReceiptParser())->parse(sprintf($text, 'Pfand -0,25' . $tax))->lines;
        self::assertSame([1.29, 0.0], [$lines[0]->lineTotal, $lines[0]->discount]);
        self::assertSame([CourseReceiptLine::KIND_DEPOSIT, -0.25], [$lines[1]->kind, $lines[1]->lineTotal]);
    }

    /** @return iterable<string, array{string, bool, bool}> libelle, consigne sans aucun doute, libelle ambigu */
    public static function labels(): iterable
    {
        foreach (['Pfand', 'PFANDARTIKEL', 'DPG-Pfand 0,25', 'Einwegpfand', 'Mehrwegpfand', '6 x 0,25 PFAND', 'Zzgl. Pfand', 'Leergutbon', 'Consigne', 'CONSIGNES', 'Consigne verre', 'Einwegflasche'] as $label) {
            yield $label => [$label, true, false];
        }
        foreach (['COLA PFAND', 'Pfand Cola', 'BIERE CONSIGNEE', 'Pfandfrei Cola'] as $label) {
            yield $label => [$label, false, true];
        }
        foreach (['Cola 1,5L', 'Einwegrasierer', 'EINWEGHANDSCHUHE', 'Pfannkuchen'] as $label) {
            yield $label => [$label, false, false];
        }
    }

    /** @dataProvider labels */
    public function testOnlyALabelThatSaysNothingElseIsCertain(string $label, bool $certain, bool $ambiguous): void
    {
        self::assertSame([$certain, $ambiguous], [CourseDepositRule::matches($label), CourseDepositRule::mentions($label)]);
    }
}
