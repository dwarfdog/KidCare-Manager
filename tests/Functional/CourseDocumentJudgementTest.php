<?php

namespace App\Tests\Functional;

use App\Entity\BankCategory;
use App\Entity\CourseReceipt;
use App\Entity\User;
use App\Repository\CourseSettingsRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\Ai\CourseAiException;
use App\Service\Course\Ai\CourseAiReader;
use App\Service\Course\Ai\CourseReceiptImageMasker;
use App\Service\Course\Ai\CourseWithheldLines;
use App\Service\Course\CourseAttachmentManager;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CourseChains;
use App\Service\Course\CourseReceiptImportService;
use App\Service\Course\ImageTextExtractor;
use App\Service\Course\Recognition\CourseLineHinter;
use App\Tests\Support\FakeProductAiClient;
use App\Tests\Support\FakeReceiptAiClient;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Dompdf\Dompdf;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpWord\PhpWord;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Un document est juge « ticket ou non » a l'import, quel que soit son format et que Claude soit appele ou non: sans les
 * mots d'un ticket, ni son texte ni ses lignes ne partent. Tout est invente.
 */
final class CourseDocumentJudgementTest extends KernelTestCase
{
    private const STATEMENT = ['BANQUE EXEMPLE', 'RELEVE DE COMPTE', '12 rue des Lilas', '02/12/2026 VIR SALAIRE GARAGE MULLER 2150,00', '03/12/2026 PRLV LOYER SCI DES ACACIAS 780,00', '05/12/2026 CHQ PSYCHOLOGUE DR WEBER 60,00', '06/12/2026 PENSION ALIMENTAIRE DUPONTEL 150,00'];
    private const LETTER = ['Maitre Claude VERNIER, avocat', 'Objet : divorce Dupontel', 'Le dossier medical et la garde des enfants', 'seront examines a l audience du 12 janvier.'];
    private const RECEIPT = ['SUPERMARCHE EXEMPLE', 'Ticket client', 'LAIT DEMI ECREME 1L     1,15 A', 'PAIN COMPLET            2,30 A', 'POMMES GOLDEN           3,45 A', 'CAFE MOULU 250G         4,10 A', 'TOTAL A PAYER          12,00 EUR', 'CARTE BANCAIRE         12,00 EUR', 'Montant TVA             0,57 EUR', 'Merci de votre visite'];
    /** Des lignes qui tombent juste avec le total: Claude n'est pas appele pour les relire. */
    private const CHARGES = ['Garage Exemple et fils', 'LOYER APPARTEMENT       780,00', 'PENSION ALIMENTAIRE     150,00', 'CHQ PSYCHOLOGUE WEBER    60,00', 'TOTAL                   990,00'];
    private const TRACES = '/loyer|pension|psychologue|salaire|muller|weber|divorce|medical|audience|vernier/i';

    private EntityManagerInterface $manager;
    private User $user;
    private string $folder;

    protected function setUp(): void
    {
        $container = static::getContainer();
        $this->manager = $container->get(EntityManagerInterface::class);
        $metadata = $this->manager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->manager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        $this->user = (new User())->setUsername('jugement')->setPassword('x')->setEmail('jugement@example.test')->setEmailVerified(true);
        $this->manager->persist($this->user);
        $this->manager->persist((new BankCategory())->setUser($this->user)->setName('Alimentation')->setType(BankCategory::TYPE_EXPENSE));
        $this->manager->flush();
        $container->get(CourseCategorySeeder::class)->ensureForUser($this->user);
        $container->get(CourseSettingsRepository::class)->forUser($this->user)->setAiPlanChosen(15)->setAiPlanPaid(15)->setProductResearchAuto(true);
        $this->manager->flush();
        $this->folder = sys_get_temp_dir() . '/jugement_' . bin2hex(random_bytes(4));
        mkdir($this->folder);
        FakeProductAiClient::$calls = FakeProductAiClient::$asked = [];
        FakeProductAiClient::$asker = static fn (): ?array => null;
        FakeProductAiClient::$responder = static fn (): array => [];
        FakeReceiptAiClient::$calls = [];
        $line = ['label' => 'LAIT', 'kind' => 'product', 'quantity' => 1, 'unit' => 'piece', 'unit_price' => 5, 'line_total' => 5, 'discount' => 0, 'barcode' => null];
        FakeReceiptAiClient::$response = ['store_name' => 'Exemple', 'chain' => null, 'country' => 'FR', 'purchase_date' => '2026-12-20', 'total_to_pay' => 50, 'lines' => [$line], 'payments' => [], 'notes' => ''];
    }

    protected function tearDown(): void
    {
        FakeReceiptAiClient::$response = FakeReceiptAiClient::$reply = null;
        FakeReceiptAiClient::$calls = [];
        FakeProductAiClient::$asker = FakeProductAiClient::$responder = null;
        FakeProductAiClient::$calls = FakeProductAiClient::$asked = [];
        array_map('unlink', glob($this->folder . '/*') ?: []);
        @rmdir($this->folder);
        parent::tearDown();
    }

    /** @return iterable<string, array{string, string}> extension et type de chaque fichier que l'import accepte */
    public function kinds(): iterable
    {
        yield 'PDF' => ['pdf', 'application/pdf'];
        foreach (['jpg' => 'jpeg', 'png' => 'png', 'webp' => 'webp', 'gif' => 'gif', 'bmp' => 'bmp'] as $extension => $type) {
            yield $extension => [$extension, 'image/' . $type];
        }
        yield 'TXT' => ['txt', 'text/plain'];
        yield 'CSV' => ['csv', 'text/csv'];
        yield 'XLS' => ['xls', 'application/vnd.ms-excel'];
        yield 'XLSX' => ['xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];
        yield 'DOCX' => ['docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'];
    }

    public function testEveryAcceptedKindIsCovered(): void
    {
        $covered = array_column(iterator_to_array($this->kinds()), 1);
        self::assertEqualsCanonicalizing((new \ReflectionClassConstant(CourseAttachmentManager::class, 'ALLOWED_MIME_TYPES'))->getValue(), $covered);
    }

    /** @dataProvider kinds */
    public function testADocumentWithoutReceiptWordsSendsNothing(string $extension, string $type): void
    {
        $path = $this->document($extension, self::STATEMENT);
        foreach ([true, false] as $automatic) {
            static::getContainer()->get(CourseSettingsRepository::class)->forUser($this->user)->setAiAutoEnabled($automatic);
            $this->manager->flush();
            $receipt = $this->import($path, $type);
            self::assertContains(CourseAiReader::NOT_A_RECEIPT, $receipt->getReadingNotes(), $automatic ? 'relecture automatique' : 'sans relecture automatique');
            self::assertTrue(static::getContainer()->get(CourseWithheldLines::class)->isWithheld($receipt));
            // Les boutons de la relecture n'envoient rien non plus.
            static::getContainer()->get(CourseLineHinter::class)->ask($this->user, $receipt);
            try {
                static::getContainer()->get(CourseReceiptImportService::class)->rereadWithAiFromAttachment($this->user, $receipt);
                self::fail('Un document qui n\'est pas un ticket ne part pas.');
            } catch (CourseAiException) {
            }
        }
        self::assertSame([], FakeReceiptAiClient::$calls);
        self::assertSame([], FakeProductAiClient::$asked);
    }

    /** @return iterable<string, array{string, string}> */
    public function textKinds(): iterable
    {
        yield 'PDF' => ['pdf', 'application/pdf'];
        yield 'TXT' => ['txt', 'text/plain'];
        yield 'DOCX' => ['docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'];
    }

    /** @dataProvider textKinds */
    public function testARealReceiptStillLeavesAsText(string $extension, string $type): void
    {
        // Le total ne correspond pas aux lignes: la relecture automatique part.
        $receipt = $this->import($this->document($extension, self::RECEIPT), $type);
        self::assertCount(1, FakeReceiptAiClient::$calls);
        self::assertStringContainsString('PAIN COMPLET', FakeReceiptAiClient::$calls[0]['instruction']);
        self::assertNotContains(CourseAiReader::NOT_A_RECEIPT, $receipt->getReadingNotes());
        self::assertFalse(static::getContainer()->get(CourseWithheldLines::class)->isWithheld($receipt));
    }

    /** Une lettre a la suite d'un ticket, dans le meme PDF: seule la page du ticket part, et l'ecran le dit. */
    /** Une ligne de carte bancaire a montant d'une page ecartee n'est pas une ligne du ticket que Claude n'aurait pas vue. */
    public function testAHiddenLineOfALeftOutPageDoesNotJoinTheReading(): void
    {
        FakeReceiptAiClient::$response['total_to_pay'] = 12;
        FakeReceiptAiClient::$response['lines'][0]['line_total'] = 11.5;
        $receipt = $this->import($this->pdf([[...self::LETTER, 'CARTE BANCAIRE', 'CONSULTATION            78,00'], self::RECEIPT]), 'application/pdf');
        self::assertCount(1, FakeReceiptAiClient::$calls);
        self::assertSame([11.5], array_map(static fn (\App\Entity\CourseReceiptLine $line): float => $line->getLineTotal(), $receipt->getLines()->toArray()), implode(' ', $receipt->getReadingNotes()));
    }

    public function testAPageWithoutReceiptWordsIsLeftOut(): void
    {
        $path = $this->pdf([self::RECEIPT, self::LETTER]);
        // Une reponse qui tombe juste: elle remplace la lecture du serveur.
        FakeReceiptAiClient::$response['total_to_pay'] = 5;
        $receipt = $this->import($path, 'application/pdf');
        self::assertCount(1, FakeReceiptAiClient::$calls);
        // La seule ligne demandee ensuite est celle que Claude a lue sur la page du ticket.
        self::assertCount(1, FakeProductAiClient::$asked);
        FakeProductAiClient::$asked = [];
        self::assertStringContainsString('PAIN COMPLET', FakeReceiptAiClient::$calls[0]['instruction']);
        self::assertDoesNotMatchRegularExpression(self::TRACES, FakeReceiptAiClient::$calls[0]['instruction']);
        self::assertContains('Une partie de ce document n\'a pas été envoyée à Claude : le serveur n\'y a pas reconnu au moins 4 mots différents propres à un ticket (total, TVA, caisse…).', $receipt->getReadingNotes());

        // Sans appel a Claude, les lignes du serveur sont retenues: rien ne dit de quelle page elles viennent.
        static::getContainer()->get(CourseSettingsRepository::class)->forUser($this->user)->setAiAutoEnabled(false);
        $this->manager->flush();
        $receipt = $this->import($path, 'application/pdf');
        self::assertContains(CourseAiReader::PART_NOT_A_RECEIPT, $receipt->getReadingNotes());
        self::assertCount(1, FakeReceiptAiClient::$calls);
        self::assertSame([], FakeProductAiClient::$asked);
    }

    /** « Client » au bas d'une page ecartee: l'adresse en haut de la page du ticket ne part pas. */
    public function testAnAddressCutByAPageBreakDoesNotLeave(): void
    {
        $this->import($this->pdf([['Client :', 'Jean DUPONTEL'], ['12 rue des Lilas', '67000 VILLENEUVE', ...self::RECEIPT]]), 'application/pdf');
        self::assertCount(1, FakeReceiptAiClient::$calls);
        self::assertStringContainsString('PAIN COMPLET', FakeReceiptAiClient::$calls[0]['instruction']);
        self::assertDoesNotMatchRegularExpression('/lilas|villeneuve|dupontel/i', FakeReceiptAiClient::$calls[0]['instruction']);
    }

    /** @return iterable<string, array{string, string}> */
    public function deliveryKinds(): iterable
    {
        yield from $this->textKinds();
        yield 'PNG' => ['png', 'image/png'];
        yield 'JPEG' => ['jpg', 'image/jpeg'];
    }

    /**
     * L'adresse de livraison et le caissier ne sont ni dans le texte envoye, ni sur l'image envoyee.
     *
     * @dataProvider deliveryKinds
     */
    public function testADeliveryAddressDoesNotLeave(string $extension, string $type): void
    {
        $path = $this->document($extension, ['SUPERMARCHE EXEMPLE', '5 rue du Commerce', 'Adresse de livraison : 12 rue des Lilas', '67000 VILLENEUVE', 'Client :', 'DUPONTEL', 'Caissier(e) : MARIANNE', ...array_slice(self::RECEIPT, 1)]);
        $this->import($path, $type);
        self::assertCount(1, FakeReceiptAiClient::$calls);
        $left = FakeReceiptAiClient::$calls[0]['instruction'];
        if (str_starts_with($type, 'image/')) {
            foreach (static::getContainer()->get(CourseReceiptImageMasker::class)->maskedImages($path, $type, $extension)['images'] as $rank => $image) {
                file_put_contents($this->folder . '/envoi' . $rank . '.jpg', (string) base64_decode($image['data'], true));
                $left .= static::getContainer()->get(ImageTextExtractor::class)->extract($this->folder . '/envoi' . $rank . '.jpg');
            }
        }
        self::assertStringContainsString('Commerce', $left);
        self::assertStringContainsString('PAIN COMPLET', $left);
        self::assertDoesNotMatchRegularExpression('/lilas|villeneuve|dupontel|marianne/i', $left);
    }

    /**
     * Une lettre pleine de mots de politesse, ou un releve qui repete les memes mots, n'est pas un ticket: ni son image ni
     * son texte ne partent, et la remarque le dit. Les lignes lues par le serveur restent a l'ecran.
     */
    public function testPolitenessAndRepeatedWordsDoNotMakeAReceipt(): void
    {
        $letter = ['Madame, Monsieur,', 'Je vous remercie pour votre courrier.', 'Merci de venir avec les enfants pour la garde.', 'Nous attendons votre visite avec impatience.', 'Objet : divorce Dupontel'];
        $statement = ['BANQUE EXEMPLE', 'LOYER APPARTEMENT       780,00 EUR', 'PENSION ALIMENTAIRE     150,00 EUR', 'CHQ PSYCHOLOGUE WEBER    60,00 EUR', 'TOTAL CARTE             990,00 EUR', 'TOTAL                   990,00 EUR'];
        foreach ([$letter, $statement] as $rank => $lines) {
            foreach (['png' => 'image/png', 'pdf' => 'application/pdf', 'txt' => 'text/plain', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'] as $extension => $type) {
                $receipt = $this->import($this->document($extension, $lines), $type);
                self::assertContains(CourseAiReader::NOT_A_RECEIPT, $receipt->getReadingNotes(), $rank . ' ' . $extension);
                self::assertGreaterThanOrEqual($rank * 3, count($receipt->getLines()), $extension);
            }
        }
        self::assertSame([], FakeReceiptAiClient::$calls);
        self::assertSame([], FakeProductAiClient::$asked);
    }

    /**
     * Ce qui suit le ticket dans le meme fichier part avec lui, sans ses lignes personnelles.
     *
     * @dataProvider textKinds
     */
    public function testWhatFollowsTheReceiptInTheSameFileLeavesWithIt(string $extension, string $type): void
    {
        $this->import($this->document($extension, [...self::RECEIPT, 'Note sur la terrasse a repeindre', 'M. Jean DUPONTEL']), $type);
        self::assertCount(1, FakeReceiptAiClient::$calls);
        self::assertStringContainsString('terrasse', FakeReceiptAiClient::$calls[0]['instruction']);
        self::assertStringNotContainsString('DUPONTEL', FakeReceiptAiClient::$calls[0]['instruction']);
    }

    /** Des lignes qui tombent juste ne sont pas relues par Claude: le document est juge quand meme. */
    public function testABalancedDocumentIsJudgedWithoutClaude(): void
    {
        foreach (['png' => 'image/png', 'txt' => 'text/plain', 'pdf' => 'application/pdf'] as $extension => $type) {
            $receipt = $this->import($this->document($extension, self::CHARGES), $type);
            self::assertCount(3, $receipt->getLines(), $extension);
            self::assertContains(CourseAiReader::NOT_A_RECEIPT, $receipt->getReadingNotes(), $extension);
        }
        self::assertSame([], FakeReceiptAiClient::$calls);
        self::assertSame([], FakeProductAiClient::$asked);
    }

    /** Un ticket lu sans avoir ete juge (aucune remarque) l'est sur son texte a la demande suivante. */
    public function testAReceiptReadWithoutJudgementIsJudgedFromItsText(): void
    {
        $encryption = static::getContainer()->get(BankEncryptionService::class);
        $withheld = static::getContainer()->get(CourseWithheldLines::class);
        $receipt = $this->import($this->document('txt', self::CHARGES), 'text/plain')->setReadingNotes([]);
        self::assertTrue($withheld->isWithheld($receipt));
        $this->manager->flush();
        self::assertArrayHasKey(CourseChains::fold('LOYER APPARTEMENT'), $withheld->labels($this->user));
        // Une lecture de Claude sans remarque ne dit pas que le document a ete juge.
        $receipt->setReadingFormat('claude:modele');
        self::assertTrue($withheld->isWithheld($receipt));
        $receipt->setEncryptedOcrRawText($encryption->encrypt(implode("\n", self::RECEIPT)));
        self::assertFalse($withheld->isWithheld($receipt));
        // Saisi a la main: aucun document a juger.
        self::assertFalse($withheld->isWithheld((new CourseReceipt())->setUser($this->user)));
    }

    private function import(string $path, string $type): CourseReceipt
    {
        $receipt = static::getContainer()->get(CourseReceiptImportService::class)->import($this->user, new UploadedFile($path, basename($path), $type, null, true), null);
        $this->manager->flush();
        self::assertSame(CourseReceipt::STATUS_PENDING_REVIEW, $receipt->getStatus(), implode(' ', $receipt->getProcessingErrors()));

        return $receipt;
    }

    /** @param list<string> $lines */
    private function document(string $extension, array $lines): string
    {
        $path = $this->folder . '/document.' . $extension;
        switch ($extension) {
            case 'pdf':
                return $this->pdf([$lines]);
            case 'txt':
                file_put_contents($path, implode("\n", $lines));
                break;
            case 'csv':
                file_put_contents($path, "Date;Libelle;Valeur\n" . implode("\n", array_map(static fn (string $line): string => '02/12/2026;' . $line . ';60,00', $lines)));
                break;
            case 'xls':
            case 'xlsx':
                $book = new Spreadsheet();
                $book->getActiveSheet()->fromArray([['Date', 'Libelle', 'Valeur'], ...array_map(static fn (string $line): array => ['02/12/2026', $line, 60], $lines)]);
                IOFactory::createWriter($book, ucfirst($extension))->save($path);
                break;
            case 'docx':
                $word = new PhpWord();
                $section = $word->addSection();
                foreach ($lines as $line) {
                    $section->addText($line);
                }
                $word->save($path);
                break;
            default:
                $image = imagecreatetruecolor(1200, 80 + 52 * count($lines));
                self::assertNotFalse($image);
                imagefill($image, 0, 0, 0xFFFFFF);
                foreach ($lines as $rank => $line) {
                    imagettftext($image, 26, 0, 40, 70 + 52 * $rank, 0, dirname(__DIR__, 2) . '/vendor/dompdf/dompdf/lib/fonts/DejaVuSansMono.ttf', $line);
                }
                match ($extension) {
                    'jpg' => imagejpeg($image, $path, 95),
                    'webp' => imagewebp($image, $path, 95),
                    'gif' => imagegif($image, $path),
                    'bmp' => imagebmp($image, $path),
                    default => imagepng($image, $path),
                };
        }

        return $path;
    }

    /** @param list<list<string>> $pages */
    private function pdf(array $pages): string
    {
        $html = '';
        foreach ($pages as $rank => $lines) {
            $html .= '<pre style="font-family:DejaVu Sans Mono;font-size:11px;' . ($rank > 0 ? 'page-break-before:always' : '') . '">' . htmlspecialchars(implode("\n", $lines)) . '</pre>';
        }
        $pdf = new Dompdf();
        $pdf->loadHtml($html);
        $pdf->render();
        $path = $this->folder . '/document.pdf';
        file_put_contents($path, (string) $pdf->output());

        return $path;
    }
}
