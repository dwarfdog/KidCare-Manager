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
 * Garde-fous de la lecture des tickets: lignes personnelles en capitales, encodage des fichiers texte,
 * total lu sous un sous-total, montants a l'anglaise, date impossible, faux fichier HEIC, photo trop
 * grande pour la memoire. Tous les textes sont inventes.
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
        // Cellules vides en fin d'en-tete (export de tableur) et colonne repetee: le fichier etait rejete.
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
        // Quand le contenu ne dit rien, le nom du fichier decide, comme avant.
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
        // Un mot plus sûr passe toujours devant.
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
        $read = fn (string $date): ?string => $this->reader($date)->read(new User(), null, 'PAIN 1,00', null, '', '', CourseAiUsage::TRIGGER_MANUAL)->date?->format('Y-m-d');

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
     * l'index de l'archive, sans rien decompresser (la lecture epuisait la memoire et arretait la file).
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

    public function testAPictureTooLargeForTheMemoryIsNotOpened(): void
    {
        $previous = (string) ini_get('memory_limit');
        // Plafond pose au-dessus de ce que la suite de tests occupe deja: avec un plafond fixe (512 Mo), ce
        // test echouait des que les tests precedents avaient fait monter la memoire du processus.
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
            // Ce qui n'est pas une image n'est pas l'affaire de ce garde-fou.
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

            public function send(string $model, string $system, string $instruction, array $images, array $schema): array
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
        // Aucune langue demandee n'est installee: la configuration revient telle quelle (Tesseract nommera la langue manquante).
        self::assertSame(['fra', 'ita'], ImageTextExtractor::resolveLanguages('fra,ita', ['eng']));
        // Liste des langues installees illisible: la configuration est gardee.
        self::assertSame(['fra', 'deu'], ImageTextExtractor::resolveLanguages('fra,deu', null));
        self::assertSame([], ImageTextExtractor::resolveLanguages('', $installed));
    }
}
