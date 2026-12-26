<?php

namespace App\Tests\Unit\Course;

use App\Entity\CourseAiUsage;
use App\Entity\CourseProduct;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseSettings;
use App\Entity\User;
use App\Model\CourseParsedPayment;
use App\Repository\CourseAiUsageRepository;
use App\Repository\CourseSettingsRepository;
use App\Service\Course\Ai\CourseAiBudget;
use App\Service\Course\Ai\CourseAiClientInterface;
use App\Service\Course\Ai\CourseAiException;
use App\Service\Course\Ai\CourseAiReader;
use App\Service\Course\Ai\CourseReceiptImageMasker;
use App\Service\Course\Ai\CourseReceiptRedactor;
use App\Service\Course\CourseContentParser;
use App\Service\Course\CourseUnits;
use App\Service\Course\ImageTextExtractor;
use App\Service\Course\PdfTextExtractor;
use PHPUnit\Framework\TestCase;

/**
 * Retrait des lignes personnelles avant un envoi a l'exterieur, lecture par Claude (le service
 * exterieur est remplace par une reponse connue), contenance et prix ramene au kilo ou au litre.
 */
final class CourseAiAndContentTest extends TestCase
{
    public function testPersonalLinesAreRemovedAndTheRestIsKept(): void
    {
        $text = implode("\n", [
            'AUCHAN',
            'Vous avez été accueilli par PRENOM',
            'Le 05 septembre 2026 à 12:57:38',
            'Hôte(sse) : 0471',
            '*MIMOLETTE EXTRA VI.. 3,99',
            'Total 3,99 €',
            'Reçu CARTE BANCAIRE 3,99',
            'Numéro compte WAAOH !: 00000000',
            'Mme Prénom NOM	Facture éditée le :',
            '10 RUE DE L\'EXEMPLE	30/11/2026',
            '99000 EXEMPLEVILLE FRA	27/10/2026',
            'CARTE BANCAIRE',
            'BANQUE EXEMPLE',
            'a0000000031010',
            'LE 05-09-26 A 12-57-40',
            'No AUTO: 000000',
            'TICKET CLIENT',
            'A CONSERVER',
            'MERCI DE VOTRE VISITE',
            'PAN ############0000',
        ]);
        $clean = (new CourseReceiptRedactor())->clean($text);

        foreach (['PRENOM', 'Hôte', 'Prénom NOM', 'RUE DE L', 'EXEMPLEVILLE', 'BANQUE EXEMPLE', 'a0000000031010', 'No AUTO', '############0000', 'WAAOH', '00000000'] as $personal) {
            self::assertStringNotContainsString($personal, $clean);
        }
        // Les articles, le total, le paiement et la date restent.
        foreach (['MIMOLETTE', 'Total 3,99', 'Reçu CARTE BANCAIRE 3,99', 'Le 05 septembre 2026', 'MERCI DE VOTRE VISITE'] as $kept) {
            self::assertStringContainsString($kept, $clean);
        }
        // La date de commande posee a cote de l'adresse du client est gardee seule.
        self::assertStringContainsString('[date] 27/10/2026', $clean);
    }

    /** « Client : nom » (avec l'adresse qui suit) et les IBAN sont retires eux aussi. */
    public function testACustomerNamedAfterTheWordClientAndAnIbanAreRemoved(): void
    {
        $clean = (new CourseReceiptRedactor())->clean(implode("\n", [
            'MAGASIN EXEMPLE',
            'Client : Jean DUPONT',
            '12 RUE DES LILAS',
            '67000 EXEMPLEVILLE',
            'PAIN DE MIE 1,20',
            'Client : fidélité 0,50',
            'Clients servis : 2',
            'LR06 PILE ALCALINE 3,49',
            'Virement sur IBAN ci-dessous',
            'FR76 3000 6000 0112 3456 7890 189',
            'DE89370400440532013000',
            'Total 4,19 €',
        ]));

        foreach (['DUPONT', 'LILAS', 'EXEMPLEVILLE', 'IBAN', 'FR76', 'DE8937'] as $personal) {
            self::assertStringNotContainsString($personal, $clean);
        }
        // Le montant d'une ligne du client reste, et un libelle qui a la forme d'un IBAN sans en avoir les chiffres (« LR06
        // PILE ALCALINE ») n'est pas pris pour un IBAN.
        foreach (['MAGASIN EXEMPLE', 'PAIN DE MIE 1,20', 'Client : ' . CourseReceiptRedactor::HIDDEN_NAME . ' 0,50', 'Clients servis : 2', 'LR06 PILE ALCALINE 3,49', 'Total 4,19'] as $kept) {
            self::assertStringContainsString($kept, $clean);
        }
    }

    /**
     * Les formes des tickets de reference (Auchan, drive, U, dm, Kaufland), numeros inventes; et celles que la lecture
     * optique abime.
     */
    public function testTheLoyaltyCardNumberIsRemovedAndItsAmountsStay(): void
    {
        $redactor = new CourseReceiptRedactor();
        foreach (['Numéro compte WAAOH !: 12345678', 'Nuuiro comptz WAAOH ! : 12345678', 'kumero de carte i RS Ok', 'N° de carte #U12XXXXXXXXXX', 'No CARTE : B123XXXXX4 5678', 'Na CARTE  1234XX5X6X78901',
            'No carte fidelite : 9876543210', 'Carte Waaoh 1234 5678', 'Deine PAYBACK Kartennr.: XXXXXXXXX1234', 'Kaufland Card XTRA:          XXXXX1234', 'Lidl Plus 123456789012', 'Kundenkarte 12.345.678'] as $line) {
            self::assertSame([true], $redactor->personalFlags([$line]), $line);
            self::assertSame('', $redactor->clean($line), $line);
        }
        // Points, soldes, remises, cagnotte et articles: rien n'est retire.
        $kept = ['VOTRE COMPTE WAAOH !', 'Avec votre carte de fidélité Auchan', 'Cagnotte Waaoh 1,50', 'VOTRE NOUVEAU SOLDE € CARTE U : 12,34 €', 'Bénéficiez de 10% en Euros Carte U', 'Remise fidélité -0,50', 'Reduction Lidl Plus -0,30', 'K Card XTRA Rabatt -0,20',
            '12 PAYBACK Punkte erhalten', 'Reçu CARTE AUCHAN 12,34', 'Paiement CARTE BANCAIRE 12,34 €', '3250390000017 CARTE NOIRE CAFE 4,99', 'Carte fidélité valable au 31/12/2026', '3250390000024 PAIN COMPLET 1,20'];
        self::assertSame(implode("\n", $kept), $redactor->clean(implode("\n", $kept)));
        // Un montant sur la meme ligne: seul le numero part.
        self::assertSame('Cagnotte Waaoh [numéro masqué] utilisée 1,50', $redactor->clean('Cagnotte Waaoh 1234 5678 utilisée 1,50'));
        // Le numero sous le nom de la carte, avec ou sans mot qui l'annonce; et colle a « N° ».
        foreach (["CARTE DE FIDELITE\n2990 0012 3456 7", "Votre carte Lidl Plus\nN° 2990001234567", "Votre carte Lidl Plus\n\nN°2990001234567", "VOTRE COMPTE WAAOH !\nMerci\nCompte : 12345678", "PAYBACK\nKartennummer 1234567890", "CARTE DE FIDELITE\n29900012345€"] as $text) {
            self::assertDoesNotMatchRegularExpression('/\d/', $redactor->clean($text), $text);
        }
        self::assertSame("CARTE DE FIDELITE\n[numéro masqué] 1,50", $redactor->clean("CARTE DE FIDELITE\n2990001234567 1,50"));
        self::assertSame("Votre carte Lidl Plus\nCagnotte [numéro masqué] 1,50 €", $redactor->clean("Votre carte Lidl Plus\nCagnotte 12345678 1,50 €"));
        // Les lectures abimees du nom de la carte et de la civilite.
        foreach (['Carte Lid] Plus 2990001234567', 'Carte Didi Plus 2990001234567', 'Kundenkart® 12345678', 'CARTE DE FIDEL TE 12345678', 'Mime Jeanne EXEMPLE', '"me Jeanne EXEMPLE'] as $line) {
            self::assertSame('', $redactor->clean($line), $line);
        }
        // Un article, une remise ou une date sous le nom de la carte ne sont pas son numero.
        foreach (["VOTRE COMPTE WAAOH !\n3250390000024 PAIN COMPLET 1,20", "Remise fidélité -0,50\n3250390000024", "Carte de fidélité\n12/12/2026 10:45 001234567"] as $text) {
            self::assertSame($text, $redactor->clean($text));
        }
        // Facture de drive: le numero est sous son nom.
        self::assertSame("Votre commande : Votre facture : Id Waaoh :\n\nPAIN 1,20", $redactor->clean("Votre commande : Votre facture : Id Waaoh :\n\n123456789\tADR12345678901234 87654321\nPAIN 1,20"));
        self::assertSame("Id Waaoh :\nPAIN 3250390000017 1,20", $redactor->clean("Id Waaoh :\nPAIN 3250390000017 1,20"));
    }

    /** @return iterable<string, array{list<string>, list<bool>}> */
    public function customerBlocks(): iterable
    {
        $address = ['12 RUE DES LILAS', '67000 EXEMPLEVILLE'];
        foreach (['CLIENT M. JEAN EXEMPLE', 'Client M. EXEMPLE Jean', 'CLIENT : JEAN EXEMPLE', 'Client Jean EXEMPLE', 'CLIENT EXEMPLE', 'Client: Mme EXEMPLE', 'Cliente Mme Jeanne EXEMPLE', 'Nom du client : Jean EXEMPLE', 'C1ient Jean EXEMPLE', 'Client Jean EXEMPLE 30.11.26'] as $line) {
            yield $line => [[$line, ...$address, 'PAIN DE MIE'], [true, true, true, false]];
        }
        foreach (['Kunde: Hans Müller', 'Kunde Hans Müller', 'KUNDE HERR MÜLLER', 'Kundin: Frau Müller', 'Kundenname: Hans Müller', 'Herrn Hans Müller'] as $line) {
            yield $line => [[$line, 'Lindenstr. 4', '77694 Kehl', 'Vollmilch'], [true, true, true, false]];
        }
        yield 'autres rues allemandes' => [['Kunde Hans Müller', '', 'Am Alten Markt 12a', 'D-77694 Kehl', 'Brot 1,20'], [true, false, true, true, false]];
        yield 'nom sur la ligne suivante' => [['Client :', 'Jean EXEMPLE', '12 bis, rue des Lilas', '67000 EXEMPLEVILLE', 'PAIN 1,20'], [false, true, true, true, false]];
        yield 'adresse sur quatre lignes' => [['Client Jean EXEMPLE', 'Résidence des Pins', '12 rue des Lilas', 'Lieu-dit Le Pré', '67000 EXEMPLEVILLE'], [true, true, true, true, true]];
        foreach (['Merci Jean EXEMPLE', 'MERCI JEAN EXEMPLE DE VOTRE VISITE', 'Merci Mme EXEMPLE', 'Merci, M. EXEMPLE !', 'Merci Jean de la TOUR', 'Merci Jean-Paul EXEMPLE et à bientôt', 'Vielen Dank Herr Müller'] as $line) {
            yield $line => [[$line, 'PAIN'], [true, false]];
        }
    }

    /**
     * @dataProvider customerBlocks
     *
     * @param list<string> $lines
     * @param list<bool> $expected
     */
    public function testTheCustomerNameAndAddressAreRecognised(array $lines, array $expected): void
    {
        $redactor = new CourseReceiptRedactor();
        self::assertSame($expected, $redactor->personalFlags($lines));
        self::assertDoesNotMatchRegularExpression('/exemple|müller|lilas|linden|kehl|tour/iu', $redactor->clean(implode("\n", $lines)));
    }

    public function testCommonLinesAndArticlesAreNotTakenForACustomer(): void
    {
        $kept = ['TICKET CLIENT', 'CLIENT', 'MERCI DE VOTRE VISITE', 'Client fidèle : 2', 'CLIENT N° 12', 'COPIE CLIENT', 'MERCI ET A BIENTOT', 'Merci pour votre achat', 'Merci', 'MERCI FINEST SELECTION 250G', 'MERCI ASSORTIMENT CHOCOLATS', 'MERCI GRANDE BOITE 3,99', 'Vielen Dank für Ihren Einkauf', 'VIELEN DANK FUER IHREN BESUCH', 'Danke schön',
            'TICKET CLIENT 12,34', '12 RUE DU MAGASIN', '67000 EXEMPLEVILLE', 'Lindenstr. 4'];
        self::assertSame(implode("\n", $kept), (new CourseReceiptRedactor())->clean(implode("\n", $kept)));
        // Un article sous le nom du client n'est pas son adresse.
        self::assertSame("12345 PAIN 1,20\nPLACE SET 4,50", (new CourseReceiptRedactor())->clean("Client Jean EXEMPLE\n12345 PAIN 1,20\nPLACE SET 4,50"));
    }

    /** Un nom annonce par un mot du client, de la fidelite ou de politesse part, le montant de la ligne reste. */
    public function testANameThatIsAnnouncedIsRemovedBesideAPrice(): void
    {
        $redactor = new CourseReceiptRedactor();
        $name = CourseReceiptRedactor::HIDDEN_NAME;
        foreach ([
            'Client : EXEMPLE 24,90' => 'Client : ' . $name . ' 24,90',
            'CLIENT EXEMPLE 1.234,56' => 'CLIENT ' . $name . ' 1.234,56',
            'Client : fidélité 0,50' => 'Client : ' . $name . ' 0,50',
            'CLIENT M. EXEMPLE 24,90' => 'CLIENT ' . $name . ' 24,90',
            'Client Mme EXEMPLE Jeanne 24,90 EUR' => 'Client ' . $name . ' 24,90 EUR',
            'Kunde: Müller 24,90' => 'Kunde: ' . $name . ' 24,90',
            'Kunde Herr Müller 24,90 €' => 'Kunde ' . $name . ' 24,90 €',
            'Merci Mme EXEMPLE 24,90' => 'Merci ' . $name . ' 24,90',
            'Danke Frau Müller 24,90' => 'Danke ' . $name . ' 24,90',
            'M. EXEMPLE N° client 24,90' => $name . ' N° client 24,90',
            'Mme EXEMPLE carte fidélité 24,90' => $name . ' carte fidélité 24,90',
            'Carte fidélité Mme EXEMPLE -0,50' => 'Carte fidélité ' . $name . ' -0,50',
        ] as $line => $expected) {
            self::assertSame($expected, $redactor->clean($line));
            self::assertSame([false], $redactor->personalFlags([$line]), $line);
            self::assertNotSame([[]], $redactor->hiddenWords([$line]), $line);
        }
        self::assertSame("Client :\n" . $name . ' 24,90', $redactor->clean("Client :\nMme EXEMPLE 24,90\n12 RUE DES LILAS\n67000 EXEMPLEVILLE"));
        foreach (['MR PROPRE 2,49', 'M. EXEMPLE 24,90', 'Frau EXEMPLE 24,90', 'MERCI GRANDE BOITE 3,99', 'TICKET CLIENT 12,34', 'Total client 12,34', 'Remise fidélité -0,50', "Client :\nPAIN COMPLET 1,20"] as $kept) {
            self::assertSame($kept, $redactor->clean($kept));
        }
    }

    /** Un nom annonce par « Nom : » ou par le mot du titulaire part, le montant de la ligne reste. */
    public function testANameAfterAHolderLabelIsRemoved(): void
    {
        $redactor = new CourseReceiptRedactor();
        $name = CourseReceiptRedactor::HIDDEN_NAME;
        foreach (['Nom : EXEMPLE', 'NOM: Jeanne EXEMPLE', 'Nom et prénom : EXEMPLE Jeanne', 'Prénom : Jeanne', 'Titulaire : EXEMPLE', 'Titulaire de la carte : M. EXEMPLE', 'TITULAIRE EXEMPLE', 'Name: Müller', 'Nachname: Müller', 'Inhaber: Müller', 'Karteninhaber: Müller', 'Karteninhaber Müller', 'Kontoinhaber: Hans Müller'] as $line) {
            self::assertSame([true], $redactor->personalFlags([$line]), $line);
            self::assertSame('', $redactor->clean($line), $line);
        }
        foreach (['Nom : EXEMPLE 24,90' => 'Nom : ' . $name . ' 24,90', 'Titulaire : M. EXEMPLE 24,90 EUR' => 'Titulaire : ' . $name . ' 24,90 EUR', 'Name: Müller 24,90' => 'Name: ' . $name . ' 24,90', 'Inhaber: Müller 24,90' => 'Inhaber: ' . $name . ' 24,90', 'Karteninhaber Müller 24,90 €' => 'Karteninhaber ' . $name . ' 24,90 €'] as $line => $expected) {
            self::assertSame($expected, $redactor->clean($line));
            self::assertSame([false], $redactor->personalFlags([$line]), $line);
        }
        self::assertSame("Nom :\nPAIN", $redactor->clean("Nom :\nJeanne EXEMPLE\n12 RUE DES LILAS\n67000 EXEMPLEVILLE\nPAIN"));
        $kept = ['NOM DE CODE JEU 12,90', 'NAMENSSCHILD 2,90', 'Nom du magasin : MARCHE', 'Titulaire : 24,90', 'PRENOM BRODE BAVOIR 4,90'];
        self::assertSame(implode("\n", $kept), $redactor->clean(implode("\n", $kept)));
    }

    /** Un numero que le mot du ticket ou de la transaction annonce a parfois la forme d'un telephone: il reste. */
    public function testAReceiptNumberIsNotAPhoneNumber(): void
    {
        $redactor = new CourseReceiptRedactor();
        $kept = ['Bon-Nr. 0157 2615 0064 7041', 'Bon-Nr. 0157 2615 0064', 'Beleg 01712345678', 'Beleg-Nr.: 030/1234567', 'Belegnummer 4157 0157 2615 0064', 'Ticket n° 0157 2615 0064 7041', 'TICKET N°0612345678', 'N° de ticket : 06 12 34 56 78', 'Transaction 0612345678', 'Transaktions-Nr. 0171 1234567'];
        self::assertSame(implode("\n", $kept), $redactor->clean(implode("\n", $kept)));
        $phone = CourseReceiptRedactor::HIDDEN_NUMBER;
        foreach (['06 12 34 56 78' => $phone, 'Tel. 030/1234567' => 'Tel. ' . $phone, '0157 2615 0064' => $phone, 'Bon-Nr. 1234 Tel. 0171 1234567' => 'Bon-Nr. 1234 Tel. ' . $phone, 'Ticket n° 1234 06 12 34 56 78' => 'Ticket n° 1234 ' . $phone, 'Kundenservice Beleg +49 30 1234567' => 'Kundenservice Beleg ' . $phone] as $line => $expected) {
            self::assertSame($expected, $redactor->clean($line));
        }
    }

    public function testTheOtherTitlesGreetingsAndCashiersAreRemoved(): void
    {
        $redactor = new CourseReceiptRedactor();
        foreach (['MR. EXEMPLE', 'Hr. Müller', 'M et Mme EXEMPLE', 'M. et Mme EXEMPLE', 'Bonjour Mme EXEMPLE', 'Bonsoir M. EXEMPLE', 'Chère Mme EXEMPLE', 'Guten Tag Frau Müller', 'A bientôt M. EXEMPLE', 'Merci de votre visite Mme EXEMPLE',
            'Hôtesse de caisse : Jeanne', 'Hôte(sse) : Jeanne', 'CAISSIER JEAN', 'Caissière Jeanne', 'CAISSIER 12', 'Vendeur Jean', 'Servie par Jeanne', 'Opérateur : 12', 'Verkäufer: Hans', 'Verkaeuferin Eva', 'Bedient von Hans', 'Mitarbeiter: 12'] as $line) {
            self::assertSame('', $redactor->clean($line), $line);
        }
        $kept = ['VENDEUSE POUPEE 12,90', 'BONJOUR BISCUIT CACAO 1,20', 'HALLO KITTY GEL 2,30', 'CHER AMI BONBON 1,10', 'CAISSE 3', 'Bonjour', 'Guten Tag', 'A BIENTOT', 'FR. HACKFLEISCH'];
        self::assertSame(implode("\n", $kept), $redactor->clean(implode("\n", $kept)));
    }

    /** « Mme » lu « Mine »: la casse et la capitale du mot suivant distinguent un nom d'un article. */
    public function testATitleMisreadAsAWordIsRecognised(): void
    {
        $redactor = new CourseReceiptRedactor();
        self::assertSame('PAIN', $redactor->clean("Mine Jeanne EXEMPLE\n12 RUE DES LILAS\n67000 EXEMPLEVILLE\nPAIN"));
        foreach (['MINE CRITERIUM', 'Mine de plomb', 'Mine Critérium 2,10', 'Mine Critérium 2,108', 'mine Exemple'] as $line) {
            self::assertSame($line, $redactor->clean($line));
        }
    }

    public function testATownWithAMisreadPostcodeIsRemovedOnlyUnderACustomer(): void
    {
        $redactor = new CourseReceiptRedactor();
        foreach (['6/358 EXEMPLEVILLE', '67/350 EXEMPLEVILLE', '6735O EXEMPLEVILLE', 'D-7769l Kehl', '67350 EXEMPLEVILLE'] as $town) {
            self::assertSame('PAIN', $redactor->clean("Mme EXEMPLE\n12 RUE DES LILAS\n" . $town . "\nPAIN"), $town);
        }
        foreach (["PAIN\n6/358 EXEMPLEVILLE", '67/350 EXEMPLEVILLE'] as $kept) {
            self::assertSame($kept, $redactor->clean($kept));
        }
        foreach (['1000G FARINE', '10:45 CAISSE 3', '24/12 PAIN', '12,34 PAIN', '6/358 PAIN 1,20'] as $kept) {
            self::assertSame($kept, $redactor->clean("Mme EXEMPLE\n" . $kept));
        }
    }

    public function testPaymentCardNumbersAreRemovedAndOtherLongNumbersStay(): void
    {
        $redactor = new CourseReceiptRedactor();
        $number = CourseReceiptRedactor::HIDDEN_NUMBER;
        foreach ([
            'Carte n° 4970 1234 5678 9012' => 'Carte n° ' . $number, 'CB 4970123456789012 24,90' => 'CB ' . $number . ' 24,90', 'VISA 4970-1234-5678-9012' => 'VISA ' . $number,
            'Carte 4970 1234 5678 9' => 'Carte ' . $number, 'Mastercard 5100 1234 5678 9012 345' => 'Mastercard ' . $number, 'Karte 3712 345678 90123' => 'Karte ' . $number,
            '4970 1234 5678 9012' => $number, '4970 1234 5678 9012 24,90' => $number . ' 24,90', '3712 345678 90123' => $number, '4111111111111111' => $number,
        ] as $line => $expected) {
            self::assertSame($expected, $redactor->clean($line));
        }
        $kept = ['3250390000017', '3250390000017 PAIN 1,20', '3250390000017 CARTE NOIRE CAFE 4,99', 'CARTE NOIRE 3250390000017 4,99', 'CARTE 3250390000017 CADEAU 20,00', '4970123456789012', 'TICKET 4050 1234 5678 9012', 'Bon-Nr. 4050 1234 5678 9012',
            'Transaction 4111111111111111', 'SIRET 123 456 789 00012', '9050 1234 5678 9012', 'CARTE BANCAIRE 24,90 EUR'];
        self::assertSame(implode("\n", $kept), $redactor->clean(implode("\n", $kept)));
    }

    public function testATitleFollowedByANumberShapedLikeAPriceIsAnArticle(): void
    {
        $redactor = new CourseReceiptRedactor();
        foreach (['MR PROPRE CITRON 2,108', 'MR PROPRE 2.108', 'MR PROPRE 2,10', 'MR PROPRE 2.10', 'MR PROPRE 2,10 €', 'MR PROPRE 2,10€', 'MR PROPRE 2,10 A', 'MR PROPRE 2,10 À', 'MR PROPRE 2,180 B', 'MR PROPRE 12,108 EUR', 'MADAME LOIK 1,898', 'M. PROPRE 2,108', 'Mme EXEMPLE 2,108'] as $line) {
            self::assertSame([false], $redactor->personalFlags([$line]), $line);
            self::assertSame($line, $redactor->clean($line));
        }
        // Un nom sans prix, ou suivi d'un telephone, d'une date ou d'un numero, reste masque; comme celui qu'un autre
        // mot annonce.
        foreach (['Mme EXEMPLE', 'M. EXEMPLE 12', 'Mme EXEMPLE 06.12.34.56.78', 'Mme EXEMPLE 30.11.26', 'Mme EXEMPLE 123456', 'Mme EXEMPLE 12.345.678', 'Client Mme EXEMPLE 2,108', 'Client : EXEMPLE 2,108', 'Kunde Herr EXEMPLE 2,108', 'Mme EXEMPLE carte fidélité 2,108', 'Mme EXEMPLE N° client 2,108'] as $line) {
            self::assertSame([true], $redactor->personalFlags([$line]), $line);
        }
        // Apres une annonce sans deux-points, le nom part seul et le montant reste.
        self::assertSame("Merci [nom masqué] 2,108\nDanke [nom masqué] 2,108", $redactor->clean("Merci Mme EXEMPLE 2,108\nDanke Frau EXEMPLE 2,108"));
        self::assertSame([false, true], $redactor->personalFlags(['Client :', 'Mme EXEMPLE 2,108']));
        // L'adresse sous un nom reconnu, apres un article ou non, reste masquee.
        self::assertSame([false, true, true, true], $redactor->personalFlags(['MR PROPRE 2,108', 'Mme EXEMPLE', '12 RUE DES LILAS', '67000 EXEMPLEVILLE']));
    }

    public function testTheCustomerNumberIsRemovedHoweverItIsAnnounced(): void
    {
        $redactor = new CourseReceiptRedactor();
        $labels = ['N° client', 'n°client', 'No client', 'No. client', 'N° de client', 'Numéro client', 'NUMERO DE CLIENT', 'Client N°', 'Client no', 'Client numéro', 'Code client', 'Réf. client', 'Kundennummer', 'KUNDENNUMMER', 'Kunden-Nr.', 'Kunden-Nr', 'KundenNr', 'Kunden Nr.', 'Kd-Nr', 'Kd.-Nr.', 'Kd.Nr.', 'KD-NR', 'Kunde Nr.'];
        $number = CourseReceiptRedactor::HIDDEN_NUMBER;
        foreach ([...$labels, 'Client', 'CLIENT', 'Kunde', 'KUNDE'] as $label) {
            foreach ([' 123456', ' : 123456', ': 123456', ':123456', ' 12 34 56 78', ' 12.345.678', ' K-123456', ' XXXX1234'] as $written) {
                $line = $label . $written;
                self::assertSame('', $redactor->clean($line), $line);
                self::assertSame([true], $redactor->personalFlags([$line]), $line);
            }
            // Le numero sous le mot, avec ou sans ligne vide; l'article qui suit reste.
            foreach (["\n123456", " :\n123456", ":\n\n12 34 56 78", " :\nN° 123456"] as $below) {
                self::assertSame('PAIN 1,20', preg_replace('/^.*\n+/', '', $redactor->clean($label . $below . "\nPAIN 1,20")), $label . $below);
                self::assertStringNotContainsString('34', $redactor->clean($label . $below . "\nPAIN 1,20"), $label . $below);
            }
            // Un montant sur la meme ligne: seul le numero part.
            self::assertSame($label . ' ' . $number . ' 1,50', $redactor->clean($label . ' 123456 1,50'));
            // Un article ou une date sous le mot n'est pas son numero.
            foreach (["\n3250390000024 PAIN COMPLET 1,20", " :\n12/12/2026 10:45", "\nTOTAL 12,34", "\n12,34 EUR"] as $below) {
                self::assertSame($label . $below, $redactor->clean($label . $below));
            }
        }
        // Un numero court est accepte apres un mot qui n'annonce que lui.
        self::assertSame('', $redactor->clean('N° client : 4711'));
        self::assertSame('[date] 12/12/2026', $redactor->clean('Kundennummer: 123456 12/12/2026'));
        self::assertSame('MAGASIN EXEMPLE ' . $number . ' 1,50', $redactor->clean('MAGASIN EXEMPLE N°client:123456 1,50'));
        $kept = ['TICKET CLIENT', 'TICKET CLIENT N° 123456', 'CLIENT N° 12', 'Client 12', 'Clients servis : 1234', 'Nombre de clients 123456', 'Service client', 'Kundenservice', 'KUNDENBERATUNG 1234', 'Total client 12,34', '3250390000017 PAIN CLIENT 1,20', 'Nr. 123456'];
        foreach ($kept as $line) {
            self::assertSame($line, $redactor->clean($line));
        }
    }

    public function testEmailAddressesAndTelephoneNumbersAreRemoved(): void
    {
        $redactor = new CourseReceiptRedactor();
        $number = CourseReceiptRedactor::HIDDEN_NUMBER;
        foreach (['06 12 34 56 78', '0612345678', '06.12.34.56.78', '06-12-34-56-78', '03/88/12/34/56', '+33 6 12 34 56 78', '+33 (0)6 12 34 56 78', '0033 612345678', '+33612345678',
            '07851/123456', '07851 / 12 34 56', '(07851) / 1234', '0171 1234567', '0171-1234567', '01711234567', '+49 7851 123456', '+49 (0)7851 12 34 56', '0049 171 1234567', '07851 123456', '07851-123456'] as $phone) {
            self::assertSame($number, $redactor->clean($phone), $phone);
            self::assertSame('Tél. : ' . $number, $redactor->clean('Tél. : ' . $phone), $phone);
            self::assertSame('Tel ' . $number . ' 12/12/2026 10:45', $redactor->clean('Tel ' . $phone . ' 12/12/2026 10:45'), $phone);
        }
        foreach (['Telefon 7851 123456', 'Tél 06 12 34.56 78', 'Fax: 0 800 123 456', 'Tel.07851 123 456'] as $line) {
            self::assertDoesNotMatchRegularExpression('/\d/', $redactor->clean($line), $line);
        }
        foreach (['jean.exemple@example.com', 'jean.exemple @ example.com', 'jean_exemple©example.com', 'JEAN@EXAMPLE.CO.UK', 'jean@example. com'] as $email) {
            self::assertSame('E-mail : ' . CourseReceiptRedactor::HIDDEN_EMAIL, $redactor->clean('E-mail : ' . $email), $email);
        }
        self::assertSame('Contact ' . CourseReceiptRedactor::HIDDEN_EMAIL . ' ou ' . $number, $redactor->clean('Contact jean@example.com ou 06 12 34 56 78'));
        // Le numero d'une ligne retiree ne revient pas comme une date.
        self::assertSame('', $redactor->clean('Client Jean EXEMPLE 06.12.34.56.78'));
        self::assertSame('[date] 12/12/2026', $redactor->clean('Client Jean EXEMPLE 06.12.34.56.78 12/12/2026'));
        // Dates, codes d'articles, numeros du magasin et montants restent.
        $kept = ['LE 05-09-26 A 12-57-40', '05-09-26 12-57-40', '05/09/2026 12:57', '05.09.2026 12:57 0471', '3250390000017 PAIN 1,20', '0312345678 PAIN COMPLET 1,20', '012345678905 CAFE 4,99', 'SIRET 012 345 678 00012', 'FR 01 234 567 890', 'TOTAL 1 234,56', '2 x 0,95 1,90', 'COCA-COLA® 1,5L 2,10', 'TELEPHONE PORTABLE 4G 129,00', 'MOBIL HOME JOUET 12,34', '20,00% 10,00 2,00 12,00', '0 01 02 03'];
        self::assertSame(implode("\n", $kept), $redactor->clean(implode("\n", $kept)));
    }

    /** Sur l'image: toute la ligne est blanchie, ou le seul numero quand la ligne porte aussi un montant. */
    public function testTheLoyaltyCardNumberIsWhiteOnTheImage(): void
    {
        $folder = sys_get_temp_dir() . '/fidelite_' . bin2hex(random_bytes(4));
        mkdir($folder);
        try {
            $rows = [[1, 20, 20, 'Carte'], [1, 120, 20, 'Waaoh'], [1, 220, 20, '12345678'], [2, 20, 80, 'Waaoh'], [2, 120, 80, '12345678'], [2, 320, 80, '1,50'], [3, 20, 140, 'PAIN'], [3, 320, 140, '1,20'], [4, 20, 180, 'Ticket'], [4, 120, 180, 'TOTAL'], [4, 220, 180, 'Merci'], [4, 320, 180, 'visite'], [4, 20, 180, 'client']];
            file_put_contents($folder . '/mots.tsv', implode("\n", array_map(static fn (array $row): string => implode("\t", [5, 1, 1, 1, $row[0], 1, $row[1], $row[2], 80, 20, 90, $row[3]]), $rows)) . "\n");
            $windows = \DIRECTORY_SEPARATOR === '\\';
            $program = $folder . ($windows ? '/lecteur.bat' : '/lecteur.sh');
            file_put_contents($program, $windows ? "@type \"%~dp0mots.tsv\"\r\n" : "#!/bin/sh\ncat \"$(dirname \"$0\")/mots.tsv\"\n");
            chmod($program, 0755);
            $image = imagecreatetruecolor(420, 200);
            self::assertNotFalse($image);
            imagefill($image, 0, 0, (int) imagecolorallocate($image, 0, 0, 0));
            imagepng($image, $folder . '/ticket.png');

            $extractor = new ImageTextExtractor($program, 'fra');
            $strips = (new CourseReceiptImageMasker($extractor, new PdfTextExtractor($extractor, ''), new CourseReceiptRedactor()))->maskedImages($folder . '/ticket.png', 'image/png', 'png')['images'];
            self::assertCount(1, $strips);
            $masked = imagecreatefromstring((string) base64_decode($strips[0]['data'], true));
            self::assertNotFalse($masked);
            $white = static fn (int $x, int $y): bool => (imagecolorat($masked, $x, $y) & 0xFF) > 200;
            self::assertSame([true, true, true], [$white(60, 30), $white(160, 30), $white(260, 30)]);
            self::assertSame([false, true, false], [$white(60, 90), $white(160, 90), $white(360, 90)]);
            self::assertSame([false, false], [$white(60, 150), $white(360, 150)]);
        } finally {
            array_map('unlink', glob($folder . '/*') ?: []);
            rmdir($folder);
        }
    }

    public function testClaudeReadingBecomesAParsedReceiptAndTheCallIsCounted(): void
    {
        $response = [
            'store_name' => 'Auchan Exempleville', 'chain' => 'Auchan', 'country' => 'FR', 'purchase_date' => '2026-11-07', 'total_to_pay' => 8.84,
            'lines' => [
                ['label' => 'CAROLA BLEUE EAU M', 'kind' => 'product', 'quantity' => 1, 'unit' => 'piece', 'unit_price' => 2.75, 'line_total' => 2.75, 'discount' => 0, 'barcode' => null],
                ['label' => 'SODASTREAM LI', 'kind' => 'product', 'quantity' => 1, 'unit' => 'piece', 'unit_price' => 5.99, 'line_total' => 5.99, 'discount' => 1.0, 'barcode' => '3661234567890'],
                ['label' => 'Consigne', 'kind' => 'deposit', 'quantity' => 2, 'unit' => 'piece', 'unit_price' => null, 'line_total' => 0.5, 'discount' => 0, 'barcode' => null],
                ['label' => 'Arrondi', 'kind' => 'adjustment', 'quantity' => 1, 'unit' => 'piece', 'unit_price' => null, 'line_total' => 0.6, 'discount' => 0, 'barcode' => null],
            ],
            'payments' => [['label' => 'CARTE BANCAIRE', 'kind' => 'card', 'amount' => 8.84]],
            'notes' => 'Une ligne masquée ignorée.',
        ];
        $client = new class($response) implements CourseAiClientInterface {
            /** @var list<array<string, mixed>> */
            public array $calls = [];

            /** @param array<string, mixed> $response */
            public function __construct(private readonly array $response, public string $stopReason = 'end_turn')
            {
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function send(string $model, string $system, string $instruction, array $images, array $schema, int $maxTokens = 16000): array
            {
                $this->calls[] = ['model' => $model, 'instruction' => $instruction, 'images' => count($images), 'schema' => $schema];

                return ['json' => json_encode($this->response) ?: null, 'model' => $model, 'stopReason' => $this->stopReason, 'inputTokens' => 7000, 'outputTokens' => 1200];
            }
        };
        /** @var list<CourseAiUsage> $usages */
        $usages = [];
        $reader = $this->reader($client, $usages, true);
        $user = new User();

        $receipt = $reader->read($user, null, "AUCHAN\nVous avez été accueilli par PRENOM\n*CAROLA BLEUE EAU M.. 2,75\nTOTAL 8,84 EUR\nCARTE BANCAIRE 8,84", null, '', '', CourseAiUsage::TRIGGER_AUTO);

        self::assertSame(['claude:claude-opus-5-6', 'Auchan Exempleville', '2026-11-07', 8.84, true], [$receipt->format, $receipt->storeNameGuess, $receipt->date?->format('Y-m-d'), $receipt->total, $receipt->balanced()]);
        self::assertSame([5.99, 1.0, '3661234567890'], [$receipt->lines[1]->lineTotal, $receipt->lines[1]->discount, $receipt->lines[1]->barcode]);
        self::assertSame([CourseReceiptLine::KIND_DEPOSIT, CourseReceiptLine::KIND_ADJUSTMENT], [$receipt->lines[2]->kind, $receipt->lines[3]->kind]);
        self::assertSame(CourseParsedPayment::KIND_CARD, $receipt->payments[0]->kind);
        self::assertSame(['Remarque de Claude : Une ligne masquée ignorée.'], $receipt->warnings);
        // Le texte envoye ne porte pas le nom du caissier.
        self::assertStringNotContainsString('PRENOM', $client->calls[0]['instruction']);
        self::assertStringContainsString('CAROLA BLEUE', $client->calls[0]['instruction']);
        // 7000 jetons a 4 $ et 1200 a 20 $ par million: 0,052 $.
        self::assertSame([CourseAiUsage::STATUS_OK, 7000, 1200, 0.052, CourseAiUsage::TRIGGER_AUTO], [$usages[0]->getStatus(), $usages[0]->getInputTokens(), $usages[0]->getOutputTokens(), $usages[0]->getEstimatedCost(), $usages[0]->getTrigger()]);
        $reader->markAdopted();
        self::assertTrue($usages[0]->isAdopted());

        // Lecture automatique: tant que le budget du compte est ouvert, plus du tout quand il est ferme ou epuise.
        self::assertTrue($reader->canReadAutomatically($user));
        self::assertFalse($this->reader($client, $usages, false)->canReadAutomatically($user));

        // Un refus est compte et signale, la lecture locale est alors gardee par l'appelant.
        $client->stopReason = 'refusal';
        try {
            $reader->read($user, null, "MAGASIN EXEMPLE\nPAIN 1,00\nTOTAL A PAYER 1,00 EUR", null, '', '', CourseAiUsage::TRIGGER_MANUAL);
            self::fail('Un refus doit lever une erreur lisible.');
        } catch (CourseAiException $exception) {
            self::assertStringContainsString('décliné', $exception->getMessage());
        }
        self::assertSame(CourseAiUsage::STATUS_REFUSED, $usages[1]->getStatus());
    }

    public function testContentIsReadFromALabelAndAPriceIsBroughtBackToTheKilo(): void
    {
        self::assertSame(['quantity' => 250.0, 'unit' => CourseProduct::UNIT_G], CourseContentParser::parse('PRESIDENT EMMENTAL PLAQUE 250G'));
        self::assertSame(['quantity' => 1.5, 'unit' => CourseProduct::UNIT_KG], CourseContentParser::parse('Pomme de terre 1,5kg'));
        self::assertSame(['quantity' => 700.0, 'unit' => CourseProduct::UNIT_ML], CourseContentParser::parse('SIROP MENTHE 70CL'));
        self::assertSame(['quantity' => 6.9, 'unit' => CourseProduct::UNIT_L], CourseContentParser::parse('EAU MINER.GAZ 6X1.15L'));
        self::assertSame(['quantity' => 2000.0, 'unit' => CourseProduct::UNIT_G], CourseContentParser::parse('Yaourt nature 16x125g'));
        self::assertSame(['quantity' => 10.0, 'unit' => CourseProduct::UNIT_PIECE], CourseContentParser::parse('KNACKS U X10'));
        // La contenance puis le nombre: le total est leur produit, pour les volumes comme pour les poids.
        self::assertSame(['quantity' => 1980.0, 'unit' => CourseProduct::UNIT_ML], CourseContentParser::parse('COCA 33CL X6'));
        self::assertSame(['quantity' => 1980.0, 'unit' => CourseProduct::UNIT_ML], CourseContentParser::parse('COCA 6*33CL'));
        self::assertSame(['quantity' => 500.0, 'unit' => CourseProduct::UNIT_G], CourseContentParser::parse('YAOURT NATURE 125G X4'));
        self::assertSame(['quantity' => 9.0, 'unit' => CourseProduct::UNIT_L], CourseContentParser::parse('EAU 1,5 L x 6'));
        // Le nombre puis le poids: le poids ecrit est deja celui du lot.
        self::assertSame(['quantity' => 900.0, 'unit' => CourseProduct::UNIT_G], CourseContentParser::parse('PRINCE CHOCOLAT LU X3 900G'));
        self::assertSame(['quantity' => 350.0, 'unit' => CourseProduct::UNIT_G], CourseContentParser::parse('KNACKS U X10 350G'));
        self::assertSame(['quantity' => 420.0, 'unit' => CourseProduct::UNIT_G], CourseContentParser::parse('MAIS DOUX U BOITE 3 X 1/4 420G'));
        self::assertSame(['quantity' => 500.0, 'unit' => CourseProduct::UNIT_G], CourseContentParser::parse('FARINE 500G XTRA FINE'));
        self::assertNull(CourseContentParser::parse('LAITUE ICEBERG'));
        // Un contenu et son supplement: le contenu final, quand le calcul le confirme.
        self::assertSame(['quantity' => 750.0, 'unit' => CourseProduct::UNIT_G], CourseContentParser::parse('PROMO 500G +50% 750G'));
        self::assertNotSame(750.0, CourseContentParser::parse('PROMO 500G +20% 750G')['quantity'] ?? null);
        // Un nombre seul colle a la contenance: lot dont le « x » a disparu du ticket, contenance incertaine donc non
        // lue.
        self::assertNull(CourseContentParser::parse('EAU MINER.GAZ.ST YORRE 6 1,15L'));
        // Un total qui n'est pas sur n'est pas lu: deux contenus ajoutes, deux multiplicateurs, une barre, « 1 500 g ».
        foreach (['500 g + 100 g gratuit', '2 L + 0,5 L', '6 x 4 x 125g', '2 x 5 x 20 g', '2 x (6 x 33cl)', 'COCA 6X33CL X2', '6/33cl', 'CREME 1/2L', 'FARINE 1 500 G'] as $unsure) {
            self::assertNull(CourseContentParser::parse($unsure), $unsure);
        }
        self::assertSame(['quantity' => 1.5, 'unit' => CourseProduct::UNIT_KG], CourseContentParser::parse('POMMES 1kg500'));
        self::assertSame(['quantity' => 1.5, 'unit' => CourseProduct::UNIT_KG], CourseContentParser::parse('POMMES 1 kg 500 g'));
        self::assertSame(['quantity' => 400.0, 'unit' => CourseProduct::UNIT_G], CourseContentParser::parse('PIZZA 4 FROMAGES 400G'));
        // Une fiche d'Open Food Facts: « 1 500 g » y est un seul nombre, et un nombre de choses ne donne pas le total.
        self::assertSame(['quantity' => 1500.0, 'unit' => CourseProduct::UNIT_G], CourseContentParser::parseRecord('1 500 g'));
        self::assertSame(['quantity' => 1250.0, 'unit' => CourseProduct::UNIT_ML], CourseContentParser::parseRecord("1\u{202F}250 ml"));
        self::assertSame(['quantity' => 1980.0, 'unit' => CourseProduct::UNIT_ML], CourseContentParser::parseRecord('6 x 33 cl'));
        self::assertSame(['quantity' => 500.0, 'unit' => CourseProduct::UNIT_G], CourseContentParser::parseRecord('500 g e'));
        self::assertSame(['quantity' => 500.0, 'unit' => CourseProduct::UNIT_G], CourseContentParser::parseRecord('500 g (2 x 250 g)'));
        foreach (['6 canettes 33 cl', '6 pack 330 ml', '2 paquets 250g', '4 pots 125g', '6 bouteilles de 1,5 L', '4 pots x 125 g'] as $each) {
            self::assertNull(CourseContentParser::parseRecord($each), $each);
        }
        self::assertSame(['quantity' => 6.9, 'unit' => CourseProduct::UNIT_L], CourseContentParser::parse('EAU MINER.GAZ.ST YORRE 6X1,15L'));
        self::assertSame(['quantity' => 1.0, 'unit' => CourseProduct::UNIT_L], CourseContentParser::parse('LAIT 1/2 1L'));
        self::assertSame(['quantity' => 1.0, 'unit' => CourseProduct::UNIT_KG], CourseContentParser::parse('FARINE T55 1 kg'));
        // En grammes et en millilitres, un point suivi de trois chiffres separe les milliers.
        self::assertSame(['quantity' => 1000.0, 'unit' => CourseProduct::UNIT_G], CourseContentParser::parse('FARINE T55 1.000 G'));
        self::assertSame(['quantity' => 1500.0, 'unit' => CourseProduct::UNIT_ML], CourseContentParser::parse('EAU 1.500ML'));
        self::assertSame(['quantity' => 1.5, 'unit' => CourseProduct::UNIT_KG], CourseContentParser::parse('POMMES 1.500 KG'));
        self::assertSame(['quantity' => 1.25, 'unit' => CourseProduct::UNIT_L], CourseContentParser::parse('COLA 1.25L'));
        self::assertSame(['quantity' => 0.5, 'unit' => CourseProduct::UNIT_G], CourseContentParser::parse('SAFRAN 0.500 G'));

        // Une remise plus grande que la ligne ne donne jamais un prix paye negatif.
        self::assertSame(0.0, \App\Service\Course\CoursePriceObservationWriter::ticketPrice(1, '1.00', '1.00', '1.50')['paid'] ?? null);
        self::assertSame(0.0, \App\Service\Course\CoursePriceObservationWriter::ticketPrice(1, '1.00', '1.00', '1.50')['paidUnitPrice'] ?? null);
        self::assertSame(['quantity' => 2.0, 'unitPrice' => 1.5, 'paidUnitPrice' => 1.25, 'discounted' => true, 'total' => 3.0, 'paid' => 2.5], \App\Service\Course\CoursePriceObservationWriter::ticketPrice(2, '1.50', '3.00', '0.50'));

        // 1,49 le paquet de 350 g: 4,2571 le kilo.
        self::assertSame(['price' => 4.2571, 'unit' => CourseProduct::UNIT_KG], CourseUnits::reference(1.49, CourseProduct::UNIT_PIECE, ['quantity' => 350.0, 'unit' => CourseProduct::UNIT_G]));
        self::assertSame(['price' => 12.95, 'unit' => CourseProduct::UNIT_KG], CourseUnits::reference(12.95, CourseProduct::UNIT_KG, null));
        self::assertSame(['price' => 4.5714, 'unit' => CourseProduct::UNIT_L], CourseUnits::reference(3.2, CourseProduct::UNIT_PIECE, ['quantity' => 700.0, 'unit' => CourseProduct::UNIT_ML]));
        // Sans contenance, ou pour un lot de pieces, un prix a la piece ne se ramene pas au kilo.
        self::assertNull(CourseUnits::reference(1.49, CourseProduct::UNIT_PIECE, null));
        self::assertNull(CourseUnits::reference(1.49, CourseProduct::UNIT_PIECE, ['quantity' => 10.0, 'unit' => CourseProduct::UNIT_PIECE]));
        self::assertSame(['250 g', 'lot de 10', ''], [CourseUnits::content(250, CourseProduct::UNIT_G), CourseUnits::content(10, CourseProduct::UNIT_PIECE), CourseUnits::content(null, null)]);
    }

    /**
     * @param list<CourseAiUsage> $usages appels enregistres, remplis au fil des lectures
     */
    private function reader(CourseAiClientInterface $client, array &$usages, bool $budgetOpen): CourseAiReader
    {
        $settingsRepository = $this->createMock(CourseSettingsRepository::class);
        $settingsRepository->method('forUser')->willReturn(new CourseSettings());
        $usageRepository = $this->createMock(CourseAiUsageRepository::class);
        $usageRepository->method('monthSummary')->willReturn(['calls' => 0, 'auto' => 0, 'inputTokens' => 0, 'outputTokens' => 0, 'cost' => 0.0]);
        // Le budget est simule: la reservation rend la ligne de suivi que la lecture remplit.
        $budget = $this->createMock(CourseAiBudget::class);
        $budget->method('isOpen')->willReturn($budgetOpen);
        $budget->method('reserve')->willReturnCallback(static function (User $user, string $model, string $purpose, string $trigger) use (&$usages): CourseAiUsage {
            $usage = (new CourseAiUsage())->setUser($user)->setModel($model)->setPurpose($purpose)->setTrigger($trigger)->setStatus(CourseAiUsage::STATUS_RESERVED);
            $usages[] = $usage;

            return $usage;
        });
        $redactor = new CourseReceiptRedactor();
        $image = new ImageTextExtractor('tesseract', 'fra');

        return new CourseAiReader($client, $redactor, new CourseReceiptImageMasker($image, new PdfTextExtractor($image, ''), $redactor), $settingsRepository, $usageRepository, $budget);
    }

    /**
     * Le contenu tel que l'ecrivent les fiches produit, et ce qui en est lu; null: le total n'est pas certain.
     *
     * @return iterable<string, array{string, array{float, string}|null}>
     */
    public static function recordQuantities(): iterable
    {
        $cases = [
            '500 g' => [500.0, 'g'],
            '1 kg' => [1.0, 'kg'],
            '1,5 L' => [1.5, 'l'],
            '33 cl' => [330.0, 'ml'],
            '6 x 33 cl' => [1980.0, 'ml'],
            '6x1,5L' => [9.0, 'l'],
            '4 x 125 g' => [500.0, 'g'],
            '500 g (4 x 125 g)' => [500.0, 'g'],
            '4 x 125 g (500 g)' => [500.0, 'g'],
            '500g (2x250g)' => [500.0, 'g'],
            '1.5 kg e' => [1.5, 'kg'],
            '250 g ℮' => [250.0, 'g'],
            '1 l' => [1.0, 'l'],
            // Deux totaux differents: aucun n'est retenu.
            '1 l (6 x 1l)' => null,
            '500 g / 750 g' => null,
            '400 g (240 g égoutté)' => [400.0, 'g'],
            '500 g +50% 750 g' => [750.0, 'g'],
            '75 cl' => [750.0, 'ml'],
            '0.75 L' => [0.75, 'l'],
            '1000 ml' => [1000.0, 'ml'],
            '1 000 g' => [1000.0, 'g'],
            '1,000 g' => [1000.0, 'g'],
            '1.000 kg' => [1.0, 'kg'],
            '330ml' => [330.0, 'ml'],
            '12 oeufs' => null,
            '6 œufs' => null,
            'x 12' => [12.0, 'piece'],
            '10 pièces' => null,
            '8 x 25 cl' => [2000.0, 'ml'],
            '8 X 200 ml' => [1600.0, 'ml'],
            '2,5 kg' => [2.5, 'kg'],
            '300 g / 6 tranches' => [300.0, 'g'],
            '6 tranches - 300 g' => [300.0, 'g'],
            '6 tranches 240 g' => null,
            '4 pots de 125 g' => null,
            '150 g + 50 g gratuit' => null,
            '400 g (égoutté 240 g)' => [400.0, 'g'],
            'Poids net : 400 g, égoutté : 240 g' => [400.0, 'g'],
            '265 g (net égoutté)' => [265.0, 'g'],
            '500 grammes' => [500.0, 'g'],
            '1 litre' => [1.0, 'l'],
            '1 Liter' => [1.0, 'l'],
            '1,5 litres' => [1.5, 'l'],
            '100 G' => [100.0, 'g'],
            '500 gr' => [500.0, 'g'],
            '200 mL' => [200.0, 'ml'],
            '20 dl' => [2000.0, 'ml'],
            '5 dl' => [500.0, 'ml'],
            '16 oz (453 g)' => [453.0, 'g'],
            '16 oz' => null,
            '1 lb 453 g' => null,
            '12 fl oz (355 ml)' => [355.0, 'ml'],
            '2 x 100 g e' => [200.0, 'g'],
            '3 x 80 g (240 g)' => [240.0, 'g'],
            '20 sachets, 40 g' => [40.0, 'g'],
            '25 sachets 50 g' => null,
            '20 x 2 g' => [40.0, 'g'],
            '450 g - 18 biscuits' => [450.0, 'g'],
            '1kg500' => [1.5, 'kg'],
            '3 kg 500' => [3.5, 'kg'],
            '6 * 50 cl' => [3000.0, 'ml'],
            '50 cl x 6' => [3000.0, 'ml'],
            '70cl' => [700.0, 'ml'],
            '2 L' => [2.0, 'l'],
            '1.75 l' => [1.75, 'l'],
            '6 bouteilles de 1,5 L' => null,
            'pack de 6 x 1 L' => [6.0, 'l'],
            '1 500 g' => [1500.0, 'g'],
            '2 500 g' => [2500.0, 'g'],
            '2 000 ml' => [2000.0, 'ml'],
            '12 000 ml' => [12000.0, 'ml'],
            '0,5kg' => [0.5, 'kg'],
            '500g+20% gratuit' => [500.0, 'g'],
            '600 g dont 100 g gratuit' => [600.0, 'g'],
            '24 capsules (125 g)' => [125.0, 'g'],
            '120 g (12 x 10 g)' => [120.0, 'g'],
            '4 × 100 g' => [400.0, 'g'],
            '2x4x100 g' => null,
            '40 lavages 2 L' => null,
            '2 l - 40 lavages' => [2.0, 'l'],
            '3 x 200 ml, 600 ml' => [600.0, 'ml'],
            '1/2 l' => null,
            '250 g, 10 tranches' => [250.0, 'g'],
            '4x(2x100g)' => null,
            '5000 mg' => [5.0, 'g'],
            '10000 g' => [10000.0, 'g'],
            '12500 ml' => [12500.0, 'ml'],
            '.5 L' => [0.5, 'l'],
            '1.234 kg' => [1.234, 'kg'],
            '1.5L (6 x 25 cl)' => [1500.0, 'ml'],
            '6 x 25cl = 1.5L' => [1500.0, 'ml'],
            '2×(4×30 g)' => null,
            'Net 0,250 kg' => [0.25, 'kg'],
            '3x330 ml (3x33cl)' => [990.0, 'ml'],
            // Un lot dont le signe manque: rien n'est lu.
            '4 125 g' => null,
        ];
        foreach ($cases as $written => $expected) {
            yield (string) $written => [(string) $written, $expected];
        }
    }

    /**
     * @dataProvider recordQuantities
     *
     * @param array{float, string}|null $expected
     */
    public function testARecordQuantityIsReadOrLeftUnread(string $written, ?array $expected): void
    {
        $read = CourseContentParser::parseRecord($written);
        self::assertSame($expected, $read !== null ? [$read['quantity'], $read['unit']] : null);
    }

    public function testALabelWithAPackAndAnotherTotalGivesNothing(): void
    {
        foreach (['EAU 1L 6X1L', 'EAU 6X1L 1L', 'YAOURT 125G 4X125G'] as $label) {
            self::assertSame([null, null], [CourseContentParser::parse($label), CourseContentParser::units($label)], $label);
        }
        // Le meme total ecrit deux fois, et deux tailles sans lot, se lisent.
        self::assertSame([['quantity' => 6.0, 'unit' => 'l'], 6.0], [CourseContentParser::parse('EAU 6X1L 6L'), CourseContentParser::units('EAU 6X1L 6L')]);
        self::assertSame(['quantity' => 175.0, 'unit' => 'g'], CourseContentParser::parse('BONBONS 175G 1,99 BONBONS 300G'));
    }

    public function testACommaBeforeThreeDigitsSeparatesThousandsInGramsAndMillilitres(): void
    {
        self::assertSame(['quantity' => 1000.0, 'unit' => CourseProduct::UNIT_G], CourseContentParser::parse('FARINE T55 1,000 G'));
        self::assertSame(['quantity' => 1500.0, 'unit' => CourseProduct::UNIT_ML], CourseContentParser::parse('EAU 1,500ML'));
        self::assertSame(['quantity' => 1.5, 'unit' => CourseProduct::UNIT_KG], CourseContentParser::parse('POMMES 1,500 KG'));
    }
}
