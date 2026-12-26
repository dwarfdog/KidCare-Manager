<?php

namespace App\Tests\Unit\Course;

use App\Entity\CourseProduct;
use App\Entity\CourseReceiptLine;
use App\Model\CourseParsedLine;
use App\Model\CourseParsedPayment;
use App\Service\Course\CourseChains;
use App\Service\Course\CourseReceiptParser;
use App\Service\Course\Reader\ConfigurableReader;
use PHPUnit\Framework\TestCase;

/**
 * Lecteurs de tickets par enseigne.
 *
 * Les textes sont des extraits ecrits a la forme de vrais tickets (memes colonnes, memes mots, memes defauts de lecture
 * optique), avec des magasins, des articles et des numeros inventes: aucun ticket reel n'est copie ici.
 */
final class CourseReceiptReadersTest extends TestCase
{
    private CourseReceiptParser $parser;

    protected function setUp(): void
    {
        $this->parser = new CourseReceiptParser();
    }

    public function testLidlReadsColumnsDiscountsAndCashNetOfChange(): void
    {
        $receipt = $this->parser->parse(<<<'TXT'
            Ça vaut le coup.
            12 rue de l'Exemple
            FR-99000 EXEMPLEVILLE
            Ticket de vente
            Article P.U.EUR Qté EUR
            Sauté de poulet 5,65 1 5,65 AT
            Réduction Lidl Plus -1,16
            Pur jus de pomme 0,95 6 5,70 AT
            Chocolat Blanc 2,69 1 2,69BT
            Nombre de lignes: 3
            A payer 12,88
            Espèces 15,00
            Rendu -2,12
            Total Promotion 1,16
            TVA Taux MONT.TTC MONT.TVA TOTAL HT
            code-barres .. 0888000000000001010825
            0000 000000/01/31/02 01.08.25 10:54:05
            GKR12.08.09.86 BO223 xxxx 000000
            Garantie legale de conformite 2 ans
            Modalités sur lidl.fr
            TXT);

        self::assertSame('lidl', $receipt->format);
        self::assertSame('Lidl Exempleville', $receipt->storeNameGuess);
        self::assertSame('2025-08-01', $receipt->date?->format('Y-m-d'));
        self::assertSame(12.88, $receipt->total);
        self::assertTrue($receipt->balanced());
        self::assertSame([5.65, 1.16, 4.49], [$receipt->lines[0]->lineTotal, $receipt->lines[0]->discount, $receipt->lines[0]->paid()]);
        self::assertSame([6.0, 0.95, 5.7], [$receipt->lines[1]->quantity, $receipt->lines[1]->unitPrice, $receipt->lines[1]->lineTotal]);
        // 15,00 donnes, 2,12 rendus: 12,88 payes en especes.
        self::assertSame([[CourseParsedPayment::KIND_CASH, 12.88]], $this->payments($receipt->payments));
    }

    public function testAuchanReadsTheDiscountBlockAndAVoucherPayment(): void
    {
        $receipt = $this->parser->parse(<<<'TXT'
            Auchan
            Donnez-nous votre avis !
            AUCHAN
            Téléphone : 01.00.00.00.00
            Le 05 septembre 2026 à 12:57:38
            Caisse : 192 Ticket : 77809
            Hôte(sse) : 0000
            *MIMOLETTE EXTRA VI.. 3,99
            *ST YORRE EAU GAZEU.. 3,60
            10 STYLOS GEL ASST 3,85
            *AUCHAN LARD NAT CS.. 2x1,66 3,32
            Articles avec Remise
            HARIBO BONBONS FRAI.. 1*1,79 1,25
            BONBONS RED PARTY.. -0,54
            TOTAL REMISES -0,54
            Total 16,01 €
            TVA% TVA Net Brut
            5,50 0,62 11,31 11,93
            Reçu BON BRA 5,00
            Reçu CARTE BANCAIRE 11,01
            TOT. ARTICLES ELIGIBLES TR 10,91
            5 Articles
            VOTRE COMPTE WAAOH !
            Votre solde était..: 1,72
            TXT);

        self::assertSame('auchan', $receipt->format);
        self::assertSame('2026-09-05', $receipt->date?->format('Y-m-d'));
        self::assertTrue($receipt->balanced());
        self::assertSame(16.01, $receipt->total);
        self::assertSame(['MIMOLETTE EXTRA VI', 'ST YORRE EAU GAZEU', '10 STYLOS GEL ASST', 'AUCHAN LARD NAT CS', 'HARIBO BONBONS FRAI'], array_map(static fn (CourseParsedLine $line): string => $line->rawLabel, $receipt->lines));
        self::assertSame([2.0, 1.66, 3.32], [$receipt->lines[3]->quantity, $receipt->lines[3]->unitPrice, $receipt->lines[3]->lineTotal]);
        // Prix normal 1,79, remise 0,54, paye 1,25.
        self::assertSame([1.79, 0.54, 1.25], [$receipt->lines[4]->lineTotal, $receipt->lines[4]->discount, $receipt->lines[4]->paid()]);
        self::assertSame([[CourseParsedPayment::KIND_VOUCHER, 5.0], [CourseParsedPayment::KIND_CARD, 11.01]], $this->payments($receipt->payments));
    }

    public function testKauflandReadsDepositsQuantityLinesAndABasketDiscount(): void
    {
        $receipt = $this->parser->parse(<<<'TXT'
            Kaufland - Beispielstrasse 9
            99999 Beispielstadt
            DE000000000
            Preis EUR
            Fanta Orange 4,49 A
            Pfandartikel 1,50 A
            Kinder Schoko Bons
            2 * 3,99 7,98 B
            Lose Walnüsse 0,144 kg 1,44 B
            KLC Zucker 1kg 0,99 B
            K Card XTRA Rabatt -0,20
            Zwischensumme 16,20
            --------------Rabattaktion--------------
            K Card XTRA Rabatt -5,00
            Summe 11,20
            Kartenzahlung 11,20
            Steuer % Brutto Netto Steuer
            Datum 06.11.26 17:37 Uhr
            TXT);

        self::assertSame('kaufland', $receipt->format);
        self::assertSame(['Kaufland Beispielstadt', 'DE', '2026-11-06'], [$receipt->storeNameGuess, $receipt->country, $receipt->date?->format('Y-m-d')]);
        self::assertTrue($receipt->balanced());
        self::assertSame(CourseReceiptLine::KIND_DEPOSIT, $receipt->lines[1]->kind);
        self::assertSame(['Kinder Schoko Bons', 2.0, 3.99, 7.98], [$receipt->lines[2]->rawLabel, $receipt->lines[2]->quantity, $receipt->lines[2]->unitPrice, $receipt->lines[2]->lineTotal]);
        self::assertSame([0.144, CourseProduct::UNIT_KG, 10.0], [$receipt->lines[3]->quantity, $receipt->lines[3]->unit, $receipt->lines[3]->unitPrice]);
        // La remise posee sous un article va a cet article; celle d'apres le sous-total porte sur tout le panier.
        self::assertSame(0.2, $receipt->lines[4]->discount);
        self::assertSame([CourseReceiptLine::KIND_ADJUSTMENT, -5.0], [$receipt->lines[5]->kind, $receipt->lines[5]->lineTotal]);
    }

    /** Une remise sur tout le panier est sure quand les lignes tombent juste avec le total; sinon elle est « lecture incertaine ». */
    public function testABasketDiscountIsCertainOnlyWhenTheReceiptBalances(): void
    {
        foreach (['Summe 9,00' => CourseReceiptLine::CONFIDENCE_HIGH, 'Summe 9,50' => CourseReceiptLine::CONFIDENCE_MEDIUM, "Summe\nKartenzahlung 9,00" => CourseReceiptLine::CONFIDENCE_HIGH] as $total => $confidence) {
            $receipt = $this->parser->parse("Kaufland\nPreis EUR\nPAIN EXEMPLE 10,00 A\nZwischensumme 10,00\nRabatt -1,00\n" . $total);
            self::assertSame([[CourseReceiptLine::KIND_PRODUCT, CourseReceiptLine::CONFIDENCE_HIGH], [CourseReceiptLine::KIND_ADJUSTMENT, $confidence]], array_map(static fn (CourseParsedLine $line): array => [$line->kind, $line->confidence], $receipt->lines), $total);
        }
        // Un article incertain le reste, meme quand le ticket tombe juste.
        $auchan = $this->parser->parse("AUCHAN\nHôtesse 12\nPAIN EXEMPLE.. 4,00\nTotal 4,00");
        self::assertSame([true, CourseReceiptLine::CONFIDENCE_MEDIUM], [$auchan->balanced(), $auchan->lines[0]->confidence]);
    }

    /** Auchan Drive: un prix a l'unite illisible est calcule, et la ligne est « lecture incertaine ». */
    public function testAComputedDriveUnitPriceIsUncertain(): void
    {
        $receipt = $this->parser->parse("Auchan Drive\nCaisse : 1 Ticket : 2\nPAIN EXEMPLE 2 4,ü0 8,00\nLAIT EXEMPLE 2 1,00 2,00\nTOTAL 4 PRODUITS 10,00 €");
        self::assertSame([[2.0, 4.0, CourseReceiptLine::CONFIDENCE_MEDIUM], [2.0, 1.0, CourseReceiptLine::CONFIDENCE_HIGH]], array_map(static fn (CourseParsedLine $line): array => [$line->quantity, $line->unitPrice, $line->confidence], $receipt->lines));
    }

    public function testKauflandKeepsALabelWhosePriceWasNotRead(): void
    {
        $labels = fn (string $body): array => array_map(static fn (CourseParsedLine $line): array => [$line->rawLabel, $line->lineTotal], $this->parser->parse("Kaufland\nPreis EUR\n" . $body)->lines);

        self::assertSame([['Apfel rot', 0.0], ['Brot', 1.0]], $labels("Apfel rot\nBrot 1,00 B\nSumme 3,00\nBar 3,00"));
        self::assertSame([['Brot', 1.0], ['Apfel rot', 0.0]], $labels("Brot 1,00 B\nApfel rot\nZwischensumme 3,00\nSumme 3,00\nBar 3,00"));
        self::assertSame([['Apfel rot', 0.0], ['Brot', 2.0]], $labels("Apfel rot\nBrot 2 * 1,00 2,00 B\nSumme 4,00\nBar 4,00"));
        // Le libelle suivi de sa ligne « quantite * prix » reste un seul article.
        self::assertSame([['Apfel rot', 2.0]], $labels("Apfel rot\n2 * 1,00 2,00 B\nSumme 2,00\nBar 2,00"));
    }

    public function testAnAmountOverAThousandIsReadWhole(): void
    {
        $read = fn (string $text): array => [($receipt = $this->parser->parse($text))->total, array_map(static fn (CourseParsedLine $line): array => [$line->rawLabel, $line->quantity, $line->lineTotal], $receipt->lines), $this->payments($receipt->payments)];

        self::assertSame([1299.0, [['TV', 1.0, 1299.0]], [[CourseParsedPayment::KIND_CARD, 1299.0]]], $read("MAGASIN TEST\nTV 1 299,00\nTOTAL 1 299,00\nCB 1 299,00"));
        self::assertSame([1299.0, [['TV', 1.0, 1299.0]], [[CourseParsedPayment::KIND_CARD, 1299.0]]], $read("MAGASIN TEST\nTV 1.299,00\nTOTAL 1.299,00\nCB 1.299,00"));
        self::assertSame([2598.0, [['TV', 2.0, 2598.0]], []], $read("MAGASIN TEST\nTV 2 X 1 299,00 2 598,00\nTOTAL 2 598,00"));
        // Le nombre fait partie du libelle, ou compte les articles, quand le total ou le paiement le dit.
        self::assertSame([123.0, [['PILES 2', 1.0, 123.0]], []], $read("MAGASIN TEST\nPILES 2 123,00\nTOTAL 123,00"));
        self::assertSame([129.0, [['TABLE', 1.0, 129.0]], [[CourseParsedPayment::KIND_CARD, 129.0]]], $read("MAGASIN TEST\nTABLE 129,00\nTOTAL 3 129,00\nCB 129,00"));
    }

    public function testDmKikNormaActionAndGifiAreRead(): void
    {
        $dm = $this->parser->parse("dm-drogerie markt\nBeispielweg 1\n99999 Beispielstadt\n25.09.2026 16:26 0000/1 000000/5 1265\nVernel Aroma Dschungel 2,15 1\n4x 5,75 babylove Pants Gr.L 23,00 1\nLabello Kirsche 2,95 .1]\nSUMME EUR 28,10\nVISA EUR -28,10\nMwSt-Satz Brutto Netto MwSt");
        self::assertSame(['dm', 28.1, true, 3], [$dm->format, $dm->total, $dm->balanced(), count($dm->lines)]);
        self::assertSame([4.0, 5.75, 23.0], [$dm->lines[1]->quantity, $dm->lines[1]->unitPrice, $dm->lines[1]->lineTotal]);
        self::assertSame([[CourseParsedPayment::KIND_CARD, 28.1]], $this->payments($dm->payments));

        $kik = $this->parser->parse("KiK Filiale 0000\n99999 Beispielstadt\nF 0000 Kasse 1\n1227619. 861. 10110. 00999\nKinder-Hose\n1x 9. 99 9. 99\n1226947. 516. 10090. 00599\nKinder-Hose\n1x 5.99 5.99\nSumme : 15.98\nec Karte 15.98\nDatum 25.08. 26 16:25 Uhr");
        self::assertSame(['kik', 15.98, true, 'Kinder-Hose', '2026-08-25'], [$kik->format, $kik->total, $kik->balanced(), $kik->lines[0]->rawLabel, $kik->date?->format('Y-m-d')]);

        // Norma: le detail du poids precede l'article, le code de TVA se colle au montant ("1,291").
        $norma = $this->parser->parse("99000 EXEMPLEVILLE\nwww.norma.fr\nLu - Sa 8h30 - 19h30\nTomates cerises 250g 1,291\nOignons rouge 1kg 1,89 1\nRemise % 20,00% -0,38\n0.720 kg * 0,95 EUR/Kg\nBanane le kg 0,68 1\nDanonino 600g 287 1\nS/Total EURO 3,48\nCB EURO 3,48");
        self::assertSame(['norma', 3.48, true], [$norma->format, $norma->total, $norma->balanced()]);
        self::assertSame(0.38, $norma->lines[1]->discount);
        self::assertSame([0.72, CourseProduct::UNIT_KG, 0.95, 0.68], [$norma->lines[2]->quantity, $norma->lines[2]->unit, $norma->lines[2]->unitPrice, $norma->lines[2]->lineTotal]);
        // Une ligne dont le montant est illisible reste a sa place, a completer.
        self::assertSame(['Danonino 600g 287 1', 0.0, CourseReceiptLine::CONFIDENCE_LOW], [$norma->lines[3]->rawLabel, $norma->lines[3]->lineTotal, $norma->lines[3]->confidence]);

        $action = $this->parser->parse("TICKET-VENTE\n40/4 Exempleville\n23-11-2026 12:17:51 40/0000-00000000\nARTICLES\n3220201 6,95 1 1 6,95\nanimal en peluche réversible\n4m couché\n2559435 1.29 2 1 2,58\nharibo chamallows 175g\nTOTAL TTC 9,53\nMODE DE PAIEMENT\nCarte 9.53\nAction France SAS");
        self::assertSame(['action', 9.53, true, 'animal en peluche réversible 4m couché', 2.0], [$action->format, $action->total, $action->balanced(), $action->lines[0]->rawLabel, $action->lines[1]->quantity]);

        // Gifi: le code-barres suit l'article, l'eco-participation s'ajoute a son prix.
        $gifi = $this->parser->parse("SAS GIFI MAG\n1 RUE DE L'EXEMPLE\n99000 EXEMPLEVILLE\nSABLIER VER,PP 6.99E\n0000000649007 / 3617170662104\n*ROSE LED VER,BO 4,89E\n0000000632899 / 3617170481804\n*DEEE 0.10E\n3999006328997 / 3999006328997\n=TOTAL( 2 11.98E\nCB NFC 11.98E\n001 / 000015 / 26/11/2026 / 09:45:38");
        self::assertSame(['gifi', 11.98, true, '3617170662104', 4.99, '3617170481804'], [$gifi->format, $gifi->total, $gifi->balanced(), $gifi->lines[0]->barcode, $gifi->lines[1]->lineTotal, $gifi->lines[1]->barcode]);
    }

    public function testAuchanDriveInvoiceGivesBarcodesAndDiscountsAndADriveStripCanCarryTwoTickets(): void
    {
        $invoice = $this->parser->parse(<<<'TXT'
            Votre commande : Votre facture : Id Waaoh :
            000000000 ADR00000000000000 00000000
            AUCHAN DRIVE EXEMPLEVILLE
            Facture éditée le :
            30/11/2026
            Date de commande :
            11/09/2026
            Référence Caractéristiques produit
            3596710467907 AUCHAN Yaourt nature au sucre de
            canne 16x125g
            2,67	1 2,67 5,50	2,82
            8000070201422 CARTE NOIRE Dosettes de café 60
            dosettes 420g
            9,51 2,85 2 13,31 5,50	14,04
            0000008800640 Vignettes	0,00	4 0,00 0,00	0,00
            Taux TVA (%) Prix HT (€) TVA (€) Prix TTC (€)
            Mode de paiement	Montant réglé (€)
            CARTE BANCAIRE	16,86
            Total Facture TTC (€) 22,88
            Total Remises (€)	-6,02
            Total à payer (€) 16,86
            TXT);
        self::assertSame(['auchan_drive_invoice', 'Auchan Drive Exempleville', '2026-09-11', 16.86, true], [$invoice->format, $invoice->storeNameGuess, $invoice->date?->format('Y-m-d'), $invoice->total, $invoice->balanced()]);
        self::assertSame(['3596710467907', 'AUCHAN Yaourt nature au sucre de canne 16x125g', 2.82], [$invoice->lines[0]->barcode, $invoice->lines[0]->rawLabel, $invoice->lines[0]->lineTotal]);
        // 9,51 HT x 2 a 5,5 % = 20,07 avant remise; 14,04 payes.
        self::assertSame([20.07, 6.03, 14.04], [$invoice->lines[1]->lineTotal, $invoice->lines[1]->discount, $invoice->lines[1]->paid()]);
        self::assertCount(2, $invoice->lines);

        // Deux commandes retirees ensemble: une bande, deux tickets, chacun avec son total et son paiement.
        $strip = "AuchanDrive EXEMPLEVILLE\nTel : 01.00.00.00.00\n12:24:40 12/10/2026\nSite : 000\nCaisse : 1 Ticket : 8240\nVignettes 1 0,00 0,00\nCROQUETTES CHAT 2 9,49 18,98\nSous-Total 3 PRODUITS 18,98\nCROQUETTES CHAT =5, 40\nTOTAL 3 PRODUITS 13,58 €\nPaiement CARTE BANCAIRE 13,58 €\nPAIEMENT A LA BORNE\n12:25:10 12/10/2026\nSite : 000\nCaisse : 1 Ticket : 8241\nOEUFS X6 1 1,08 1,08\nTOTAL 1 PRODUIT 1,08 €\nPaiement CARTE BANCAIRE 1,08 €\nVOTRE COMPTE\nJusqu'au 31/01/25 1,20";
        $tickets = $this->parser->parseAll($strip);
        self::assertCount(2, $tickets);
        [$first, $second] = $tickets;
        self::assertSame(['auchan_drive_ticket', 13.58, true, 1, 5.4, '2026-10-12'], [$first->format, $first->total, $first->balanced(), count($first->lines), $first->lines[0]->discount, $first->date?->format('Y-m-d')]);
        self::assertSame([13.58], array_map(static fn ($payment): float => $payment->amount, $first->payments));
        self::assertSame(['Auchan Drive Exempleville', 1.08, true, 'OEUFS X6', '2026-10-12'], [$second->storeNameGuess, $second->total, $second->balanced(), $second->lines[0]->rawLabel, $second->date?->format('Y-m-d')]);
        self::assertSame([1.08], array_map(static fn ($payment): float => $payment->amount, $second->payments));
        self::assertSame([], $first->warnings);
        // parse() rend le premier ticket; un ticket seul reste un ticket seul.
        self::assertSame(13.58, $this->parser->parse($strip)->total);
        self::assertCount(1, $this->parser->parseAll("AuchanDrive EXEMPLEVILLE\n12:24:40 12/10/2026\nSite : 000\nCaisse : 1 Ticket : 8240\nOEUFS X6 1 1,08 1,08\nTOTAL 1 PRODUIT 1,08 €"));
    }

    public function testLidlReadsAWeighedItemFromItsDetailLineAndAttachesTheDiscountToIt(): void
    {
        $receipt = $this->parser->parse(<<<'TXT'
            Lidl
            FR-99000 EXEMPLEVILLE
            Article P.U.EUR Qté EUR
            Farine T55 0,54 1 0,54 AT
            Oignon jaune vrac 0,42 AT
            0,212 kg x 1,99  EUR/kg
            Réduction Lidl Plus -0,05
            Tomate ronde grappe 2,65 AT
            1,330 kg x 1,99 EUR/Kkg
            A payer 3,56
            Carte 3,56
            4195 127750/01/33/02 23.01.26 19:08:13
            TXT);

        self::assertSame(['lidl', 3.56, true, 3], [$receipt->format, $receipt->total, $receipt->balanced(), count($receipt->lines)]);
        // Le detail du poids complete la ligne du produit au lieu de devenir une ligne a 0 euro.
        self::assertSame(['Oignon jaune vrac', 0.212, CourseProduct::UNIT_KG, 1.99, 0.42, 0.05], [$receipt->lines[1]->rawLabel, $receipt->lines[1]->quantity, $receipt->lines[1]->unit, $receipt->lines[1]->unitPrice, $receipt->lines[1]->lineTotal, $receipt->lines[1]->discount]);
        self::assertSame([1.33, CourseProduct::UNIT_KG], [$receipt->lines[2]->quantity, $receipt->lines[2]->unit]);
    }

    public function testTheDatesOfAnOfferPeriodAreNeverTakenForTheSaleDate(): void
    {
        $lines = <<<'TXT'
            EXEMPLEVILLE
            Magasin 00000
            99000 EXEMPLEVILLE
            *** VENTE ***
            PETIT ELECTRO MENAGER
            RECHARGE GAZ 12,49 € 11
            1 x 12,49 EUR
            TOTAL [1] Article 12,49 €
            CB SANS CONTACT 12,49 €
            Du 03-08-2026 au 06-09-2026
            Bénéficiez de 20% en Euros Carte U
            Jusqu'au 31/01/25 2,47
            TXT;
        // La ligne de la vente est illisible: la date reste vide plutot que de prendre celle de l'offre.
        $unreadable = $this->parser->parse($lines . "\n            67/04/26 10:07:55 00000 016 200 60493");
        self::assertSame(['super_u', null, 12.49], [$unreadable->format, $unreadable->date, $unreadable->total]);
        $readable = $this->parser->parse($lines . "\n            07/08/26 10:07:55 00000 016 200 60493");
        self::assertSame('2026-08-07', $readable->date?->format('Y-m-d'));
    }

    public function testSuperUFallsBackOnTheQuantityLineWhenTheRightHandPriceIsUnreadable(): void
    {
        $receipt = $this->parser->parse(<<<'TXT'
            EXEMPLEVILLE
            Magasin 00000
            99000 EXEMPLEVILLE
            *** VENTE ***
            BISCUITS SUCRES
            SABLES NAP.CHOCO.LT 200G 1,24 € 11
            1 x 1,24 EUR
            EAUX
            EAU MINER.GAZ 6X1,15L
            1 x 3,35 EUR
            FROMAGE COUPE EMBALLE
            MIMOLETTE EXTRA VIEILLE 4,43 € 11
            Pesée manuelle
            0,230 kg x 19,25 €/kg
            Nombre de lignes d'article 3
            TOTAL [3] Articles 9,02 €
            SOUS-TOTAL 8,55 €
            BON DE REDUCTION 0,20 €
            CB 8,82 €
            VOS AVANTAGES CARTE U
            07/08/26 10:38:02 00000 002 106 72882
            TXT);

        self::assertSame(['super_u', 'Super U Exempleville', '2026-08-07', 9.02, true], [$receipt->format, $receipt->storeNameGuess, $receipt->date?->format('Y-m-d'), $receipt->total, $receipt->balanced()]);
        // Les titres de rayon ne sont pas des articles.
        self::assertSame(['SABLES NAP.CHOCO.LT 200G', 'EAU MINER.GAZ 6X1,15L', 'MIMOLETTE EXTRA VIEILLE'], array_map(static fn (CourseParsedLine $line): string => $line->rawLabel, $receipt->lines));
        self::assertSame([3.35, CourseReceiptLine::CONFIDENCE_MEDIUM], [$receipt->lines[1]->lineTotal, $receipt->lines[1]->confidence]);
        self::assertSame([0.23, CourseProduct::UNIT_KG, 19.25, 4.43], [$receipt->lines[2]->quantity, $receipt->lines[2]->unit, $receipt->lines[2]->unitPrice, $receipt->lines[2]->lineTotal]);
        self::assertSame([[CourseParsedPayment::KIND_VOUCHER, 0.2], [CourseParsedPayment::KIND_CARD, 8.82]], $this->payments($receipt->payments));
    }

    public function testAUserFormatDescribesColumnsLabelPositionAndPassesBeforeTheBuiltInReader(): void
    {
        $text = "MARCHE EXEMPLE\n99000 EXEMPLEVILLE\nArticle PU Qte Montant\nPommes golden 2,10 2 4,20 A\nRemise fidélité -0,50\nPain complet 1,80 1 1,80 A\nTOTAL A REGLER 5,50\nCarte 5,50\n12/10/2026 09:12";
        // Sans format: le lecteur de repli ne comprend pas ces colonnes.
        self::assertSame(['Pommes golden 2,10 2', 1.0], [$this->parser->parse($text)->lines[0]->rawLabel, $this->parser->parse($text)->lines[0]->quantity]);

        $format = new ConfigurableReader('F1', 'Marché Exemple', 'MARCHE EXEMPLE', 'FR', ['start' => 'Article', 'end' => 'TOTAL', 'totalWord' => 'A REGLER', 'label' => 'same', 'after' => ['unit', 'qty', 'total', 'skip?']]);
        $receipt = $this->parser->parse($text, [$format]);
        self::assertSame(['custom:F1', 'Marché Exemple Exempleville', 5.5, true, '2026-10-12'], [$receipt->format, $receipt->storeNameGuess, $receipt->total, $receipt->balanced(), $receipt->date?->format('Y-m-d')]);
        self::assertSame([2.0, 2.1, 4.2, 0.5], [$receipt->lines[0]->quantity, $receipt->lines[0]->unitPrice, $receipt->lines[0]->lineTotal, $receipt->lines[0]->discount]);

        // Libelle sous les montants, comme un ticket a numero d'article.
        $below = new ConfigurableReader('F2', 'Bazar', 'BAZAR EXEMPLE', 'FR', ['start' => 'ARTICLES', 'end' => 'TOTAL', 'totalWord' => 'TOTAL', 'label' => 'after', 'before' => ['skip', 'unit', 'qty'], 'after' => ['total']]);
        $read = $this->parser->parse("BAZAR EXEMPLE\nARTICLES\n3220201 6,95 1 6,95\npeluche réversible\ngrand modèle\n2559435 1,29 2 2,58\nbonbons 175g\nTOTAL 9,53", [$below]);
        self::assertSame([true, 'peluche réversible grand modèle', 2.0, 'bonbons 175g'], [$read->balanced(), $read->lines[0]->rawLabel, $read->lines[1]->quantity, $read->lines[1]->rawLabel]);

        // Libelle au-dessus, et format qui prend le pas sur le lecteur integre de l'enseigne.
        $above = new ConfigurableReader('F3', 'Mon Lidl', 'lidl.fr', 'FR', ['start' => 'Ticket', 'end' => 'A payer', 'totalWord' => 'A payer', 'label' => 'before', 'before' => ['qty'], 'after' => ['unit', 'total']]);
        $read = $this->parser->parse("Lidl Plus\nlidl.fr\nTicket de vente\nSauté de poulet\n1x 5,65 5,65\nA payer 5,65", [$above]);
        self::assertSame(['custom:F3', true, 'Sauté de poulet'], [$read->format, $read->balanced(), $read->lines[0]->rawLabel]);
        // Une ligne de la zone des articles restee sans emploi est signalee.
        $above->read(['Lidl Plus', 'lidl.fr', 'Ticket de vente', 'Sauté de poulet', '1x 5,65 5,65', 'Ligne perdue', 'A payer 5,65']);
        self::assertSame([6], $above->unreadLines());
    }

    /**
     * Paiement en especes: tous les lecteurs retirent la monnaie rendue de la somme remise, sinon le
     * paiement lu (20,00) ne vaut plus le total du ticket.
     */
    public function testEveryReaderTakesTheChangeOffACashPayment(): void
    {
        $norma = $this->parser->parse("99000 EXEMPLEVILLE\nwww.norma.fr\nOignons rouge 1kg 1,89 1\nBanane le kg 1,29 1\nS/Total EURO 3,18\nEspèces EURO 20,00\nRendu EURO 16,82");
        self::assertSame(['norma', 3.18, [[CourseParsedPayment::KIND_CASH, 3.18]]], [$norma->format, $norma->total, $this->payments($norma->payments)]);

        $action = $this->parser->parse("TICKET-VENTE\n40/4 Exempleville\n23-11-2026 12:17:51 40/0000-00000000\nARTICLES\n3220201 6,95 1 1 6,95\nanimal en peluche\nTOTAL TTC 6,95\nMODE DE PAIEMENT\nEspèces 10.00\nRendu 3.05\nAction France SAS");
        self::assertSame(['action', [[CourseParsedPayment::KIND_CASH, 6.95]]], [$action->format, $this->payments($action->payments)]);

        $gifi = $this->parser->parse("SAS GIFI MAG\n1 RUE DE L'EXEMPLE\n99000 EXEMPLEVILLE\nSABLIER VER,PP 6.99E\n0000000649007 / 3617170662104\n=TOTAL( 1 6.99E\nESPECES 10.00E\nRENDU 3.01E\n001 / 000015 / 26/11/2026 / 09:45:38");
        self::assertSame(['gifi', [[CourseParsedPayment::KIND_CASH, 6.99]]], [$gifi->format, $this->payments($gifi->payments)]);

        // Chez dm: « Rückgeld » n'est pas lu comme un second paiement.
        $dm = $this->parser->parse("dm-drogerie markt\nBeispielweg 1\n99999 Beispielstadt\n25.09.2026 16:26 0000/1 000000/5 1265\nLabello Kirsche 2,95 1\nSUMME EUR 2,95\nBAR EUR -20,00\nRückgeld EUR 17,05\nMwSt-Satz Brutto Netto MwSt");
        self::assertSame(['dm', [[CourseParsedPayment::KIND_CASH, 2.95]]], [$dm->format, $this->payments($dm->payments)]);

        $kik = $this->parser->parse("KiK Filiale 0000\n99999 Beispielstadt\nF 0000 Kasse 1\n1226947. 516. 10090. 00599\nKinder-Hose\n1x 5.99 5.99\nSumme : 5.99\nBar 10.00\nRückgeld 4.01\nDatum 25.08. 26 16:25 Uhr");
        self::assertSame(['kik', [[CourseParsedPayment::KIND_CASH, 5.99]]], [$kik->format, $this->payments($kik->payments)]);
    }

    public function testAUserFormatTakesTheTotalNotTheSubtotalAndKeepsTheDiscountsPrintedBetweenThem(): void
    {
        $format = new ConfigurableReader('F4', 'Marché Exemple', 'MARCHE EXEMPLE', 'FR', ['label' => 'same', 'after' => ['total']]);
        $receipt = $this->parser->parse("MARCHE EXEMPLE\nLAIT 1,20\nPAIN 2,00\nSOUS-TOTAL 3,20\nREMISE FIDELITE -0,20\nTOTAL 3,00\nCB 3,00", [$format]);

        self::assertSame(['custom:F4', 3.0, true], [$receipt->format, $receipt->total, $receipt->balanced()]);
        self::assertSame([['LAIT', 1.2], ['PAIN', 2.0], ['REMISE FIDELITE', -0.2]], array_map(static fn (CourseParsedLine $line): array => [$line->rawLabel, $line->lineTotal], $receipt->lines));
        self::assertSame(CourseReceiptLine::KIND_ADJUSTMENT, $receipt->lines[2]->kind);
        self::assertSame([[CourseParsedPayment::KIND_CARD, 3.0]], $this->payments($receipt->payments));
    }

    public function testStoreAndChainNamesKeepTheirWords(): void
    {
        $drive = $this->parser->parse("Auchan Drive Saint Exemple\n12:24:40 12/10/2026\nSite : 000\nCaisse : 1 Ticket : 8240\nOEUFS X6 1 1,08 1,08\nTOTAL 1 PRODUIT 1,08 €");
        self::assertSame(['auchan_drive_ticket', 'Auchan Drive Saint Exemple'], [$drive->format, $drive->storeNameGuess]);
        // Un titre aux lettres espacees par la lecture optique est toujours recolle.
        $spaced = $this->parser->parse("Auchan Drive E X E M P L E\n12:24:40 12/10/2026\nSite : 000\nCaisse : 1 Ticket : 8240\nOEUFS X6 1 1,08 1,08\nTOTAL 1 PRODUIT 1,08 €");
        self::assertSame('Auchan Drive Exemple', $spaced->storeNameGuess);

        self::assertSame(['Auchan', 'Auchan', 'Leclerc', 'Chronodrive'], [CourseChains::canonical('AuchanDrive'), CourseChains::canonical('AUCHAN Drive') === 'AUCHAN' ? 'Auchan' : '', CourseChains::canonical('Leclerc Drive'), CourseChains::canonical('Chronodrive')]);
        self::assertSame('chronodrive', CourseChains::key('Chronodrive'));
    }

    /**
     * @param CourseParsedPayment[] $payments
     * @return list<array{0:string, 1:float}>
     */
    private function payments(array $payments): array
    {
        return array_map(static fn (CourseParsedPayment $payment): array => [$payment->kind, $payment->amount], $payments);
    }

    public function testADescribedFormatReadsItemsAndDiscountsWithAVatCode(): void
    {
        foreach (['', ' A', ' € A', ' (A)', ' € (A)', ' T1', ' 20%', ' 5,5 %'] as $code) {
            foreach ([['total'], ['total', 'skip?']] as $after) {
                $format = new ConfigurableReader('F5', 'Marché Exemple', 'MARCHE EXEMPLE', 'FR', ['label' => 'same', 'after' => $after]);
                $receipt = $this->parser->parse(str_replace('#', $code, "MARCHE EXEMPLE\nLAIT 1,20#\nPAIN 2,00#\nREMISE -0,20#\nTOTAL 3,00"), [$format]);

                self::assertSame([['LAIT', 1.2, 0.0], ['PAIN', 2.0, 0.2]], array_map(static fn (CourseParsedLine $line): array => [$line->rawLabel, $line->lineTotal, $line->discount], $receipt->lines), 'code « ' . $code . ' »');
            }
        }
    }

    /**
     * @dataProvider shopItemsWithAVatCode
     */
    public function testAShopReaderReadsAnItemAndItsDiscountWithAVatCode(string $format, string $text, string $code): void
    {
        $result = (new CourseReceiptParser())->parse(str_replace('#', $code, $text));

        self::assertSame($format, $result->format);
        self::assertSame(
            [['PAIN EXEMPLE', 4.0, 0.5], ['LAIT EXEMPLE', 1.15, 0.0]],
            array_map(static fn ($line): array => [$line->rawLabel, $line->lineTotal, $line->discount], $result->lines),
        );
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function shopItemsWithAVatCode(): iterable
    {
        $texts = [
            'action' => "Action France\n1234567 4,00 1 1 4,00#\nPAIN EXEMPLE\nRemise -0,50#\n1234568 1,15 1 1 1,15#\nLAIT EXEMPLE\nTOTAL TTC 4,65",
            'auchan' => "AUCHAN\nHôtesse 12\nPAIN EXEMPLE 4,00#\nRemise -0,50#\nLAIT EXEMPLE 1,15#\nTotal 4,65",
            'auchan_drive_ticket' => "Auchan Drive\nCaisse : 1 Ticket : 2\nPAIN EXEMPLE 1 4,00 4,00#\nPAIN -0,50#\nLAIT EXEMPLE 1 1,15 1,15#\nTOTAL 2 PRODUITS 4,65",
            'dm' => "dm-drogerie markt\n25.09.2026 16:26 0000/1\nPAIN EXEMPLE 4,00#\nRabatt -0,50#\nLAIT EXEMPLE 1,15#\nSUMME EUR 4,65",
            'gifi' => "GIFI\nPAIN EXEMPLE 4,00€#\nRemise -0,50€#\nLAIT EXEMPLE 1,15€#\nTOTAL 4,65€",
            'kaufland' => "Kaufland\nPreis EUR\nPAIN EXEMPLE 4,00#\nRabatt -0,50#\nLAIT EXEMPLE 1,15#\nSumme 4,65",
            'kik' => "KiK\nPAIN EXEMPLE\n1x 4,00 4,00#\nRabatt -0,50#\nLAIT EXEMPLE\n1x 1,15 1,15#\nSumme 4,65",
            'lidl' => "Lidl\nArticle P.U. EUR\nPAIN EXEMPLE 4,00 1 4,00#\nRemise -0,50#\nLAIT EXEMPLE 1,15#\nA payer 4,65",
            'norma' => "NORMA\nLu - Sa 8h - 20h\nPAIN EXEMPLE 4,00#\nRemise -0,50#\nLAIT EXEMPLE 1,15#\nS/Total EUR 4,65",
            'stokomani' => "STOKOMANI\nPAIN EXEMPLE 3012345678901 4,00#\nRemise -0,50#\nLAIT EXEMPLE 3012345678902 1,15#\nTOTAL 4,65",
            'super_u' => "SUPER U\n*** VENTE ***\nPAIN EXEMPLE 4,00#\nRemise -0,50#\nLAIT EXEMPLE 1,15#\nNombre de lignes 2\nTOTAL [2] Articles 4,65",
        ];
        foreach ($texts as $format => $text) {
            foreach (['', ' B', ' (A)', ' T1', ' 20%'] as $code) {
                yield $format . ' «' . $code . ' »' => [$format, $text, $code];
            }
        }
    }

    /**
     * Le « 1 » de la colonne des quantites est parfois lu avec un chiffre de plus (« 71 »): le prix a l'unite egal au
     * montant de la ligne dit que la quantite est 1.
     *
     * @dataProvider misreadSingleQuantities
     */
    public function testAQuantityOfOneReadWithAnExtraDigitIsOne(string $text): void
    {
        $line = $this->parser->parse($text)->lines[0];
        self::assertSame([1.0, 6.99, 6.99, 0.0, CourseReceiptLine::CONFIDENCE_HIGH], [$line->quantity, $line->unitPrice, $line->lineTotal, $line->discount, $line->confidence]);
    }

    /** @return iterable<string, array{string}> */
    public static function misreadSingleQuantities(): iterable
    {
        yield 'lidl' => ["Lidl\nArticle P.U. EUR\nLAMPE EXEMPLE 6,99 71 6,99 B\nA payer 6,99"];
        yield 'kaufland' => ["Kaufland\nPreis EUR\nLAMPE EXEMPLE 71 * 6,99 6,99 B\nSumme 6,99"];
        yield 'dm' => ["dm-drogerie markt\n25.09.2026 16:26 0000/1\n71x 6,99 LAMPE EXEMPLE 6,99\nSUMME EUR 6,99"];
        yield 'kik' => ["KiK\nLAMPE EXEMPLE\n71x 6,99 6,99\nSumme 6,99"];
        yield 'action' => ["Action France\n1234567 6,99 71 1 6,99\nLAMPE EXEMPLE\nTOTAL TTC 6,99"];
        yield 'auchan' => ["AUCHAN\nHôtesse 12\nLAMPE EXEMPLE 71*6,99 6,99\nTotal 6,99"];
        yield 'auchan drive' => ["Auchan Drive\nCaisse : 1 Ticket : 2\nLAMPE EXEMPLE 71 6,99 6,99\nTOTAL 1 PRODUIT 6,99"];
        yield 'enseigne inconnue' => ["BAZAR EXEMPLE\nLAMPE EXEMPLE 71 x 6,99 6,99\nTOTAL 6,99"];
    }

    /** Une autre quantite dont le prix ne redonne pas le montant reste telle que lue, « lecture incertaine ». */
    public function testAnotherQuantityThatDoesNotFitItsAmountIsKeptAndMarked(): void
    {
        $lines = $this->parser->parse("Lidl\nArticle P.U. EUR\nPAIN EXEMPLE 2,00 2 2,00 A\nLAIT EXEMPLE 0,50 21 10,50 A\nA payer 12,50")->lines;
        self::assertSame([[2.0, CourseReceiptLine::CONFIDENCE_MEDIUM], [21.0, CourseReceiptLine::CONFIDENCE_HIGH]], array_map(static fn (CourseParsedLine $line): array => [$line->quantity, $line->confidence], $lines));
    }

    /**
     * Le bas d'un ticket Auchan dont la ligne « Total » est mal lue (tableau de TVA, paiements, compte de fidelite) ne
     * donne pas d'articles.
     *
     * @dataProvider auchanFooters
     */
    public function testAnUnreadableAuchanTotalStillEndsTheArticles(string $footer): void
    {
        $receipt = $this->parser->parse("AUCHAN\nHôtesse 12\nPAIN EXEMPLE.. 4,00\nTOTAL REPAIR CREME.. 2,10\nLAIT EXEMPLE.. 1,15\n" . $footer . "\n5,50 0,38 6,87 7,25\n16, Où 1,41 14,09 15,50\nReçu CARTE BANCAIRE 7,25\n(UT, ARFICLES ELIGIBLES TR 5,15\nVOIRE COMPTE WAAOH 1\nVotre solde était..: 1,72\n| Jusqu'au 31/01/27 2,41");
        self::assertSame('auchan', $receipt->format);
        self::assertSame(['PAIN EXEMPLE', 'TOTAL REPAIR CREME', 'LAIT EXEMPLE'], array_map(static fn (CourseParsedLine $line): string => $line->rawLabel, $receipt->lines));
        self::assertSame([[CourseParsedPayment::KIND_CARD, 7.25]], $this->payments($receipt->payments));
    }

    /** @return iterable<string, array{string}> */
    public static function auchanFooters(): iterable
    {
        yield 'total mal lu' => ["Totat SO ,7EH €\nIVAX IVa Net Brut"];
        yield 'total sans montant' => ["Total €\nTVA% TVA Net Brut"];
        yield 'total absent' => ['TVA% TVA Net Brut'];
        yield 'total et tableau absents' => ["VOTRE COMPTE WAAOH !"];
    }

    /** « Sous-Totai » et « TOTAI »: une lettre mal lue n'en fait pas un article, et la remise du dessous reste une remise. */
    public function testAMisreadTotalWordStillEndsTheArticles(): void
    {
        $drive = $this->parser->parse("Auchan Drive\nCaisse : 1 Ticker : 2\nPAIN EXEMPLE 2 4,00 8,00\nSous-Totai 2 PRODUITS 8,00\nPAIN -0,50\nTOTAI 2 PRODUITS 7,50 €\nPaiement CARTE BANCAIRE 7,50 €");
        self::assertSame([['PAIN EXEMPLE', 8.0, 0.5]], array_map(static fn (CourseParsedLine $line): array => [$line->rawLabel, $line->lineTotal, $line->discount], $drive->lines));
        self::assertSame(7.5, $drive->total);
        $column = $this->parser->parse("Auchan Drive\nCaisse : 1 Ticket : 2\nPAIN EXEMPLE 2 4,00 8,00\nSous-Totai 2 4,00 8,00\nPAIN -0,50\nTOTAL 2 PRODUITS 7,50 €");
        self::assertCount(1, $column->lines);

        // Une quantite illisible se deduit du prix a l'unite et du montant quand elle tombe juste.
        $unread = $this->parser->parse("AuchernDrive EXEMPLEVILLE\nAuchanDrive\nCaisse : 1 Ticket : 2\nPAIN EXEMPLE ê 4,00 8,00\nLAIT EXEMPLE Î 1,08 1,08\nSous-Totai 3 PRODUITS 9,08\nPAIN =0,50\nTOTAL 3 PRODUITS 8,58 €");
        self::assertSame([['PAIN EXEMPLE', 2.0, 8.0, 0.5, CourseReceiptLine::CONFIDENCE_MEDIUM], ['LAIT EXEMPLE', 1.0, 1.08, 0.0, CourseReceiptLine::CONFIDENCE_MEDIUM]], array_map(static fn (CourseParsedLine $line): array => [$line->rawLabel, $line->quantity, $line->lineTotal, $line->discount, $line->confidence], $unread->lines));
        self::assertSame(['Auchan Drive Exempleville', true], [$unread->storeNameGuess, $unread->balanced()]);

        foreach (['GIFI' => "GIFI\nPAIN EXEMPLE 4,00€\nTOTAI 4,00€\nCB 4,00€", 'STOKOMANI' => "STOKOMANI\nPAIN EXEMPLE 3012345678901 4,00\nT0TAL 4,00\nCB 4,00", 'Action' => "Action France\n1234567 4,00 1 1 4,00\nPAIN EXEMPLE\nTOTAI TTC 4,00\nCarte 4,00"] as $shop => $text) {
            $receipt = $this->parser->parse($text);
            self::assertSame([['PAIN EXEMPLE'], 4.0, 1], [array_map(static fn (CourseParsedLine $line): string => $line->rawLabel, $receipt->lines), $receipt->total, count($receipt->payments)], $shop);
        }
    }
}
