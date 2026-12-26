<?php

namespace App\Tests\Unit\Course;

use App\Entity\CourseAiUsage;
use App\Entity\CourseReceipt;
use App\Entity\CourseSettings;
use App\Entity\CourseReceiptLine;
use App\Entity\User;
use App\Repository\CourseAiUsageRepository;
use App\Repository\CourseSettingsRepository;
use App\Service\Course\Ai\CourseAiBudget;
use App\Service\Course\Ai\CourseAiClientInterface;
use App\Service\Course\Ai\CourseAiReader;
use App\Service\Course\Ai\CourseReceiptImageMasker;
use App\Service\Course\Ai\CourseReceiptRedactor;
use App\Service\Course\CourseReceiptExtractorResolver;
use App\Service\Course\CourseReceiptFilePreparer;
use App\Service\Course\CourseStructuredRowReader;
use App\Service\Course\DocxTextExtractor;
use App\Service\Course\ImageTextExtractor;
use App\Service\Course\PdfTextExtractor;
use App\Service\Course\PlainTextExtractor;
use App\Service\Course\Reader\GenericReader;
use PHPUnit\Framework\TestCase;

/**
 * Garde-fous de la lecture des tickets: lignes personnelles en capitales, encodage des fichiers texte, total lu sous un
 * sous-total, montants a l'anglaise, date impossible, faux fichier HEIC, photo trop grande pour la memoire.
 *
 * Tous les textes sont inventes.
 */
final class CourseReadingSafeguardsTest extends TestCase
{
    public function testACustomerNameInCapitalsIsRemovedButAnArticleLineIsKept(): void
    {
        $clean = (new CourseReceiptRedactor())->clean(implode("\n", [
            'SUPER EXEMPLE',
            'MME PRENOM NOM',
            '12 RUE DE L\'EXEMPLE',
            '99000 EXEMPLEVILLE',
            'MR PROPRE CITRON 1L 2,49',
            'MADAME LOIK NATURE 150G 1,89 B',
            'TOTAL 4,38',
        ]));

        foreach (['PRENOM NOM', 'RUE DE L', 'EXEMPLEVILLE'] as $personal) {
            self::assertStringNotContainsString($personal, $clean);
        }
        // Une ligne qui finit par un prix est un article, meme si elle commence comme une civilite.
        foreach (['MR PROPRE CITRON 1L 2,49', 'MADAME LOIK NATURE 150G 1,89 B', 'TOTAL 4,38'] as $kept) {
            self::assertStringContainsString($kept, $clean);
        }
    }

    /** Un nom annonce par un mot d'adherent, de compte, de livraison, de facture ou de politesse part; son montant reste. */
    public function testANameAnnouncedByAMemberOrDeliveryWordIsHidden(): void
    {
        $redactor = new CourseReceiptRedactor();
        foreach (['Adhérent : Élodie WEBER', 'Adhérent Élodie Weber', 'Membre Élodie WEBER', 'Mitglied: Elodie WEBER', 'Compte de Elodie Weber', 'Carte de fidélité de Elodie WEBER', 'Livraison à : Elodie WEBER', 'Facturé à Elodie Weber', 'Retrait par : Elodie WEBER', 'Nom Prénom : WEBER Elodie', 'Porteur : Elodie WEBER', 'Bénéficiaire : WEBER', 'Bonjour Elodie,', 'Bonjour Elodie WEBER', 'Hallo Elodie!'] as $line) {
            self::assertDoesNotMatchRegularExpression('/[ée]lodie|weber/iu', $redactor->clean("MARCHE EXEMPLE\n" . $line . "\nPAIN 1,20\nTOTAL 1,20"), $line);
        }
        // Le nom et l'adresse sous l'annonce.
        foreach (['Livraison à :', 'Facturé à', 'Lieferadresse:'] as $line) {
            $text = $redactor->clean("PAIN 1,20\nTOTAL 1,20\n" . $line . "\nElodie Weber\n12 rue des Lilas\n67000 EXEMPLEVILLE\nA bientôt");
            self::assertDoesNotMatchRegularExpression('/elodie|lilas/i', $text, $line);
            self::assertStringContainsString('TOTAL 1,20', $text);
        }
        // Devant un montant: le nom seul est masque.
        foreach (['Compte de Elodie WEBER 12,40', 'Livraison à Elodie WEBER 12,40', 'Bonjour Elodie WEBER 12,40'] as $line) {
            $text = $redactor->clean("PAIN 1,20\n" . $line . "\nTOTAL 13,60");
            self::assertDoesNotMatchRegularExpression('/elodie|weber/i', $text, $line);
            self::assertStringContainsString('12,40', $text, $line);
        }
        foreach (['N° adhérent 2990123456789', 'Mitgliedsnummer 2990123456789', 'Carte adhérent 2990123456789'] as $line) {
            self::assertStringNotContainsString('2990123456789', $redactor->clean("PAIN 1,20\n" . $line . "\nTOTAL 1,20"), $line);
        }
        // Ce qui y ressemble sans nommer personne reste entier.
        foreach (['Livraison à domicile 4,90', 'Livraison à domicile', 'Bonjour et bienvenue', 'Bonjour printemps 3,20', 'FILM ADHERENT 3560070123456 2,10', 'CLUB SANDWICH 3,50', 'MEMBRE CLUB', 'LIVRAISON 5,00', 'Compte de base 2,00'] as $line) {
            self::assertStringContainsString($line, $redactor->clean("MARCHE EXEMPLE\nPAIN 1,20\n" . $line . "\nTOTAL 1,20"), $line);
        }
    }

    /** Visite, commande, conseiller, patient, anniversaire, signature et cagnotte: memes regles que « Adhérent ». */
    public function testANameBesideAVisitOrderOrSignatureWordIsHidden(): void
    {
        $redactor = new CourseReceiptRedactor();
        foreach (['Merci de votre visite Elodie WEBER', 'MERCI DE VOTRE VISITE ELODIE WEBER', 'Commande n° 88123 - Elodie Weber', 'N° de commande : A-88123 / WEBER Elodie', 'Votre conseiller : Elodie WEBER', 'Votre conseillère Elodie', 'Patient : Elodie WEBER', 'Patiente Elodie Weber', 'Joyeux anniversaire Elodie Weber !', 'Signature : Elodie WEBER', 'Signature du client : WEBER', "Signature :\nElodie Weber", 'Mme Elodie WEBER cagnotte'] as $line) {
            self::assertDoesNotMatchRegularExpression('/elodie|weber/i', $redactor->clean("MARCHE EXEMPLE\nPAIN 1,20\nTOTAL 1,20\n" . $line), $line);
        }
        // Devant un montant: le nom seul est masque.
        foreach (['Mme Elodie WEBER cagnotte 3,20', 'MME WEBER CAGNOTTE 3,20', 'Merci de votre visite Elodie WEBER 3,20', 'Commande n° 88123 - WEBER 3,20', 'Patient : WEBER 3,20', 'Signature Elodie WEBER 3,20'] as $line) {
            $text = $redactor->clean("PAIN 1,20\n" . $line . "\nTOTAL 4,40");
            self::assertDoesNotMatchRegularExpression('/elodie|weber/i', $text, $line);
            self::assertStringContainsString('3,20', $text, $line);
        }
        self::assertStringContainsString('[nom masqué] cagnotte 3,20', $redactor->clean('Mme Elodie WEBER cagnotte 3,20'));
        // Ce qui y ressemble sans nommer personne reste entier.
        foreach (['MR PROPRE 2,108', 'MR PROPRE 2,49', 'Merci de votre visite', 'MERCI DE VOTRE VISITE A BIENTOT', 'Merci de votre visite et à très bientôt', 'Merci de votre confiance', 'Commande 12 articles', 'Commande du 07/11/2026', 'COMMANDE 88123 3,20', 'SIGNATURE CHOCOLAT NOIR 2,50', 'JOYEUX ANNIVERSAIRE BOUGIE 2,50', 'Joyeux anniversaire !', 'PATIENT LAPIN PELUCHE 9,90', 'Signature électronique', 'Signature du client', 'Cagnotte 3,20'] as $line) {
            self::assertStringContainsString($line, $redactor->clean("MARCHE EXEMPLE\nPAIN 1,20\n" . $line . "\nTOTAL 1,20"), $line);
        }
    }

    /** Une civilite collee au nom, une annonce suivie de deux-points, un numero de commande. */
    public function testAnUnusualTitleOrAnnouncementIsHidden(): void
    {
        $redactor = new CourseReceiptRedactor();
        foreach (['M.WEBER ELODIE', 'M.WEBER', 'Mme. WEBER', 'MME.WEBER', 'Madame, WEBER', 'Mr.WEBER', 'Hr.WEBER', 'Bonjour M.WEBER', 'Livraison : Elodie WEBER', 'Facturation : Elodie WEBER', 'Expédition : Elodie WEBER', 'Lieferung: Elodie WEBER',
            'Destinataire : Elodie WEBER', 'Destinataire Elodie WEBER', 'Empfänger: Elodie WEBER', 'Fidelite : WEBER Elodie', 'Fidélité : Elodie WEBER', 'Carte fidélité WEBER Elodie', 'Carte de fidélité : ELODIE WEBER', 'Compte fidélité Elodie WEBER',
            'Cher client Elodie WEBER', 'Chère cliente, Elodie Weber', 'Lieber Kunde Elodie WEBER', "Livraison :\nElodie WEBER", "Destinataire :\nElodie WEBER"] as $line) {
            self::assertDoesNotMatchRegularExpression('/elodie|weber/i', $redactor->clean("MARCHE EXEMPLE\nPAIN 1,20\nTOTAL 1,20\n" . $line), $line);
        }
        foreach (['Livraison : Elodie WEBER 3,20', 'Destinataire : Elodie WEBER 3,20', 'MME.WEBER cagnotte 3,20'] as $line) {
            $text = $redactor->clean("PAIN 1,20\n" . $line . "\nTOTAL 4,40");
            self::assertDoesNotMatchRegularExpression('/elodie|weber/i', $text, $line);
            self::assertStringContainsString('3,20', $text, $line);
        }
        foreach (['Commande 123456789', 'Commande n° 88123', 'N° de commande : 88123', 'Votre commande 88123', 'Bestellnummer 88123', 'Commande n° 88123 du 07/11/2026', 'Commande n° 88123 - Drive'] as $line) {
            self::assertDoesNotMatchRegularExpression('/88123|123456789/', $redactor->clean("PAIN 1,20\n" . $line . "\nTOTAL 1,20"), $line);
        }
        // Ce qui y ressemble sans nommer personne reste entier.
        foreach (['MR.PROPRE 2,49', 'M.I.N. STRASBOURG', 'Livraison : Standard 4,90', 'Livraison : gratuite', 'Fidélité : 120 points', 'Fidélité : Remise 1,20', 'CARTE FIDELITE CARREFOUR', 'Cher client, merci de votre visite', 'Chers clients, votre avis compte'] as $line) {
            self::assertStringContainsString($line, $redactor->clean("MARCHE EXEMPLE\nPAIN 1,20\n" . $line . "\nTOTAL 1,20"), $line);
        }
    }

    public function testAnItemCalledPanIsNotTakenForTheCardNumberLine(): void
    {
        $redactor = new CourseReceiptRedactor();
        // « PAN » n'annonce le numero de carte que devant un numero (masque ou non).
        self::assertSame([false, false, true, true, true], $redactor->personalFlags(['PAN DE MIE 1,89', 'PAN BAGNAT THON 3,20', 'PAN ############0000', 'PAN: ****1234', 'PAN seq. 01']));
        self::assertStringContainsString('PAN DE MIE 1,89', $redactor->clean("SUPER EXEMPLE\nPAN DE MIE 1,89\nTOTAL 1,89"));
    }

    public function testATextFileSavedByWindowsKeepsItsAccentedLines(): void
    {
        $utf8 = "Crème fraîche 1,20\nPâté de campagne 2,35";
        // Windows-1252, UTF-8 avec marque d'ordre, UTF-16: le meme texte en UTF-8 a l'arrivee.
        self::assertSame($utf8, PlainTextExtractor::utf8((string) mb_convert_encoding($utf8, 'Windows-1252', 'UTF-8')));
        self::assertSame($utf8, PlainTextExtractor::utf8("\xEF\xBB\xBF" . $utf8));
        self::assertSame($utf8, PlainTextExtractor::utf8("\xFF\xFE" . mb_convert_encoding($utf8, 'UTF-16LE', 'UTF-8')));
        self::assertSame($utf8, PlainTextExtractor::utf8($utf8));

        // Un export CSV en Windows-1252 garde ses en-tetes et ses libelles accentues.
        $csv = (string) mb_convert_encoding("Libellé;Quantité;Total\nCrème fraîche;1;1,20\n", 'Windows-1252', 'UTF-8');
        $read = (new CourseStructuredRowReader())->inspectCsv($csv);
        self::assertSame(['Libellé', 'Quantité', 'Total'], $read['headers']);
        self::assertSame('Crème fraîche', $read['rows'][0]['Libellé']);
    }

    public function testACsvWithEmptyOrRepeatedHeadersIsStillRead(): void
    {
        $reader = new CourseStructuredRowReader();
        // Cellules vides en fin d'en-tete (export de tableur) et colonne repetee: le fichier reste lisible.
        $read = $reader->inspectCsv("Produit;Prix;;\nPain;1,20;;\nLait;0,95;x;\n");
        self::assertSame(['Produit', 'Prix', 'Colonne 3', 'Colonne 4'], $read['headers']);
        self::assertSame([['Produit' => 'Pain', 'Prix' => '1,20', 'Colonne 3' => '', 'Colonne 4' => ''], ['Produit' => 'Lait', 'Prix' => '0,95', 'Colonne 3' => 'x', 'Colonne 4' => '']], $read['rows']);
        self::assertSame(['Produit', 'Prix', 'Prix (2)'], $reader->inspectCsv("Produit;Prix;Prix\nPain;1,20;1,30\n")['headers']);

        // Le vrai signe moins d'un tableur est un montant negatif, pas zero.
        $lines = $reader->mapRows([['Article' => 'Remise', 'Total' => "\u{2212}1,50"]], ['label' => 'Article', 'total' => 'Total']);
        self::assertSame(-1.5, $lines[0]->lineTotal);
    }

    public function testTheContentOfAFileDecidesHowItIsReadBeforeItsName(): void
    {
        $image = new ImageTextExtractor('tesseract', 'fra');
        $pdf = new PdfTextExtractor($image, '');
        $plain = new PlainTextExtractor();
        $resolver = new CourseReceiptExtractorResolver($image, $pdf, new DocxTextExtractor(), $plain);

        // Un PDF ou un texte nomme « .jpg » n'est pas confie a la lecture optique d'image.
        self::assertSame($pdf, $resolver->resolve('application/pdf', 'jpg'));
        self::assertSame($plain, $resolver->resolve('text/plain', 'jpg'));
        self::assertSame($image, $resolver->resolve('image/jpeg', 'pdf'));
        // Quand le contenu ne dit rien, le nom du fichier decide.
        self::assertSame($image, $resolver->resolve('application/octet-stream', 'jpg'));
        self::assertSame($pdf, $resolver->resolve('application/octet-stream', 'pdf'));
        self::assertNull($resolver->resolve('application/octet-stream', 'bin'));

        self::assertSame([CourseReceipt::SOURCE_PDF, CourseReceipt::SOURCE_PHOTO, CourseReceipt::SOURCE_PDF], [$resolver->sourceFormatFor('application/pdf', 'jpg'), $resolver->sourceFormatFor('image/jpeg', 'pdf'), $resolver->sourceFormatFor('application/octet-stream', 'pdf')]);
    }

    public function testAmountsAreReadTheFrenchAndTheEnglishWay(): void
    {
        $reader = new CourseStructuredRowReader();
        $lines = $reader->mapRows([
            ['Article' => 'Meuble', 'Total' => '1.234,56'],
            ['Article' => 'Table', 'Total' => '1,234.56'],
            ['Article' => 'Pain', 'Total' => '1,20'],
            ['Article' => 'Lait', 'Total' => '0.99'],
        ], ['label' => 'Article', 'total' => 'Total']);

        self::assertSame([1234.56, 1234.56, 1.2, 0.99], array_map(static fn ($line): float => $line->lineTotal, $lines));
    }

    public function testASubtotalIsNotTakenForTheTotal(): void
    {
        $reader = new GenericReader();
        // La remise imprimee sous le sous-total est deja deduite du total.
        self::assertSame(9.0, $reader->total(['PAIN 1,00', 'SOUS-TOTAL 10,00', 'REMISE FIDELITE -1,00', 'TOTAL 9,00']));
        self::assertSame(9.0, $reader->total(['TOTAL 9,00', 'SOUS TOTAL 10,00']));
        // Sans autre ligne de total, le sous-total sert encore.
        self::assertSame(10.0, $reader->total(['PAIN 1,00', 'SOUS-TOTAL 10,00']));
        // Un mot plus sur passe toujours devant.
        self::assertSame(8.5, $reader->total(['TOTAL 9,00', 'NET A PAYER 8,50']));
    }

    public function testAReturnedDepositIsItsOwnNegativeLineNotADiscountOnThePreviousArticle(): void
    {
        $lines = (new GenericReader())->productLines(['APFELSCHORLE 1,5L 0,99', 'PFAND 0,25', 'JOGHURT NATUR 0,59', 'PFANDRÜCKGABE -0,25', 'BROT 1,49', 'REMISE FIDELITE -0,30']);

        $read = array_map(static fn ($line): array => [$line->rawLabel, $line->kind, $line->lineTotal, $line->discount], $lines);
        self::assertSame([
            ['APFELSCHORLE 1,5L', CourseReceiptLine::KIND_PRODUCT, 0.99, 0.0],
            ['PFAND', CourseReceiptLine::KIND_DEPOSIT, 0.25, 0.0],
            // Le yaourt garde son prix: la consigne rendue ne lui est pas retiree.
            ['JOGHURT NATUR', CourseReceiptLine::KIND_PRODUCT, 0.59, 0.0],
            ['PFANDRÜCKGABE', CourseReceiptLine::KIND_DEPOSIT, -0.25, 0.0],
            // Une vraie remise reste rattachee a l'article d'avant.
            ['BROT', CourseReceiptLine::KIND_PRODUCT, 1.49, 0.3],
        ], $read);
    }

    public function testADateThatDoesNotExistIsRefused(): void
    {
        $read = fn (string $date): ?string => $this->reader($date)->read(new User(), null, "MAGASIN EXEMPLE\nPAIN 1,00\nTOTAL A PAYER 1,00 EUR\nMerci de votre visite", null, '', '', CourseAiUsage::TRIGGER_MANUAL)->date?->format('Y-m-d');

        self::assertSame('2026-02-27', $read('2026-02-27'));
        // Le 30 fevrier n'est pas decale en silence au 2 mars: la date reste a saisir.
        self::assertNull($read('2026-02-30'));
        self::assertNull($read('27/02/2026'));
    }

    public function testAFileNamedHeicThatIsNotOneIsRefusedBeforeAnyConversion(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'heic');
        file_put_contents($path, 'push graphic-context\nviewbox 0 0 640 480\n');
        try {
            (new CourseReceiptFilePreparer())->heicToJpeg($path);
            self::fail('Un faux fichier HEIC doit être refusé.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('n\'en est pas une', $exception->getMessage());
        } finally {
            @unlink($path);
        }
    }

    /**
     * Un DOCX ou un XLSX de quelques kilo-octets qui en cache des dizaines de millions: refuse d'apres
     * l'index de l'archive, sans rien decompresser (sans quoi la lecture epuiserait la memoire et arreterait la file).
     */
    public function testAnArchiveHidingTooMuchIsRefusedBeforeItIsOpened(): void
    {
        if (!class_exists(\ZipArchive::class)) {
            self::markTestSkipped('Extension zip absente.');
        }
        $huge = str_repeat(' ', \App\Service\Course\CourseZipGuard::MAX_BYTES + 1024);
        foreach (['docx' => 'word/document.xml', 'xlsx' => 'xl/worksheets/sheet1.xml'] as $extension => $entry) {
            $path = sys_get_temp_dir() . '/course-zip-' . bin2hex(random_bytes(4)) . '.' . $extension;
            $zip = new \ZipArchive();
            self::assertTrue($zip->open($path, \ZipArchive::CREATE));
            $zip->addFromString($entry, $huge);
            $zip->close();
            self::assertLessThan(1024 * 1024, filesize($path));
            try {
                $extension === 'docx' ? (new DocxTextExtractor())->extract($path) : (new CourseStructuredRowReader())->inspectXlsx($path);
                self::fail('Le fichier ' . $extension . ' aurait dû être refusé.');
            } catch (\RuntimeException $exception) {
                self::assertStringContainsString('une fois décompressé', $exception->getMessage());
            } finally {
                @unlink($path);
            }
        }
        // Un fichier qui n'est pas une archive n'est pas concerne par ce controle.
        $plain = tempnam(sys_get_temp_dir(), 'txt');
        file_put_contents($plain, 'pas une archive');
        \App\Service\Course\CourseZipGuard::assertReasonable($plain);
        @unlink($plain);
    }

    /**
     * Quelques mega-octets de fichier occupent des centaines de mega-octets une fois lus: le nombre de cases ou de
     * balises est limite aussi.
     */
    public function testATableOrADocumentWithTooManyPartsIsRefused(): void
    {
        $reader = new CourseStructuredRowReader();
        $path = sys_get_temp_dir() . '/course-cases-' . bin2hex(random_bytes(4));
        $refused = static function (callable $read, string $expected): void {
            try {
                $read();
                self::fail('Le fichier aurait dû être refusé.');
            } catch (\App\Service\Course\CourseReadingException|\DomainException $exception) {
                self::assertStringContainsString($expected, $exception->getMessage());
            }
        };
        $save = static function (callable $fill, string $extension) use ($path): void {
            $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
            $fill($book->getActiveSheet());
            \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($book, ucfirst($extension))->save($path);
            $book->disconnectWorksheets();
        };
        try {
            $many = static function (\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet): void {
                $sheet->fromArray(array_fill(0, 301, array_fill(0, 200, 1)));
            };
            // Deux cases seulement, dont une a l'autre bout de la feuille: le tableau compterait plus de cent millions de
            // cases.
            $far = static fn (\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet) => $sheet->setCellValue('A1', 'Produit')->setCellValue('XFD9000', 1);
            foreach ([$many, $far] as $fill) {
                $save($fill, 'xlsx');
                $refused(static fn () => $reader->inspectXlsx($path), 'trop grand pour être lu');
            }
            $save($many, 'xls');
            $refused(static fn () => $reader->inspectXlsx($path), 'trop grand pour être lu');
            // Un tableau ordinaire, avec une case vide et une formule, se lit toujours.
            $save(static fn (\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet) => $sheet->fromArray([['Produit', 'Prix', 'Total'], ['Pain', 1.2, '=B2*2'], [null, null, null], ['Lait', null, 0.95]]), 'xlsx');
            self::assertSame(['headers' => ['Produit', 'Prix', 'Total'], 'rows' => [['Produit' => 'Pain', 'Prix' => '1.2', 'Total' => '2.4'], ['Produit' => 'Lait', 'Prix' => '', 'Total' => '0.95']]], $reader->inspectXlsx($path));

            $refused(static fn () => $reader->inspectCsv("Produit;Total\n" . str_repeat("PAIN;1,20\n", 40000)), 'trop grand pour être lu');
            $refused(static fn () => $reader->inspectCsv(str_repeat(';', 600) . "\nPAIN"), 'trop grand pour être lu');

            file_put_contents($path, str_repeat("PAIN 1,20\n", 250000));
            $refused(static fn () => (new PlainTextExtractor())->extract($path), 'trop long pour être un ticket');

            $zip = new \ZipArchive();
            $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
            $zip->addFromString('word/document.xml', '<w:document><w:body>' . str_repeat('<w:p><w:r><w:t>PAIN</w:t></w:r></w:p>', 27000) . '</w:body></w:document>');
            $zip->close();
            $refused(static fn () => (new DocxTextExtractor())->extract($path), 'trop long pour être un ticket');
        } finally {
            @unlink($path);
        }
        $this->expectExceptionMessage('trop de lignes ou de colonnes');
        (new \App\Service\BankCsvAnalyzer())->detect("Date;Montant\n" . str_repeat("\n", 600000));
    }

    public function testAPictureTooLargeForTheMemoryIsNotOpened(): void
    {
        $previous = (string) ini_get('memory_limit');
        // Plafond pose au-dessus de ce que la suite de tests occupe deja: avec un plafond fixe (512 Mo), ce
        // test echoue des que les tests precedents ont fait monter la memoire du processus.
        ini_set('memory_limit', (string) (memory_get_usage(true) + 256 * 1024 * 1024));
        try {
            $small = imagecreatetruecolor(40, 30);
            ob_start();
            imagepng($small);
            $png = (string) ob_get_clean();
            self::assertTrue(CourseReceiptFilePreparer::fitsInMemory($png));
            // Meme fichier, dont l'en-tete annonce 30 000 x 30 000 points: neuf gigaoctets une fois ouvert.
            $huge = substr($png, 0, 16) . pack('N', 30000) . pack('N', 30000) . substr($png, 24);
            self::assertFalse(CourseReceiptFilePreparer::fitsInMemory($huge));
            // Ce qui n'est pas une image n'est pas concerne par ce garde-fou.
            self::assertTrue(CourseReceiptFilePreparer::fitsInMemory('pas une image'));
        } finally {
            ini_set('memory_limit', $previous);
        }
    }

    private function reader(string $date): CourseAiReader
    {
        $client = new class($date) implements CourseAiClientInterface {
            public function __construct(private readonly string $date)
            {
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function send(string $model, string $system, string $instruction, array $images, array $schema, int $maxTokens = 16000): array
            {
                $response = ['store_name' => 'Magasin Exemple', 'chain' => null, 'country' => 'FR', 'purchase_date' => $this->date, 'total_to_pay' => 1.0, 'lines' => [['label' => 'PAIN', 'kind' => 'product', 'quantity' => 1, 'unit' => 'piece', 'unit_price' => 1.0, 'line_total' => 1.0, 'discount' => 0, 'barcode' => null]], 'payments' => [], 'notes' => ''];

                return ['json' => json_encode($response) ?: null, 'model' => $model, 'stopReason' => 'end_turn', 'inputTokens' => 10, 'outputTokens' => 10];
            }
        };
        $settings = $this->createMock(CourseSettingsRepository::class);
        $settings->method('forUser')->willReturn(new CourseSettings());
        $usages = $this->createMock(CourseAiUsageRepository::class);
        $usages->method('monthSummary')->willReturn(['calls' => 0, 'auto' => 0, 'inputTokens' => 0, 'outputTokens' => 0, 'cost' => 0.0]);

        $budget = $this->createMock(CourseAiBudget::class);
        $budget->method('isOpen')->willReturn(true);
        $budget->method('reserve')->willReturnCallback(static function (User $user, string $model, string $purpose, string $trigger): CourseAiUsage {
            $usage = (new CourseAiUsage())->setUser($user)->setModel($model)->setPurpose($purpose)->setTrigger($trigger)->setStatus(CourseAiUsage::STATUS_RESERVED);

            return $usage;
        });

        $redactor = new CourseReceiptRedactor();
        $image = new ImageTextExtractor('tesseract', 'fra');

        return new CourseAiReader($client, $redactor, new CourseReceiptImageMasker($image, new PdfTextExtractor($image, ''), $redactor), $settings, $usages, $budget);
    }

    public function testTesseractLanguagesAcceptCommaAndKeepOnlyInstalledOnes(): void
    {
        $installed = ['deu', 'eng', 'fra', 'osd'];
        // La virgule, le « + », le point-virgule et l'espace separent les langues; l'ordre ecrit est garde.
        self::assertSame(['fra', 'deu'], ImageTextExtractor::resolveLanguages('fra,deu', $installed));
        self::assertSame(['fra', 'deu'], ImageTextExtractor::resolveLanguages('fra+deu', $installed));
        self::assertSame(['deu', 'fra'], ImageTextExtractor::resolveLanguages(' DEU ; fra ', $installed));
        // Une langue ecrite mais absente de la machine est ecartee.
        self::assertSame(['fra'], ImageTextExtractor::resolveLanguages('fra,deu', ['eng', 'fra']));
        self::assertSame(['deu'], ImageTextExtractor::resolveLanguages('fra,deu', ['deu', 'eng']));
        // La ligne fait foi: une langue installee mais non ecrite n'est pas ajoutee.
        self::assertSame(['fra'], ImageTextExtractor::resolveLanguages('fra', $installed));
        // Aucune langue demandee n'est installee: la configuration revient telle quelle (Tesseract nommera la langue
        // manquante).
        self::assertSame(['fra', 'ita'], ImageTextExtractor::resolveLanguages('fra,ita', ['eng']));
        // Liste des langues installees illisible: la configuration est gardee.
        self::assertSame(['fra', 'deu'], ImageTextExtractor::resolveLanguages('fra,deu', null));
        self::assertSame([], ImageTextExtractor::resolveLanguages('', $installed));
    }

    /** Le texte d'un PDF sert de lecture s'il porte un mot de ticket ou un montant; le tampon d'une application de numerisation n'en porte pas. */
    public function testAPdfWhoseOnlyTextIsAStampCallsForAnOpticalReading(): void
    {
        $pdf = new PdfTextExtractor(new ImageTextExtractor('tesseract', 'fra'), 'programme-absent');
        foreach (['Scanned with CamScanner' => false, 'Numerise le 12.03.2026 a 10:15 avec une application' => false, 'PAIN EXEMPLE AU LEVAIN 1,20' => true, 'Votre facture est en page suivante' => true] as $text => $native) {
            $path = tempnam(sys_get_temp_dir(), 'pdf');
            file_put_contents($path, self::textPdf($text));
            try {
                self::assertSame($native, $pdf->hasNativeText($path), $text);
                // Le programme de conversion n'existe pas: le texte porte par le PDF est rendu.
                self::assertSame($text, trim($pdf->extract($path)));
            } finally {
                unlink($path);
            }
        }
    }

    private static function textPdf(string $text): string
    {
        $stream = 'BT /F1 12 Tf 20 100 Td (' . $text . ') Tj ET';
        $objects = ['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>', '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 400 200] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>', '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream", '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>'];
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1) . " 0 obj\n" . $object . "\nendobj\n";
        }
        $xref = strlen($pdf);

        return $pdf . "xref\n0 6\n0000000000 65535 f \n" . implode('', array_map(static fn (int $offset): string => sprintf("%010d 00000 n \n", $offset), $offsets)) . "trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
    }

    /** Une ligne de tableau d'un document Word est une ligne de ticket; un retour a la ligne en commence une autre. */
    public function testADocumentTableAndItsLineBreaksGiveReceiptLines(): void
    {
        \PhpOffice\PhpWord\Settings::setOutputEscapingEnabled(true);
        $word = new \PhpOffice\PhpWord\PhpWord();
        $word->addTitleStyle(1, ['bold' => true]);
        $section = $word->addSection();
        $section->addTitle('SUPERETTE EXEMPLE', 1);
        $run = $section->addTextRun();
        $run->addText('1 rue Exemple');
        $run->addTextBreak();
        $run->addText('99000 EXEMPLEVILLE');
        $table = $section->addTable();
        foreach ([['PAIN EXEMPLE', '1,20'], ['LAIT D\'EXEMPLE & CO', '2,30']] as [$label, $price]) {
            $row = $table->addRow();
            $row->addCell(3000)->addText($label);
            $row->addCell(1000)->addText($price);
        }
        // Une seule ligne de tableau dont chaque cellule porte toute une colonne: une cellule vide garde sa place.
        $row = $section->addTable()->addRow();
        $labels = $row->addCell(3000);
        $prices = $row->addCell(1000);
        foreach ([['OEUFS EXEMPLE', '3,10'], ['RAYON FRAIS', ''], ['BEURRE EXEMPLE', '2,40']] as [$label, $price]) {
            $labels->addText($label);
            $price !== '' ? $prices->addText($price) : $prices->addTextBreak();
        }
        $section->addText('TOTAL 9,00');
        $path = tempnam(sys_get_temp_dir(), 'docx');
        $word->save($path, 'Word2007');
        // Word ecrit le retour a la ligne dans un « run »; la bibliotheque l'ecrit a cote.
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        $xml = (string) $zip->getFromName('word/document.xml');
        self::assertStringContainsString('<w:br/>', $xml);
        $zip->addFromString('word/document.xml', str_replace('<w:br/>', '<w:r><w:br/></w:r>', $xml));
        $zip->close();
        try {
            self::assertSame(['SUPERETTE EXEMPLE', '1 rue Exemple', '99000 EXEMPLEVILLE', 'PAIN EXEMPLE 1,20', 'LAIT D\'EXEMPLE & CO 2,30', 'OEUFS EXEMPLE 3,10', 'RAYON FRAIS', 'BEURRE EXEMPLE 2,40', 'TOTAL 9,00'], explode("\n", (new DocxTextExtractor())->extract($path)));
        } finally {
            unlink($path);
        }
    }
}
