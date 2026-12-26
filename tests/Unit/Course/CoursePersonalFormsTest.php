<?php

namespace App\Tests\Unit\Course;

use App\Service\Course\Ai\CourseReceiptRedactor;
use PHPUnit\Framework\TestCase;

/** Formes personnelles inventees d'un ticket, francaises et allemandes: aucune ne reste dans le texte envoye. */
final class CoursePersonalFormsTest extends TestCase
{
    private const FORMS = [
'Client : Jean DUPONTEL','M. Jean DUPONTEL','Mme DUPONTEL','M DUPONTEL JEAN','Nom DUPONTEL Prénom Jean','Nom : DUPONTEL','NOM DUPONTEL','Prénom : Jean','Titulaire : Jean DUPONTEL','Acheteur : Jean DUPONTEL','Pour : Jean DUPONTEL','A l\'attention de Jean DUPONTEL',
'Retrait : Jean DUPONTEL','Retrait par Jean DUPONTEL','Retiré par : DUPONTEL','Commande de Jean DUPONTEL','Commande n° 12345678 - Jean DUPONTEL','Commande passée par Jean DUPONTEL','Commandé par Jean DUPONTEL','Votre commande Jean DUPONTEL',
'Adresse de livraison : 12 rue des Dupontels','Adresse de livraison : 12 rue des Dupontels 67000 Dupontelville','Adresse : 12 rue des Dupontels','Livraison : 12 rue des Dupontels','Livraison au 12 rue des Dupontels','Livré à : 12 rue des Dupontels','Adresse de facturation : 12, rue des Dupontels','Adresse client : 12 rue des Dupontels','Adresse du client : 12 rue des Dupontels','Facturé à : 12 rue des Dupontels',
"Adresse de livraison :\n12 rue des Dupontels\n67000 Dupontelville","Livraison à :\nJean DUPONTEL\n12 rue des Dupontels\n67000 Dupontelville","Client :\nDUPONTEL\n12 rue des Dupontels\n67000 Dupontelville","Client\nJean DUPONTEL\nAppartement 4 Dupontel\n12 rue des Dupontels\nBatiment B\n67000 Dupontelville",
'Assuré : Jean DUPONTEL','Patient : Jean DUPONTEL','Utilisateur : Jean DUPONTEL','Membre : Jean DUPONTEL','Votre conseiller Jean DUPONTEL','Bonjour Jean DUPONTEL','Bonjour Jean,','Merci Jean DUPONTEL','Merci Jean !','A bientôt Jean DUPONTEL','Au revoir Jean DUPONTEL','Cher Jean DUPONTEL','Carte de fidélité Jean DUPONTEL','Carte fidélité de Jean DUPONTEL','Fidélité DUPONTEL Jean','Compte client Jean DUPONTEL','Compte : Jean DUPONTEL','Bienvenue Jean DUPONTEL','Jean, vous avez cumulé 12 points','DUPONTEL JEAN 12 points',
'Date de naissance : 12/03/1980','Né le 12/03/1980 DUPONTEL','Immatriculation : AB-123-DUPONTEL','Votre caissière Marie-Dupontel vous remercie','Caissier(e) : DUPONTEL','Caissier(ère) : DUPONTEL','Vendeur(se) : DUPONTEL','Encaissé par DUPONTEL','Employé : DUPONTEL','Hôte de caisse : DUPONTEL','Vous avez été servi par DUPONTEL','Accueilli par DUPONTEL','DUPONTEL vous a accueilli','Signature : Jean DUPONTEL','Signature DUPONTEL',
'Kunde: Hans DUPONTEL','Herr DUPONTEL','Frau Anna DUPONTEL','Kundenname: DUPONTEL','Käufer: Hans DUPONTEL','Besteller: Hans DUPONTEL','Rechnungsempfänger: Hans DUPONTEL','Empfänger: Hans DUPONTEL','Lieferadresse: Dupontelstr. 5','Lieferadresse: 12 Dupontelweg','Rechnung an: Hans DUPONTEL','Lieferung an Hans DUPONTEL','Abholung durch Hans DUPONTEL','Abholer: Hans DUPONTEL','Familie DUPONTEL','Hallo Hans DUPONTEL','Danke Hans DUPONTEL','Vielen Dank, Hans DUPONTEL','Willkommen Hans DUPONTEL','Karteninhaber: Hans DUPONTEL','Mitglied: Hans DUPONTEL','Name: Hans DUPONTEL','Geburtsdatum 12.03.1980 DUPONTEL','Es bediente Sie DUPONTEL','Es bediente Sie: Frau DUPONTEL','Ihr Kassierer: DUPONTEL','Ihr Verkäufer DUPONTEL','Bed.: DUPONTEL','Sie wurden bedient von DUPONTEL','Kassierer/in: DUPONTEL','Adresse: Dupontelstr. 5','An: Hans DUPONTEL','z.Hd. Hans DUPONTEL',
'jean.dupontel@exemple.fr','E-mail : jean.dupontel@exemple.fr','Mail client jean dupontel@exemple.fr','www.dupontel.fr/jean',
    ];

    /** Devant un prix, une civilite ou « Signature » sans deux-points ouvre un libelle d'article (« MR PROPRE 2,49 »). */
    private const ARTICLES_WITH_A_PRICE = ['M. Jean DUPONTEL', 'Mme DUPONTEL', 'M DUPONTEL JEAN', 'Herr DUPONTEL', 'Frau Anna DUPONTEL', 'Signature DUPONTEL'];
    /** L'adresse d'un site est celle du magasin. */
    private const SITE = 'www.dupontel.fr/jean';
    private const HEADER = "LIDL\n5 rue du Commerce\n67000 Exempleville";
    private const FOOTER = "LAIT DEMI ECREME 1L 1,05 B\nTOTAL 1,05\nCARTE 1,05\nMerci de votre visite";

    /** @return iterable<string, array{string, bool}> */
    public static function forms(): iterable
    {
        $variants = [
            'brut' => static fn (string $form): string => $form,
            'capitales' => static fn (string $form): string => mb_strtoupper($form),
            'retrait' => static fn (string $form): string => '   ' . str_replace("\n", "\n   ", $form),
            'etoile' => static fn (string $form): string => '* ' . $form,
            'prix' => static fn (string $form): string => $form . ' 0,00',
        ];
        foreach (self::FORMS as $form) {
            foreach ($variants as $name => $variant) {
                yield $form . ' (' . $name . ')' => [$variant($form), $form === self::SITE || ($name === 'prix' && in_array($form, self::ARTICLES_WITH_A_PRICE, true))];
            }
        }
    }

    /** @dataProvider forms */
    public function testAPersonalFormDoesNotLeave(string $form, bool $kept): void
    {
        $text = (new CourseReceiptRedactor())->clean(self::HEADER . "\n" . $form . "\n" . self::FOOTER);
        self::assertStringStartsWith(self::HEADER . "\n", $text);
        self::assertStringEndsWith("\n" . self::FOOTER, $text);
        self::assertSame($kept, preg_match('/dupontel|AB-123|12[\/.]03[\/.]1980|\bjean\b|\bhans\b|\banna\b|\b12,? rue\b/iu', $text) === 1, $text);
    }

    /** Des articles imprimes sous « Carte bancaire » partent; un recu de carte ne part pas, meme avec un montant au milieu. */
    public function testTheCardBlockEndsWhereTheArticlesStart(): void
    {
        $redactor = new CourseReceiptRedactor();
        $items = "LAMPE BUREAU 24,90 A\n2 x 12,45\nABAT JOUR 12,50 € (B)\nAMPOULE LED 6,60 20%";
        $clean = $redactor->clean("BOUTIQUE EXEMPLE\nCARTE BANCAIRE\nDesignation Montant\n" . $items . "\nTotal TTC 48,00");
        self::assertSame("BOUTIQUE EXEMPLE\n" . $items . "\nTotal TTC 48,00", trim((string) preg_replace('/\n{2,}/', "\n", $clean)));

        foreach (["DUPONTEL JEAN 12,00", "DUPONTEL JEAN 12,00\n12 rue des Dupontels 12,00", "DUPONTEL JEAN 12,00\nMONTANT 12,00 EUR", "MONTANT 12,00\nDEBIT 12,00\nDUPONTEL JEAN", "Betrag 12,00\nBezahlt 12,00\nDUPONTEL JEAN"] as $slip) {
            $text = $redactor->clean("BOUTIQUE EXEMPLE\nPAIN 12,00\nTOTAL 12,00\nCARTE BANCAIRE\n" . $slip . "\nA0000000421010\nNo AUTO 123456\n4970 XXXX XXXX 1234\nTICKET CLIENT\nMerci");
            self::assertDoesNotMatchRegularExpression('/DUPONTEL|123456|A0000|4970/i', $text, $slip);
        }
    }

    /** L'adresse finit avec sa commune, ou au bout de trois lignes qui n'en sont pas: les articles qui suivent restent. */
    public function testTheAddressEndsBeforeTheArticles(): void
    {
        $redactor = new CourseReceiptRedactor();
        $articles = "12345 LAIT DEMI ECREME\n1,05\nPLACE DU MARCHE SOUPE 2,10\n54321 PAIN\n2 x 1,20 2,40\nAPPARTEMENT MINIATURE 9,90";
        foreach (["Adresse de livraison : 12 rue des Lilas 67000 VILLENEUVE", "Adresse de livraison :\n12 rue des Lilas\n67000 VILLENEUVE", "Client : WEBER\n12 rue des Lilas\nBâtiment B\n67000 VILLENEUVE", "Client :\nWEBER\n12 rue des Lilas\n67000 VILLENEUVE", "Lieferadresse:\nLindenstr. 4\n77694 KEHL"] as $block) {
            $text = $redactor->clean(self::HEADER . "\n" . $block . "\n" . $articles);
            self::assertStringEndsWith("\n" . $articles, $text, $block);
            self::assertDoesNotMatchRegularExpression('/lilas|linden|weber|villeneuve|kehl|bâtiment/iu', $text, $block);
        }
        // La commune d'une adresse ouverte part, meme avec un prix ou une quantite seule en dessous; l'adresse est alors finie.
        foreach (['Client : WEBER', 'Livraison : 12 rue des Lilas', "Client : WEBER\n12 rue des Lilas"] as $block) {
            foreach (['1,05', '2 x 1,20', '2 x'] as $below) {
                self::assertStringEndsWith("Exempleville\n" . $below . "\nPLACE DU MARCHE SOUPE 2,10\n54321 PAIN\n1,05", $redactor->clean(self::HEADER . "\n" . $block . "\n67000 VILLENEUVE\n" . $below . "\nPLACE DU MARCHE SOUPE 2,10\n54321 PAIN\n1,05"), $block);
            }
        }
        // Une commune lue, une rue ne peut plus appartenir a l'adresse.
        self::assertSame('RUE DES SAVEURS', $redactor->clean("Client : WEBER\n12 rue des Lilas\n67000 VILLENEUVE\nRUE DES SAVEURS"));
        // Un mot dont le prix est seul sur la ligne suivante est un article, sauf apres deux-points.
        foreach (["CLIENT\nBANANES\n1,20", "CLIENT\nVISA"] as $kept) {
            self::assertSame($kept, $redactor->clean($kept));
        }
        foreach (['1,20', '2 x 1,20', '2 x'] as $below) {
            self::assertSame("Client :\n" . $below, $redactor->clean("Client :\nWEBER\n" . $below));
        }
        // Sans prix, la ligne sous « Client » est sa reponse, meme d'un seul mot.
        self::assertSame("CLIENT\nPOMMES 1,20", $redactor->clean("CLIENT\nWEBER\nPOMMES 1,20"));
    }

    /** Un nom devant une cagnotte, un numero d'adherent avec une lettre, « (0)6 », un code postal mal lu sous un nom. */
    public function testTheRareFormsDoNotLeave(): void
    {
        $redactor = new CourseReceiptRedactor();
        foreach (['Anne WEBER cagnotte 3,20' => '[nom masqué] cagnotte 3,20', 'Adhérent n° A4581' => '', 'Carte fidélité n° A4581' => '', "Client :\nA. WEBER\n8 rue des Lilas\n67/71/70 VILLENEUVE" => 'Client :'] as $line => $left) {
            self::assertSame(self::HEADER . "\n" . ($left !== '' ? $left . "\n" : '') . 'POMMES 1,20', $redactor->clean(self::HEADER . "\n" . $line . "\nPOMMES 1,20"), $line);
        }
        self::assertDoesNotMatchRegularExpression('/12 34 56/', $redactor->clean("(0)6 12 34 56 78\nPOMMES 1,20"));
        // Une date a cote d'une commune, sous « Date de commande : », reste.
        self::assertStringContainsString('27/09/2026', $redactor->clean(self::HEADER . "\nDate de commande :\n67000 VILLENEUVE FRA 27/09/2026\nPOMMES 1,20"));
        self::assertStringContainsString("Solde cagnotte 3,20\nCB 12,00", $redactor->clean("Solde cagnotte 3,20\nCB 12,00"));
    }

    /** L'en-tete du magasin reste, meme annonce par « Adresse », et sous un titre de facture. */
    public function testTheShopHeaderStays(): void
    {
        $redactor = new CourseReceiptRedactor();
        foreach (["SUPER U\nAdresse : 5 rue du Commerce\n67000 EXEMPLEVILLE", "SUPER U\nAdresse :\n5 rue du Commerce\n67000 EXEMPLEVILLE", "RECHNUNG\nLIDL\nRheinstr. 5\n77694 KEHL", "TICKET CLIENT\nLIDL\n5 rue du Commerce\n67000 EXEMPLEVILLE", "CLIENT\n5 rue du Commerce\n67000 EXEMPLEVILLE", "BIENVENUE CHEZ LIDL\n5 rue du Commerce", "BIENVENUE SUPER U\n5 rue du Commerce", 'Retrait : Drive Exempleville', "Willkommen bei REWE\nRheinstr. 5"] as $header) {
            self::assertSame($header, $redactor->clean($header));
        }
    }

    /** Un nombre, une date ou un titre devant un mot d'annonce n'en font pas une ligne personnelle. */
    public function testNumberedArticlesStay(): void
    {
        $redactor = new CourseReceiptRedactor();
        foreach (['2 CLIENT ROI 2,49', '02/12/2026 14:32 CAISSE 4', '4 x LIVRAISON 5,00', '12345 CARTE POSTALE 2,10', "3 CARTES ANNIVERSAIRE\n4,50", '2 MERCI CHOCOLATS', "3 VIN DE PAYS\n4,50", 'TVA 5,5% 0,30', '02/12/2026 TOTAL : 12,50', '2 COLIS PIQUE NIQUE 4,50', 'Ticket n° 45 : 12,50', '20 % SUR VOTRE COMMANDE : 5,00', '2 Pour Bébé Lingettes 2,49', "CLIENT\nPetit Marin LU 2,49", 'Retrait : Drive Exempleville', 'Retrait : Carrefour Drive', 'Retrait : E. LECLERC'] as $line) {
            self::assertStringContainsString("\n" . $line . "\n", $redactor->clean(self::HEADER . "\n" . $line . "\n" . self::FOOTER), $line);
        }
    }

    /** Une ligne demesuree est retiree sans etre parcourue: deux millions de caracteres ne bloquent pas la lecture. */
    public function testAVeryLongLineIsRemovedAtOnce(): void
    {
        $redactor = new CourseReceiptRedactor();
        $start = hrtime(true);
        foreach (['Anne DUPONTEL ', 'a', '1 ', 'Client : ', '12,50 ', "- . "] as $piece) {
            $long = str_repeat($piece, intdiv(2_000_000, strlen($piece)));
            self::assertSame("LIDL\nPAIN 1,20", $redactor->clean("LIDL\n" . $long . "\nPAIN 1,20"), $piece);
            self::assertSame([false, true, false], array_map(static fn (mixed $flag): bool => (bool) $flag, $redactor->personalFlags(['LIDL', $long, 'PAIN 1,20'])), $piece);
        }
        self::assertLessThan(20.0, (hrtime(true) - $start) / 1e9);
    }

    public function testOrdinaryLinesStay(): void
    {
        $redactor = new CourseReceiptRedactor();
        foreach (['MR PROPRE 2,108', 'SIGNATURE CHOCOLAT NOIR 2,50', 'FAMILIE PACKUNG 3,99', 'Familie Packung', 'MERCI CHOCOLAT NOIR 3,20', 'Merci Finest Selection', 'MERCI !', 'Merci à vous !', 'VOTRE COMMANDE EST PRETE', 'Commande : Drive', 'COMMANDE DE 12 ARTICLES', 'CARTE FIDELITE CARREFOUR MARKET', 'FIDELITE REMISE IMMEDIATE', 'NOUVEAU SOLDE 12 points', 'SOLDE 12 points', 'Compte : 12,00', 'LIVRAISON 5,00', 'Livraison 12 articles', 'FACTURE 12345 DU 02/12/2026', 'Lieferung am Montag 12 Uhr', 'A BIENTOT DANS VOTRE MAGASIN', 'AU REVOIR ET MERCI', 'Merci de votre visite', 'Retrait : Magasin', 'NOM DE CODE JEU 12,90', 'POUR 2 ACHETES 1,20', 'POUR : 2 PERSONNES', 'GEBURTSTAG KERZEN 2,10', 'BED 90x200 99,00', 'M CHOCOLAT', 'CHER CLIENT', 'Mail : service', 'PORTE CLEFS 2,10', 'CLUB SANDWICH'] as $line) {
            self::assertStringContainsString("\n" . $line . "\n", $redactor->clean(self::HEADER . "\nPAIN 1,20\n" . $line . "\n" . self::FOOTER), $line);
        }
    }

    /** Sur un recu de carte, le nom du porteur suivi d'un montant, puis le service, ne sont pas des articles. */
    public function testACardholderLineWithAnAmountIsNotAnArticle(): void
    {
        $redactor = new CourseReceiptRedactor();
        foreach (["DUPONTEL JEAN 2,00\nSERVICE 0,20\nDUPONTEL JEAN\nCOMPTE 00012345678", "DUPONTEL JEAN 2,00\nSERVICE 0,20\nCOMPTE 00012345678", "DUPONTEL JEAN 2,00\nARRONDI SOLIDAIRE 0,20\nM JEAN DUPONTEL\nCOMPTE 00012345678", "ARRONDI SOLIDAIRE 0,20\nDUPONTEL JEAN 2,00\nDUPONTEL JEAN\nCOMPTE 00012345678"] as $slip) {
            $text = $redactor->clean("BOUTIQUE EXEMPLE\nCAFE 2,00\nTOTAL 2,00\nCARTE BANCAIRE\n" . $slip . "\nTICKET CLIENT\nMerci");
            self::assertDoesNotMatchRegularExpression('/DUPONTEL|00012345678/i', $text, $slip);
        }
        // Deux articles qui se suivent sous le moyen de paiement partent toujours.
        self::assertStringContainsString("SERVICE A CAFE 24,90\nLAMPE BUREAU 12,50\nABAT JOUR 9,00", $redactor->clean("BOUTIQUE EXEMPLE\nCARTE BANCAIRE\nSERVICE A CAFE 24,90\nLAMPE BUREAU 12,50\nABAT JOUR 9,00\nTotal TTC 46,40"));
    }
}
