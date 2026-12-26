<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\BankTransaction;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CourseReceiptAutoConfirmer;
use App\Service\Course\CourseReceiptParser;
use App\Service\Course\ImageTextExtractor;
use App\Service\Course\PdfTextExtractor;
use App\Service\FrenchNumber;
use App\Twig\CourseExtension;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Dompdf\Dompdf;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Un ticket n'est confirme sans relecture que si ses chiffres imprimes se multiplient et si toutes les pages de son fichier
 * sont lues; une valeur refusee a la relecture revient telle que saisie.
 *
 * Tickets inventes, un article de deux exemplaires et un pain a 3,20 € par ticket.
 */
final class CoursePrintedFiguresTest extends WebTestCase
{
    /** {N} article, {Q} quantite, {P} prix a l'unite, {A} montant, {T} total. */
    private const SHOPS = [
        'Lidl' => "Lidl\nFR-99000 EXEMPLEVILLE\nArticle P.U.EUR Qté EUR\n{N} {P} {Q} {A} A\nPAIN COMPLET 3,20 1 3,20 A\nA payer {T}\nCarte {T}\n4195 127750/01/33/02 05.09.26 19:08:13\nlidl.fr",
        'Auchan' => "Auchan\nHôte(sse) : Lea\n*{N}.. {Q}*{P} {A}\n*PAIN COMPLET.. 1*3,20 3,20\nTotal {T}\nReçu CARTE BANCAIRE {T}\nLe 05/09/2026 12:10\nwaaoh",
        'Kaufland' => "Kaufland\n77694 Kehl\nPreis EUR\n{N} {Q} * {P} {A} B\nPAIN COMPLET 3,20 B\nSumme {T}\nKartenzahlung {T}\nSteuer\nDatum 05.09.2026 12:10",
        'Kaufland, consigne' => "Kaufland\n77694 Kehl\nPreis EUR\nPFAND {Q} * {P} {A} B\nPAIN COMPLET 3,20 B\nSumme {T}\nKartenzahlung {T}\nSteuer\nDatum 05.09.2026 12:10",
        'Super U' => "SUPER U\n99000 EXEMPLEVILLE\n*** VENTE ***\n{N} {A} € 11\n{Q} x {P} EUR\nPAIN COMPLET 3,20 € 11\n1 x 3,20 EUR\nNombre de lignes : 2\nTOTAL [2] Articles {T}\nCB {T}\ncarte U\n05/09/26 12:10:02",
        'Norma' => "NORMA\nwww.norma.fr\nLu - Sa 8h-20h\n{Q} Qte * {P} EUR\n{N} {A} 1\nPAIN COMPLET 3,20 1\nS/Total EUR {T}\nCB EUR {T}\n05/09/2026 12:10",
        'dm' => "dm-drogerie markt\n77694 Kehl\n05.09.2026 12:10\nBELEG 1\n{Q}x {P} {N} {A} 1\nPAIN COMPLET 3,20 1\nSUMME EUR {T}\nVISA EUR -{T}",
        'KiK' => "KiK Filiale 0000\n99999 Beispielstadt\n{N}\n{Q}x {P} {A}\nPAIN COMPLET\n1x 3,20 3,20\nSumme : {T}\nec Karte {T}\nDatum 05.09.26 16:25 Uhr",
        'Action' => "TICKET-VENTE\n40/4 Exempleville\n05-09-2026 12:17:51\nARTICLES\n3220201 {P} {Q} 1 {A}\n{N}\n2559435 3,20 1 1 3,20\nPAIN COMPLET\nTOTAL TTC {T}\nCarte {T}\nAction France SAS",
        'Auchan Drive' => "AuchanDrive EXEMPLEVILLE\nle 05/09/2026 12:10\nCaisse : 1 Ticket : 8240\n{N} {Q} {P} {A}\nPAIN COMPLET 1 3,20 3,20\nTOTAL 2 PRODUITS {T} €\nPaiement CARTE BANCAIRE {T} €",
        'autre magasin' => "EPICERIE TEST\n05/09/2026 12:10\n{N} {Q} X {P} {A}\nPAIN COMPLET 1 X 3,20 3,20\nTOTAL {T}\nCB {T}",
    ];

    private KernelBrowser $client;
    private EntityManagerInterface $manager;
    private User $user;
    private BankAccount $account;
    private BankCategory $category;
    private string $folder;
    private int $rank = 0;
    /** @var array<string, array{mixed, mixed}> reglages des programmes de lecture a remettre */
    private array $programs = [];

    protected function setUp(): void
    {
        // Emplacements habituels sous Windows; ailleurs, le reglage de l'application.
        foreach (['GHOSTSCRIPT_BINARY_PATH' => 'C:/Program Files/gs/*/bin/gswin64c.exe', 'TESSERACT_BINARY_PATH' => 'C:/Program Files/Tesseract-OCR/tesseract.exe'] as $name => $pattern) {
            $found = (glob($pattern) ?: [])[0] ?? null;
            if ($found !== null) {
                $this->programs[$name] = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null];
                $_ENV[$name] = $_SERVER[$name] = $found;
            }
        }
        $this->client = static::createClient();
        $this->manager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->manager->getMetadataFactory()->getAllMetadata();
        $schema = new SchemaTool($this->manager);
        $schema->dropSchema($metadata);
        $schema->createSchema($metadata);
        $this->user = (new User())->setUsername('chiffres')->setEmail('chiffres@example.test')->setPassword('hash')->setEmailVerified(true);
        $this->account = (new BankAccount())->setUser($this->user)->setEncryptedName($this->encrypt('Compte'))->setType(BankAccount::TYPE_CURRENT);
        $this->category = (new BankCategory())->setUser($this->user)->setName('Divers')->setType(BankCategory::TYPE_EXPENSE);
        foreach ([$this->user, $this->account, $this->category, (new BankCategory())->setUser($this->user)->setName('Alimentation')->setType(BankCategory::TYPE_EXPENSE)] as $entity) {
            $this->manager->persist($entity);
        }
        $this->manager->flush();
        static::getContainer()->get(CourseCategorySeeder::class)->ensureForUser($this->user);
        $this->operation(1.0, '2026-06-01');
        $this->client->loginUser($this->user);
        $this->folder = sys_get_temp_dir() . '/course-chiffres-' . bin2hex(random_bytes(4));
        mkdir($this->folder);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->folder . '/*') ?: []);
        @rmdir($this->folder);
        foreach ($this->programs as $name => [$env, $server]) {
            [$_ENV[$name], $_SERVER[$name]] = [$env, $server];
            if ($env === null) {
                unset($_ENV[$name]);
            }
            if ($server === null) {
                unset($_SERVER[$name]);
            }
        }
        parent::tearDown();
    }

    private function encrypt(string $text): string
    {
        return static::getContainer()->get(BankEncryptionService::class)->encrypt($text) ?? '';
    }

    private function operation(float $amount, string $date = '2026-09-07'): void
    {
        $this->manager->persist((new BankTransaction())->setUser($this->user)->setAccount($this->account)->setCategory($this->category)->setDate(new \DateTime($date))
            ->setEncryptedLabel($this->encrypt('CB MAGASIN'))->setSignedAmount($amount, BankTransaction::TYPE_EXPENSE)->setStatus(BankTransaction::STATUS_REAL)->setSource(BankTransaction::SOURCE_IMPORT));
        $this->manager->flush();
    }

    /** Un ticket d'un montant encore jamais employe, dont l'operation est dans la Banque et le magasin connu. */
    private function receipt(string $shop, string $wrong = ''): string
    {
        $price = 2.0 + 0.11 * ++$this->rank;
        $amount = 2 * $price;
        $write = static fn (float $value): string => number_format($value, 2, ',', '');
        $text = strtr(self::SHOPS[$shop], [
            '{N}' => 'ARTICLE ' . strtoupper(substr(strtr(md5((string) $this->rank), '0123456789', 'ghijklmnop'), 0, 7)),
            '{Q}' => $wrong === 'quantite' ? '3' : '2',
            '{P}' => $write($wrong === 'prix' ? $price + 1 : $price),
            '{A}' => $write($amount),
            '{T}' => $write($amount + 3.2),
        ]);
        $this->known($text);

        return $text;
    }

    private function known(string $text): void
    {
        foreach ((new CourseReceiptParser())->parseAll($text) as $read) {
            $this->operation((float) $read->total);
            $this->manager->persist((new CourseStore())->setUser($this->user)->setEncryptedName($this->encrypt((string) $read->storeNameGuess))->setChain($read->chain ?? 'Épicerie')->setCountry($read->country ?? 'FR'));
            $this->manager->flush();
        }
    }

    private function upload(string $name, string $content): void
    {
        file_put_contents($this->folder . '/' . $name, $content);
        $form = $this->client->request('GET', '/courses/upload')->filter('main form')->form();
        $field = $form->get('course_receipt_upload[file]');
        self::assertInstanceOf(\Symfony\Component\DomCrawler\Field\FileFormField::class, $field);
        $field->upload($this->folder . '/' . $name);
        $this->client->submit($form);
        self::assertResponseRedirects();
        unlink($this->folder . '/' . $name);
    }

    private function importFolder(): void
    {
        $command = new CommandTester((new Application(static::$kernel))->find('app:courses:import-folder'));
        $command->execute(['folder' => $this->folder, '--confirm-sure' => true]);
        $command->assertCommandIsSuccessful();
        array_map('unlink', glob($this->folder . '/*') ?: []);
    }

    /** @return list<CourseReceipt> dans l'ordre de leur arrivee */
    private function receipts(): array
    {
        $this->manager->clear();
        $this->user = $this->manager->find(User::class, $this->user->getId()) ?? $this->user;
        $this->account = $this->manager->find(BankAccount::class, $this->account->getId()) ?? $this->account;
        $this->category = $this->manager->find(BankCategory::class, $this->category->getId()) ?? $this->category;

        return $this->manager->getRepository(CourseReceipt::class)->findBy([], ['id' => 'ASC']);
    }

    /** @return iterable<string, array{string}> */
    public static function shops(): iterable
    {
        foreach (array_keys(self::SHOPS) as $shop) {
            yield $shop => [$shop];
        }
    }

    /** @dataProvider shops */
    public function testOnlyAReceiptWhoseFiguresMultiplyIsConfirmedWithoutReview(string $shop): void
    {
        $expected = $found = [];
        foreach (['', 'quantite', 'prix'] as $wrong) {
            $this->upload('envoi' . $wrong . '.txt', $this->receipt($shop, $wrong));
            $this->receipts();
            file_put_contents($this->folder . '/dossier' . $wrong . '.txt', $this->receipt($shop, $wrong));
            $this->importFolder();
            $this->receipts();
            array_push($expected, $wrong === '', $wrong === '');
        }
        foreach ($this->receipts() as $receipt) {
            $found[] = $receipt->isConfirmed() ? true : (str_contains(implode(' ', $receipt->getReadingNotes()), 'pour un montant lu de') ? false : implode(' ', $receipt->getReadingNotes()));
        }
        self::assertSame($expected, $found);
    }

    public function testAnAuchanDiscountIsConfirmedOnlyWhenItIsTheOnePrinted(): void
    {
        $text = "Auchan\nHôte(sse) : Lea\n*PAIN COMPLET.. 1*3,20 3,20\nArticles avec Remise\nBONBONS EXEMPLE.. 1*1,79 %s\nBONBONS EXEMPLE.. -0,54\nTOTAL REMISES -0,54\nTotal %s\nReçu CARTE BANCAIRE %2\$s\nLe 05/09/2026 12:10\nwaaoh";
        foreach ([sprintf($text, '1,25', '4,45'), sprintf($text, '1,75', '4,95')] as $rank => $receipt) {
            $this->known($receipt);
            $this->upload('remise' . $rank . '.txt', $receipt);
            $this->receipts();
        }
        self::assertSame([true, false], array_map(static fn (CourseReceipt $receipt): bool => $receipt->isConfirmed(), $this->receipts()));
    }

    private function image(string $text, bool $readable = true): string
    {
        $lines = explode("\n", $text);
        $image = imagecreatetruecolor(1000, 80 + 52 * count($lines));
        self::assertNotFalse($image);
        imagefill($image, 0, 0, 0xFFFFFF);
        foreach ($readable ? $lines : [] as $rank => $line) {
            imagettftext($image, 26, 0, 40, 70 + 52 * $rank, 0x1E1E1E, dirname(__DIR__, 2) . '/vendor/dompdf/dompdf/lib/fonts/DejaVuSansMono.ttf', $line);
        }
        ob_start();
        imagepng($image);

        return '<img style="width:520px" src="data:image/png;base64,' . base64_encode((string) ob_get_clean()) . '">';
    }

    /** @param list<string> $pages code HTML de chaque page */
    private function pdf(array $pages): string
    {
        $pdf = new Dompdf();
        $pdf->loadHtml(implode('<div style="page-break-before:always"></div>', $pages));
        $pdf->setPaper('A4');
        $pdf->render();

        return (string) $pdf->output();
    }

    private static function text(string $text): string
    {
        return '<pre style="font-family:DejaVu Sans Mono;font-size:11px">' . htmlspecialchars($text) . '</pre>';
    }

    private function needsPageImages(): void
    {
        $path = $this->folder . '/essai.pdf';
        file_put_contents($path, $this->pdf([$this->image('PAIN 2,00')]));
        try {
            $optical = static::getContainer()->get(ImageTextExtractor::class);
            $read = static::getContainer()->get(PdfTextExtractor::class)->withPageImages($path, static fn (array $pages): string => $optical->extract($pages[0]));
        } catch (\Throwable) {
            $read = '';
        }
        unlink($path);
        if (!str_contains($read, '2,00')) {
            self::markTestSkipped('Ghostscript ou Tesseract n\'est pas installé ici.');
        }
    }

    /** @return list<array{?float, int, bool, bool}> total lu, nombre de lignes, confirme, remarque sur une page */
    private function readPdf(string $content): array
    {
        file_put_contents($this->folder . '/pages.pdf', $content);
        $this->importFolder();

        return array_map(static fn (CourseReceipt $receipt): array => [$receipt->getDetectedTotal(), $receipt->getLines()->count(), $receipt->isConfirmed(), array_filter($receipt->getReadingNotes(), CourseReceiptParser::isPageNote(...)) !== []], $this->receipts());
    }

    public function testAScannedReceiptBehindATextReceiptIsItsOwnReceipt(): void
    {
        $this->needsPageImages();
        [$first, $second] = [$this->receipt('Lidl'), $this->receipt('Lidl')];
        self::assertSame([[7.42, 2, true, false], [7.64, 2, true, false]], $this->readPdf($this->pdf([self::text($first), $this->image($second)])));
        // Chaque ticket ne relit que sa page.
        foreach ($this->receipts() as $rank => $receipt) {
            self::assertSame($rank + 1, $receipt->getFilePart());
        }
    }

    public function testAHeaderAboveAScanIsReadOnItsImage(): void
    {
        $this->needsPageImages();
        self::assertSame([[7.42, 2, true, false]], $this->readPdf($this->pdf(['<p>Votre ticket de caisse du 05/09/2026</p>' . $this->image($this->receipt('Lidl'))])));
    }

    public function testAPageThatCannotBeReadKeepsTheReceiptToReview(): void
    {
        $this->needsPageImages();
        self::assertSame([[7.42, 2, false, true]], $this->readPdf($this->pdf([self::text($this->receipt('Lidl')), $this->image("x\nx\nx\nx\nx\nx\nx\nx\nx\nx", false)])));
    }

    public function testATextPageWithALogoIsNotReadOnItsImage(): void
    {
        ob_start();
        imagepng(imagecreatetruecolor(200, 100));
        $logo = '<img style="width:90px" src="data:image/png;base64,' . base64_encode((string) ob_get_clean()) . '">';
        file_put_contents($this->folder . '/facture.pdf', $this->pdf([$logo . self::text($this->receipt('Lidl')), $logo . '<p>Conditions generales de vente du magasin, page 2 sur 2</p>']));
        $extractor = static::getContainer()->get(PdfTextExtractor::class);
        self::assertSame([], $extractor->imagePages($this->folder . '/facture.pdf'));
        self::assertTrue($extractor->hasNativeText($this->folder . '/facture.pdf'));
    }

    /** @return iterable<string, array{string, string, string}> champ, saisie, message */
    public static function refusals(): iterable
    {
        yield 'quantite nulle' => ['quantity', '0', 'doit avoir une quantité positive'];
        yield 'quantite arrondie a zero' => ['quantity', '0,0004', 'doit avoir une quantité positive'];
        yield 'contenu arrondi a zero' => ['contentQuantity', '0,0004', 'doit être un nombre plus grand que zéro'];
        yield 'contenu d\'un nouvel article arrondi a zero' => ['newEach', '0,0004', 'doit être un nombre plus grand que zéro'];
        yield 'contenu en notation scientifique' => ['contentQuantity', '1e3', FrenchNumber::refusal('1e3')];
        yield 'contenu sans fin' => ['contentQuantity', str_repeat('9', 400), FrenchNumber::refusal(str_repeat('9', 400))];
    }

    /** @dataProvider refusals */
    public function testARefusedValueComesBackAsTyped(string $field, string $typed, string $message): void
    {
        $this->upload('relire.txt', $this->receipt('Lidl', 'quantite'));
        $receipt = $this->receipts()[0];
        $form = $this->client->request('GET', '/courses/receipts/' . $receipt->getPublicId() . '/review')->filterXPath('//form[.//*[@name="lines[0][rawLabel]"]]')->form();
        $values = $form->getPhpValues();
        $values['lines'][0] = [$field => $typed, 'contentUnit' => 'g'] + ($field === 'newEach' ? ['newCreate' => '1', 'newProductName' => 'Article', 'newContentUnit' => 'g'] : []) + $values['lines'][0];
        $page = $this->client->request('POST', $form->getUri(), $values);
        self::assertFalse($this->client->getResponse()->isRedirection());
        self::assertStringContainsString($message, html_entity_decode((string) $this->client->getResponse()->getContent(), \ENT_QUOTES));
        self::assertSame($typed, $page->filter('[name="lines[0][' . $field . ']"]')->attr('value'));
        self::assertTrue($this->receipts()[0]->isPendingReview());
    }

    /** Un champ de quantite vide vaut toujours un exemplaire. */
    public function testAnEmptyQuantityIsOne(): void
    {
        $this->upload('relire.txt', $this->receipt('Lidl', 'quantite'));
        $form = $this->client->request('GET', '/courses/receipts/' . $this->receipts()[0]->getPublicId() . '/review')->filterXPath('//form[.//*[@name="lines[0][rawLabel]"]]')->form();
        $values = $form->getPhpValues();
        $values['lines'][0] = ['quantity' => ''] + $values['lines'][0];
        $page = $this->client->request('POST', $form->getUri(), $values);
        self::assertStringNotContainsString('quantité positive', $page->text(''));
    }

    public function testTheContentFilterKeepsATypedText(): void
    {
        $filter = null;
        foreach (static::getContainer()->get(CourseExtension::class)->getFilters() as $one) {
            $filter = $one->getName() === 'course_input_number' ? $one->getCallable() : $filter;
        }
        self::assertIsCallable($filter);
        self::assertSame(['', '1e3', '0,25', ' 12 ', '1,15', '250'], array_map($filter, [null, '1e3', '0,25', ' 12 ', 1.15, 250.0]));
    }

    /** Une seule piece vaut exactement son montant; deux centimes d'ecart restent admis pour plusieurs. */
    public function testASinglePieceCostsExactlyItsAmount(): void
    {
        $text = "Lidl\nFR-99000 EXEMPLEVILLE\nArticle P.U.EUR Qté EUR\nPAIN COMPLET 3,20 1 3,20 A\n%s A\nA payer %s\nCarte %2\$s\n4195 127750/01/33/02 05.09.26 19:08:13\nlidl.fr";
        foreach ([sprintf($text, 'ARTICLE ABCD 1,87 1 1,88', '5,08'), sprintf($text, 'ARTICLE EFGH 1,87 2 3,75', '6,95')] as $rank => $receipt) {
            $this->known($receipt);
            $this->upload('piece' . $rank . '.txt', $receipt);
            $this->receipts();
        }
        self::assertSame([false, true], array_map(static fn (CourseReceipt $receipt): bool => $receipt->isConfirmed(), $this->receipts()));
        // La regle du montant vaut aussi pour une ligne enregistree comme sure avant elle.
        $manager = $this->manager;
        $receipt = $this->receipts()[0];
        $receipt->getLines()[1]?->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH);
        $manager->flush();
        $outcome = static::getContainer()->get(CourseReceiptAutoConfirmer::class)->attempt($this->user, $receipt);
        self::assertStringContainsString('pour un montant lu de 1,88', $outcome['reason']);
    }

    /** Une ligne deja enregistree dont la consigne ne se multiplie pas garde le ticket a relire. */
    public function testAStoredDepositIsCompared(): void
    {
        $this->upload('consigne.txt', $this->receipt('Kaufland, consigne', 'quantite'));
        $lines = $this->receipts()[0]->getLines();
        self::assertSame([CourseReceiptLine::KIND_DEPOSIT, 3.0, 2.11, 4.22], [$lines[0]?->getKind(), $lines[0]?->getQuantity(), $lines[0]?->getUnitPrice(), $lines[0]?->getLineTotal()]);
        $receipt = $this->receipts()[0];
        $receipt->getLines()[0]?->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH);
        $this->manager->flush();
        $outcome = static::getContainer()->get(CourseReceiptAutoConfirmer::class)->attempt($this->user, $receipt);
        self::assertStringContainsString('pour un montant lu de 4,22', $outcome['reason']);
    }
}
