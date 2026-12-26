<?php

namespace App\Tests\Unit\Course;

use App\Entity\CourseProduct;
use App\Entity\CourseReceiptLine;
use App\Model\CourseParsedLine;
use App\Model\CourseParsedReceipt;
use App\Service\Course\CourseReceiptParser;
use App\Service\Course\CourseShelfPrices;
use App\Service\Course\CourseStructuredRowReader;
use App\Service\Course\PdfTextExtractor;
use App\Service\Course\Reader\ConfigurableReader;
use PHPUnit\Framework\TestCase;

/**
 * Les lecteurs de tickets gardent les chiffres imprimes. Une ligne dont la quantite et le prix ne donnent pas le montant, ou
 * dont un chiffre est calcule, est marquee a verifier; un second ticket du meme fichier n'est jamais passe sous silence.
 *
 * Tickets inventes.
 */
final class CoursePrintedFiguresTest extends TestCase
{
    private const HIGH = CourseReceiptLine::CONFIDENCE_HIGH;
    private const MEDIUM = CourseReceiptLine::CONFIDENCE_MEDIUM;
    private const LOW = CourseReceiptLine::CONFIDENCE_LOW;

    private const AUCHAN = "Auchan\nHôte(sse) : Lea\n%s\nTotal 9,99\nReçu CARTE BANCAIRE 9,99\nLe 05/09/2026 12:10\nwaaoh";
    private const LIDL = "Lidl\nFR-99000 EXEMPLEVILLE\nArticle P.U.EUR Qté EUR\n%s\nA payer %s\nCarte %2\$s\n4195 127750/01/33/02 %s 19:08:13\nlidl.fr";

    /** @return iterable<string, array{string, float, float, float, float, string}> texte, quantite, prix a l'unite, montant, remise, confiance */
    public static function lines(): iterable
    {
        $block = sprintf(self::AUCHAN, "Articles avec Remise\n%s");
        yield 'Auchan, quantite fausse' => [sprintf(self::AUCHAN, '*PAIN EXEMPLE.. 3*1,56 3,10'), 3.0, 1.56, 3.1, 0.0, self::MEDIUM];
        yield 'Auchan, deux centimes d\'ecart' => [sprintf(self::AUCHAN, '*PAIN EXEMPLE.. 2*1,56 3,10'), 2.0, 1.56, 3.1, 0.0, self::MEDIUM];
        yield 'Auchan, juste' => [sprintf(self::AUCHAN, '*PAIN EXEMPLE.. 2*1,55 3,10'), 2.0, 1.55, 3.1, 0.0, self::HIGH];
        yield 'Auchan, remise imprimee egale a l\'ecart' => [sprintf($block, "PAIN EXEMPLE.. 1*1,79 1,25\nBONBONS.. -0,54\nTOTAL REMISES -0,54"), 1.0, 1.79, 1.79, 0.54, self::HIGH];
        yield 'Auchan, seul le total des remises est lu' => [sprintf($block, "PAIN EXEMPLE.. 1*1,90 1,33\nTOTAL REMISES -0,57"), 1.0, 1.9, 1.9, 0.57, self::HIGH];
        yield 'Auchan, remise contradictoire' => [sprintf($block, "PAIN EXEMPLE.. 1*1,79 1,75\nBONBONS.. -0,54\nTOTAL REMISES -0,54"), 1.0, 1.79, 2.29, 0.54, self::MEDIUM];
        yield 'Auchan, remise sans ecart' => [sprintf($block, "PAIN EXEMPLE.. 1*1,79 1,79\nBONBONS.. -0,54"), 1.0, 1.79, 2.33, 0.54, self::MEDIUM];
        yield 'Auchan, ecart sans remise imprimee' => [sprintf($block, 'PAIN EXEMPLE.. 1*1,79 1,25'), 1.0, 1.79, 1.25, 0.0, self::MEDIUM];
        yield 'Auchan, total des remises different' => [sprintf($block, "PAIN EXEMPLE.. 1*1,90 1,33\nTOTAL REMISES -0,60"), 1.0, 1.9, 1.33, 0.0, self::MEDIUM];
        yield 'Lidl, poids qui ne donne pas le montant' => [sprintf(self::LIDL, "PAIN EXEMPLE 1,68 A\n0,545 kg x 1,99 EUR/kg", '1,68', '05.09.26'), 0.545, 1.99, 1.68, 0.0, self::LOW];
        yield 'Norma, detail qui ne donne pas le montant' => ["NORMA\nwww.norma.fr\nLu - Sa 8h\n3 Qte * 1,20 EUR\nPAIN EXEMPLE 2,40 1\nS/Total EURO 2,40", 3.0, 1.2, 2.4, 0.0, self::LOW];
        yield 'Super U, detail qui ne donne pas le montant' => ["SUPER U\nPAIN EXEMPLE 2,40 € 11\n3 x 1,20 EUR\nTOTAL [1] Articles 2,40", 3.0, 1.2, 2.4, 0.0, self::LOW];
        yield 'Super U, montant pese illisible' => ["SUPER U\nPAIN EXEMPLE\nPesée manuelle\n0,500 kg x 4,00 €/kg\nTOTAL [1] Articles 2,00", 0.5, 4.0, 2.0, 0.0, self::MEDIUM];
        yield 'autre magasin, montant pese absent' => ["EPICERIE TEST\nPAIN EXEMPLE 0,500 KG X 4,00 EUR/KG\nTOTAL 2,00", 0.5, 4.0, 2.0, 0.0, self::MEDIUM];
        yield 'autre magasin, montant absent' => ["EPICERIE TEST\nPAIN EXEMPLE 2X0,89\nTOTAL 1,78", 2.0, 0.89, 1.78, 0.0, self::MEDIUM];
        yield 'une piece, un centime d\'ecart' => [sprintf(self::LIDL, 'PAIN EXEMPLE 1,87 1 1,88 A', '1,88', '05.09.26'), 1.0, 1.87, 1.88, 0.0, self::MEDIUM];
        yield 'deux pieces, un centime d\'ecart' => [sprintf(self::LIDL, 'PAIN EXEMPLE 1,87 2 3,75 A', '3,75', '05.09.26'), 2.0, 1.87, 3.75, 0.0, self::HIGH];
        yield 'autre magasin, montant imprime' => ["EPICERIE TEST\nPAIN EXEMPLE 2 X 0,89 1,78\nTOTAL 1,78", 2.0, 0.89, 1.78, 0.0, self::HIGH];
    }

    /** @dataProvider lines */
    public function testPrintedFiguresAreKeptAndALineThatDoesNotMultiplyIsUnsure(string $text, float $quantity, float $price, float $total, float $discount, string $confidence): void
    {
        $line = (new CourseReceiptParser())->parse($text)->lines[0];
        self::assertSame([$quantity, $price, $total, $discount, $confidence], [$line->quantity, $line->unitPrice, $line->lineTotal, $line->discount, $line->confidence]);
    }

    public function testAContentRoundedToZeroIsRefused(): void
    {
        self::assertNull(CourseShelfPrices::content(['contentCount' => '', 'contentEach' => '0,0004', 'contentUnit' => 'g']));
        self::assertNull(CourseShelfPrices::content(['contentCount' => '0,0004', 'contentEach' => '500', 'contentUnit' => 'g']));
        self::assertNull(CourseShelfPrices::content(['contentCount' => '0,01', 'contentEach' => '0,01', 'contentUnit' => 'g']));
        self::assertSame(['quantity' => 0.001, 'unit' => 'g', 'count' => 1.0], CourseShelfPrices::content(['contentCount' => '', 'contentEach' => '0,001', 'contentUnit' => 'g']));
    }

    /** Colonnes: prix hors taxes, remise, quantite, montant hors taxes, taux de TVA, montant paye. */
    public function testTheFiguresOfADriveInvoiceAreCompared(): void
    {
        $sure = static fn (string $figures): string => (new CourseReceiptParser())->parse("Votre facture : Id Waaoh :\nDate de commande :\n11/09/2026\n3596710467907 PAIN EXEMPLE\n" . $figures . "\nTotal à payer (€) 9,99")->lines[0]->confidence;
        foreach (['2,67 1 2,67 5,50 2,82', '9,51 2,85 2 13,31 5,50 14,04', '7,91 2,38 2 11,07 20,00 13,28', '0,88 2 1,76 5,50 1,86'] as $figures) {
            self::assertSame(self::HIGH, $sure($figures), $figures);
        }
        foreach (['2,67 2 2,67 5,50 2,82', '2,87 1 2,67 5,50 2,82', '9,51 2,85 3 13,31 5,50 14,04', '9,51 1,85 2 13,31 5,50 14,04', '2,67 1 2,67 5,50 3,82', '2,68 1 2,67 5,50 2,82'] as $figures) {
            self::assertSame(self::MEDIUM, $sure($figures), $figures);
        }
    }

    /** @return iterable<string, array{string, float, float, float, string}> texte, quantite, prix a l'unite, montant, confiance */
    public static function deposits(): iterable
    {
        $kaufland = "Kaufland\n77694 Kehl\nPreis EUR\n%s\nSumme 9,99\nSteuer";
        $other = "EDEKA MUSTER\n%s\nTOTAL 9,99";
        yield 'Kaufland, faux' => [sprintf($kaufland, 'PFAND 14 * 0,25 2,75 B'), 14.0, 0.25, 2.75, self::MEDIUM];
        yield 'Kaufland, juste' => [sprintf($kaufland, 'PFAND 11 * 0,25 2,75 B'), 11.0, 0.25, 2.75, self::HIGH];
        yield 'Kaufland, rendue' => [sprintf($kaufland, 'LEERGUT 4 * 0,25 -1,00 B'), 4.0, -0.25, -1.0, self::HIGH];
        yield 'dm, faux' => ["dm-drogerie markt\nBELEG 1\n3x 0,25 PFAND 0,50 1\nSUMME EUR 0,50", 3.0, 0.25, 0.5, self::MEDIUM];
        yield 'dans le libelle, faux' => [sprintf($other, '6 x 0,25 PFAND 1,75'), 6.0, 0.25, 1.75, self::MEDIUM];
        yield 'dans le libelle, juste' => [sprintf($other, '6 x 0,25 PFAND 1,50'), 6.0, 0.25, 1.5, self::HIGH];
        yield 'dans le libelle, sans montant' => [sprintf($other, '6 x 0,25 PFAND'), 6.0, 0.25, 1.5, self::MEDIUM];
    }

    /** @dataProvider deposits */
    public function testThePrintedUnitPriceOfADepositIsKeptAndCompared(string $text, float $quantity, float $price, float $total, string $confidence): void
    {
        $line = (new CourseReceiptParser())->parse($text)->lines[0];
        self::assertSame([CourseReceiptLine::KIND_DEPOSIT, $quantity, $price, $total, $confidence], [$line->kind, $line->quantity, $line->unitPrice, $line->lineTotal, $line->confidence]);
    }

    public function testAComputedUnitPriceIsUnsureInADescribedFormatAndInATable(): void
    {
        $format = new ConfigurableReader('F1', 'Bazar', 'BAZAR EXEMPLE', 'FR', ['start' => 'ARTICLES', 'end' => 'TOTAL', 'totalWord' => 'TOTAL', 'label' => 'same', 'after' => ['qty', 'total']]);
        $lines = (new CourseReceiptParser())->parse("BAZAR EXEMPLE\nARTICLES\nPAIN 3 6,00\nLAIT 1 2,00\nTOTAL 8,00", [$format])->lines;
        self::assertSame([[3.0, 2.0, self::MEDIUM], [1.0, 2.0, self::HIGH]], array_map(static fn (CourseParsedLine $line): array => [$line->quantity, $line->unitPrice, $line->confidence], $lines));

        $rows = [['A' => 'Pain', 'Q' => '3', 'P' => '2,00', 'T' => '6,00'], ['A' => 'Lait', 'Q' => '2', 'P' => '2,00', 'T' => '6,00'], ['A' => 'Sel', 'Q' => '3', 'P' => '', 'T' => '6,00'], ['A' => 'Riz', 'Q' => '1', 'P' => '', 'T' => '6,00']];
        $lines = (new CourseStructuredRowReader())->mapRows($rows, ['label' => 'A', 'quantity' => 'Q', 'unitPrice' => 'P', 'total' => 'T']);
        self::assertSame([self::HIGH, self::MEDIUM, self::MEDIUM, self::HIGH], array_map(static fn (CourseParsedLine $line): string => $line->confidence, $lines));
        self::assertSame(CourseProduct::UNIT_PIECE, $lines[0]->unit);
    }

    /** @param list<string> $pages */
    private static function pages(array $pages): string
    {
        return implode("\n" . PdfTextExtractor::PAGE_BREAK . "\n", $pages);
    }

    private static function lidl(string $line, string $amount, string $date = '05.09.26'): string
    {
        return sprintf(self::LIDL, $line . ' ' . $amount . ' 1 ' . $amount . ' A', $amount, $date);
    }

    /** @param CourseParsedReceipt[] $receipts @return list<array{?float, int, bool}> total, nombre de lignes, remarque sur une page */
    private static function seen(array $receipts): array
    {
        return array_values(array_map(static fn (CourseParsedReceipt $one): array => [$one->total, count($one->lines), array_filter($one->warnings, CourseReceiptParser::isPageNote(...)) !== []], $receipts));
    }

    public function testAReceiptOnAnotherPageIsItsOwnReceiptOrLeavesANote(): void
    {
        $parser = new CourseReceiptParser();
        $first = self::lidl('PAIN EXEMPLE', '2,00');
        $second = self::lidl('LAIT EXEMPLE', '3,10', '06.09.26');
        self::assertSame([[2.0, 1, false], [3.1, 1, false]], self::seen($parser->parseAll(self::pages([$first, $second]))));
        // Une page sans ticket suit celui d'avant.
        self::assertSame([[2.0, 1, false], [3.1, 1, false]], self::seen($parser->parseAll(self::pages([$first, 'Merci de votre visite', $second, 'Conditions de retour']))));
        // Le second ne tombe pas juste, n'a pas de total ou pas de ligne: une remarque le dit.
        self::assertSame([[4.1, 1, true]], self::seen($parser->parseAll(self::pages([$first, str_replace('A payer 3,10', 'A payer 4,10', $second)]))));
        self::assertSame([[3.1, 1, true]], self::seen($parser->parseAll(self::pages([$first, "Lidl\nlidl.fr\nA payer 3,10\nCarte 3,10"]))));
        // La meme page deux fois ne fait pas deux tickets.
        self::assertSame([[2.0, 1, true]], self::seen($parser->parseAll(self::pages([$first, $first]))));
    }

    public function testAReceiptThatRunsOverTwoPagesStaysOneReceipt(): void
    {
        $long = sprintf(self::LIDL, "PAIN EXEMPLE 2,00 1 2,00 A\nRIZ EXEMPLE 1,50 2 3,00 A\nLAIT EXEMPLE 3,10 1 3,10 A", '8,10', '05.09.26');
        foreach (["\nRIZ", "\nLAIT", "\nA payer", "\nCarte"] as $cut) {
            $at = (int) strpos($long, $cut);
            self::assertSame([[8.1, 3, false]], self::seen((new CourseReceiptParser())->parseAll(self::pages([substr($long, 0, $at), substr($long, $at + 1)]))), $cut);
        }
    }

    public function testASecondReceiptInTheSameTextLeavesANote(): void
    {
        $parser = new CourseReceiptParser();
        $first = self::lidl('PAIN EXEMPLE', '2,00');
        self::assertSame([[3.1, 1, true]], self::seen($parser->parseAll($first . "\n" . self::lidl('LAIT EXEMPLE', '3,10', '06.09.26'))));
        self::assertSame([[2.0, 1, false]], self::seen($parser->parseAll($first)));
        // Un ticket de carte a la suite reprend le meme montant.
        self::assertSame([[2.0, 1, false]], self::seen($parser->parseAll($first . "\nCARTE BANCAIRE\nle 05/09/26 a 19:08\nACHAT 2,00\nTOTAL 2,00")));
    }
}
