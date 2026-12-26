<?php

namespace App\Tests\Unit\Course;

use App\Entity\CourseProduct;
use App\Entity\CourseReceiptLine;
use App\Service\Course\CourseReceiptParser;
use PHPUnit\Framework\TestCase;

final class CourseReceiptParserTest extends TestCase
{
    public function testParsesDateStoreTotalAndSimplePriceLines(): void
    {
        $text = <<<TXT
        Carrefour Melun
        12/03/2026
        PAIN DE MIE 2,35
        LAIT DEMI ECREME 1,15
        TOTAL 3,50
        CARTE BANCAIRE 3,50
        MERCI DE VOTRE VISITE
        TXT;

        $parser = new CourseReceiptParser();
        $result = $parser->parse($text);

        self::assertSame('Carrefour Melun', $result->storeNameGuess);
        self::assertSame('2026-03-12', $result->date?->format('Y-m-d'));
        self::assertSame(3.50, $result->total);
        self::assertCount(2, $result->lines);
        self::assertSame('PAIN DE MIE', $result->lines[0]->rawLabel);
        self::assertSame(2.35, $result->lines[0]->lineTotal);
        self::assertSame(1.0, $result->lines[0]->quantity);
        self::assertSame(CourseProduct::UNIT_PIECE, $result->lines[0]->unit);
        self::assertSame(CourseReceiptLine::CONFIDENCE_LOW, $result->lines[0]->confidence);
    }

    public function testParsesWeightedLineWithConsistentTotalAsHighConfidence(): void
    {
        $parser = new CourseReceiptParser();
        $result = $parser->parse("TOMATES GRAPPE 0,450 KG X 2,99 EUR/KG 1,35\nTOTAL 1,35");

        self::assertCount(1, $result->lines);
        $line = $result->lines[0];
        self::assertSame('TOMATES GRAPPE', $line->rawLabel);
        self::assertSame(0.450, $line->quantity);
        self::assertSame(CourseProduct::UNIT_KG, $line->unit);
        self::assertSame(2.99, $line->unitPrice);
        self::assertSame(1.35, $line->lineTotal);
        self::assertSame(CourseReceiptLine::CONFIDENCE_HIGH, $line->confidence);
    }

    public function testParsesQuantityLineWithMismatchedTotalAsMediumConfidence(): void
    {
        $parser = new CourseReceiptParser();
        $result = $parser->parse('YAOURTS NATURE 2 X 0,89 1,68');

        self::assertCount(1, $result->lines);
        $line = $result->lines[0];
        self::assertSame(2.0, $line->quantity);
        self::assertSame(0.89, $line->unitPrice);
        self::assertSame(1.68, $line->lineTotal);
        self::assertSame(CourseReceiptLine::CONFIDENCE_MEDIUM, $line->confidence);
    }

    public function testExcludesTotalTvaAndPaymentLinesFromProductDetection(): void
    {
        $parser = new CourseReceiptParser();
        $result = $parser->parse("SOUS-TOTAL 12,00\nTVA 2,40\nESPECES 12,00\nRENDU 0,00\nSIRET 123456789");

        self::assertSame([], $result->lines);
    }

    /**
     * Un mot du pied de ticket peut aussi se trouver dans le nom d'un article: « total » dans « COLGATE TOTAL »,
     * « ouvert » dans « COUVERTS », « caisse » dans « CAISSETTE », « merci » la marque, « promo » sur un article vendu
     * en promotion.
     *
     * Aucun ne doit couper la lecture ni perdre l'article.
     */
    public function testAWordOfTheFooterInsideAnItemNameNeitherCutsTheBasketNorLosesTheItem(): void
    {
        $parser = new CourseReceiptParser();
        foreach ([
            'MERCI FINEST SELECTION 4,99' => 'MERCI FINEST SELECTION',
            'COUVERTS JETABLES X24 2,50' => 'COUVERTS JETABLES X24',
            'DECOUVERTE PUZZLE 6,00' => 'DECOUVERTE PUZZLE',
            'CAISSETTE FRAISES 2,10' => 'CAISSETTE FRAISES',
            'COLGATE TOTAL 75ML 3,50' => 'COLGATE TOTAL 75ML',
            'NESCAFE PROMO 3,00' => 'NESCAFE PROMO',
        ] as $line => $label) {
            $result = $parser->parse("SUPERMARCHE TEST\nLAIT 1L 1,20\n" . $line . "\nPAIN 1,00\nTOTAL TTC 99,00\nCB 99,00");
            self::assertSame(['LAIT 1L', $label, 'PAIN'], array_map(static fn ($parsed): string => $parsed->rawLabel, $result->lines), $line);
            self::assertGreaterThan(0.0, $result->lines[1]->lineTotal, $line);
            self::assertSame(99.0, $result->total, $line);
        }

        // Sans « TOTAL TTC »: le total est la ligne de total, pas l'article qui porte le mot.
        $result = $parser->parse("SUPERMARCHE TEST\nLAIT 1L 1,20\nCOLGATE TOTAL 75ML 3,50\nPAIN 1,00\nTOTAL 5,70\nCB 5,70");
        self::assertSame([5.7, 3, true], [$result->total, count($result->lines), $result->balanced()]);

        // Les vraies mentions restent ecartees, et les vraies fins de panier coupent toujours.
        $result = $parser->parse("SUPERMARCHE TEST\nOuverture du lundi au samedi 8.30 20.00\nCaisse 3 12.05\nMerci de votre visite 1,00\nLAIT 1L 1,20\nPromo fidélité 0,20\nMONTANT TOTAL 1,00\nPAIN 1,00");
        self::assertSame(['LAIT 1L'], array_map(static fn ($parsed): string => $parsed->rawLabel, $result->lines));
        self::assertSame([0.2, 1.0], [$result->lines[0]->discount, $result->total]);
    }

    public function testReturnsNoDataForEmptyText(): void
    {
        $parser = new CourseReceiptParser();
        $result = $parser->parse('');

        self::assertNull($result->date);
        self::assertNull($result->total);
        self::assertSame([], $result->lines);
    }

    /**
     * Reproduit le format reel d'un ticket Systeme U (OmniPOS): libelle+prix+code TVA sur une ligne, confirmation "N x
     * prix" sur la ligne suivante.
     *
     * Le "11"/"13" en fin de ligne libelle est un code de taux de TVA, pas une quantite: il ne doit pas polluer le
     * libelle ni etre pris pour un prix.
     */
    public function testParsesTwoLineLabelPriceWithTrailingVatCodeAndQuantityConfirmation(): void
    {
        $parser = new CourseReceiptParser();
        $result = $parser->parse("GELATINE VAHINE ST 9 FEUILLES 1,36 € 11\n1 x 1,36 EUR");

        self::assertCount(1, $result->lines);
        $line = $result->lines[0];
        self::assertSame('GELATINE VAHINE ST 9 FEUILLES', $line->rawLabel);
        self::assertSame(1.0, $line->quantity);
        self::assertSame(1.36, $line->unitPrice);
        self::assertSame(1.36, $line->lineTotal);
        self::assertSame(CourseReceiptLine::CONFIDENCE_HIGH, $line->confidence);
    }

    /**
     * Reproduit le format "pesee manuelle" sur 3 lignes de ce meme ticket: libelle+prix+code TVA, marqueur "Pesee
     * manuelle", puis le detail poids x prix/kg.
     */
    public function testParsesThreeLineWeighedItemAcrossLabelMarkerAndWeightDetail(): void
    {
        $parser = new CourseReceiptParser();
        $result = $parser->parse("TRAVERS DE PORC TEX MEX 7,72 € 11\nPesée manuelle\n0,596 kg x 12,95 €/kg");

        self::assertCount(1, $result->lines);
        $line = $result->lines[0];
        self::assertSame('TRAVERS DE PORC TEX MEX', $line->rawLabel);
        self::assertSame(0.596, $line->quantity);
        self::assertSame(CourseProduct::UNIT_KG, $line->unit);
        self::assertSame(12.95, $line->unitPrice);
        self::assertSame(7.72, $line->lineTotal);
        self::assertSame(CourseReceiptLine::CONFIDENCE_HIGH, $line->confidence);
    }

    /**
     * Le pied de ticket (detail TVA, carte de fidelite, solde carte U...) ne doit jamais produire de fausses lignes
     * produit: la detection s'arrete au premier marqueur de fin de panier.
     */
    public function testStopsProductDetectionAtTheFirstEndOfBasketMarker(): void
    {
        $parser = new CourseReceiptParser();
        $result = $parser->parse(implode("\n", [
            'PRINCE LAIT&CHOCOLAT LU PQ300G 1,56 € 11',
            '1 x 1,56 EUR',
            "Nombre de lignes d'article 11",
            '-----------',
            'TOTAL [11] Articles 55,29 €',
            'SOUS-TOTAL 51,39 €',
            'TOTAL TVA 3,90 €',
            'Dont articles éligibles TR 46,39 €',
            'BONS U (N) 5,00 €',
            'CB 50,29 €',
            '11 5,50 2,42 € 43,97 € 46,39 €',
            'VOTRE SOLDE € CARTE U PRECEDENT : 9,85 €',
        ]));

        self::assertCount(1, $result->lines);
        self::assertSame('PRINCE LAIT&CHOCOLAT LU PQ300G', $result->lines[0]->rawLabel);
        self::assertSame(55.29, $result->total);
    }

    /**
     * La date d'achat reelle (horodatage en pied de ticket, avec heure) doit primer sur une plage de
     * dates promotionnelle sans heure qui apparait plus tot dans le texte.
     */
    public function testPrefersTheTimestampedTransactionDateOverAPromotionalDateRange(): void
    {
        $parser = new CourseReceiptParser();
        $result = $parser->parse(implode("\n", [
            'Du 06-07-2026 au 02-08-2026',
            'Beneficiez de 20% en Euros Carte U',
            'Date Heure Magasin Tpv Util Tick',
            '27/07/26 17:58:43 68536 011 104 39139',
        ]));

        self::assertSame('2026-07-27', $result->date?->format('Y-m-d'));
    }

    /**
     * @dataProvider vatCodes
     */
    public function testReadsTheItemWhateverVatCodeFollowsItsPrice(string $code): void
    {
        $parser = new CourseReceiptParser();
        $result = $parser->parse("EPICERIE EXEMPLE\nPAIN 1,07$code\nYAOURT 2 X 0,89 1,78$code\nTOMATES 0,450 KG X 2,99 1,35$code\nFROMAGE 3,00$code\nFIDELE PRIX -0,50$code\nREMISE 0,20$code\nTELEVISEUR 1 299,00$code\nTOTAL 1305,50");

        self::assertSame('EPICERIE EXEMPLE', $result->storeNameGuess);
        self::assertSame(
            [['PAIN', 1.0, 1.07, 0.0], ['YAOURT', 2.0, 1.78, 0.0], ['TOMATES', 0.45, 1.35, 0.0], ['FROMAGE', 1.0, 3.0, 0.7], ['TELEVISEUR', 1.0, 1299.0, 0.0]],
            array_map(static fn ($line): array => [$line->rawLabel, $line->quantity, $line->lineTotal, $line->discount], $result->lines),
        );
    }

    /** @return iterable<string, array{string}> */
    public static function vatCodes(): iterable
    {
        foreach (['', ' €', ' EUR', ' 1', ' 11', ' A', ' € A', ' EUR B', 'B', '€B', ' AT', ' BT', ' À', ' (A)', ' (1)', ' € (A)', ' T1', ' 20%', ' 5,5%', ' 20 %', ' (20%)', ' *', ' A*'] as $code) {
            yield 'apres le prix: «' . $code . ' »' => [$code];
        }
    }

    /**
     * @dataProvider measures
     */
    public function testAMeasureIsNotAVatCode(string $line): void
    {
        self::assertSame([], (new CourseReceiptParser())->parse("EPICERIE EXEMPLE\n$line\nTOTAL 1,00")->lines);
    }

    /** @return iterable<string, array{string}> */
    public static function measures(): iterable
    {
        foreach (['LESSIVE 1,50 KG', 'JUS 0,75 CL', 'AMPOULE 4,50 W', 'PILES 1,50 V', 'LUNDI 8.30 H', 'CORDE 2,50 M', 'BISCUITS 1,25 X2', 'YAOURT 3,20 % MG'] as $line) {
            yield $line => [$line];
        }
    }

    public function testAnItemWithAVatCodeIsNotTheStoreName(): void
    {
        self::assertSame('EPICERIE EXEMPLE', (new CourseReceiptParser())->parse("PAIN 1,07 A\nEPICERIE EXEMPLE\nTOTAL 1,07")->storeNameGuess);
    }
}
