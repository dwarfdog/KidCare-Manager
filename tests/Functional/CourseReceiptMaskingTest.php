<?php

namespace App\Tests\Functional;

use App\Entity\CourseAiUsage;
use App\Entity\CourseReceipt;
use App\Entity\User;
use App\Model\CourseParsedLine;
use App\Model\CourseParsedReceipt;
use App\Repository\CourseSettingsRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\Ai\CourseAiException;
use App\Service\Course\Ai\CourseAiReader;
use App\Service\Course\Ai\CourseReceiptImageMasker;
use App\Service\Course\Ai\CourseReceiptLabels;
use App\Service\Course\Ai\CourseReceiptRedactor;
use App\Service\Course\Ai\CourseWithheldLines;
use App\Service\Course\CourseReceiptFilePreparer;
use App\Service\Course\CourseReceiptImportService;
use App\Service\Course\ImageTextExtractor;
use App\Service\Course\PdfTextExtractor;
use App\Tests\Support\FakeReceiptAiClient;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Dompdf\Dompdf;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Image d'un ticket preparee pour un service exterieur, avec la vraie lecture optique.
 *
 * Le ticket est invente.
 */
final class CourseReceiptMaskingTest extends KernelTestCase
{
    private const FONT = '/vendor/dompdf/dompdf/lib/fonts/DejaVuSansMono.ttf';
    private const ENDING = ['TOTAL A PAYER          99,00 EUR', 'CARTE BANCAIRE         99,00 EUR', 'Montant TVA             0,57 EUR', 'Mme Jeanne DUPONTEL', 'Ticket client', 'Merci de votre visite'];
    private const LINES = ['SUPERMARCHE EXEMPLE', 'Ticket client', 'LAIT DEMI ECREME 1L     1,15 A', 'PAIN COMPLET            2,30 A', 'POMMES GOLDEN           3,45 A', 'CAFE MOULU 250G         4,10 A',
        'TOTAL A PAYER          11,00 EUR', 'CARTE BANCAIRE         11,00 EUR', 'Montant TVA             0,57 EUR', 'Mme Jeanne DUPONTEL', 'Votre carte Lidl Plus', 'N° 2990001234567', 'Merci de votre visite'];

    private string $folder;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->folder = sys_get_temp_dir() . '/masquage_' . bin2hex(random_bytes(4));
        mkdir($this->folder);
        try {
            $this->read($this->receipt(0, 0));
        } catch (\Throwable) {
            self::markTestSkipped('Tesseract n\'est pas installé ici.');
        }
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->folder . '/*') ?: []);
        @rmdir($this->folder);
        parent::tearDown();
    }

    /** @return iterable<string, array{int}> */
    public function angles(): iterable
    {
        foreach ([0, 7, -7, 12, 90, 180, 270] as $angle) {
            yield $angle . ' degres' => [$angle];
        }
    }

    /** @dataProvider angles */
    public function testTheReceiptLeavesUprightAndWithoutItsPersonalLinesWhateverItsAngle(int $angle): void
    {
        $result = $this->masker()->maskedImages($this->receipt($angle, 0), 'image/png', 'png');
        self::assertSame(0, $result['refused']);
        $this->assertMasked($result['images']);
    }

    /** @return iterable<string, array{string, string, string}> */
    public function formats(): iterable
    {
        yield 'PNG en gris sur 8 bits' => ['gris8', 'image/png', 'png'];
        yield 'PNG en gris sur 16 bits' => ['gris16', 'image/png', 'png'];
        yield 'PNG a palette de 256 couleurs' => ['palette', 'image/png', 'png'];
        yield 'GIF de 256 couleurs' => ['gif', 'image/gif', 'gif'];
        yield 'JPEG en CMJN' => ['cmjn', 'image/jpeg', 'jpg'];
        yield 'PNG a fond transparent' => ['transparent', 'image/png', 'png'];
    }

    /** @dataProvider formats */
    public function testThePersonalLinesAreHiddenWhateverTheImageFormat(string $format, string $mimeType, string $extension): void
    {
        $path = $format === 'cmjn' ? dirname(__DIR__) . '/Fixtures/ticket-cmjn.jpg' : $this->converted($this->receipt(0, 0), $format, $extension);
        if ($format === 'cmjn') {
            self::assertSame(4, getimagesize($path)['channels'] ?? null);
        }
        $result = $this->masker()->maskedImages($path, $mimeType, $extension);
        self::assertSame(0, $result['refused']);
        $this->assertMasked($result['images']);
    }

    /**
     * Un texte ecrit dans les points transparents ne se voit pas, et la lecture optique ne le lit pas: il ne doit pas
     * reapparaitre dans le JPEG.
     */
    public function testATextHiddenByTransparencyDoesNotComeBack(): void
    {
        $image = imagecreatefrompng($this->receipt(0, 0));
        self::assertNotFalse($image);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        $width = imagesx($image);
        $height = imagesy($image);
        $taller = imagecreatetruecolor($width, $height + 80);
        self::assertNotFalse($taller);
        imagealphablending($taller, false);
        imagesavealpha($taller, true);
        imagecopy($taller, $image, 0, 0, 0, 0, $width, $height);
        imagefilledrectangle($taller, 0, $height, $width, $height + 80, (int) imagecolorallocatealpha($taller, 255, 255, 255, 127));
        imagettftext($taller, 26, 0, 40, $height + 50, -(int) imagecolorallocatealpha($taller, 0, 0, 0, 127), dirname(__DIR__, 2) . self::FONT, 'Mme Jeanne DUPONTEL');
        $path = $this->folder . '/cache.png';
        imagepng($taller, $path);
        $result = $this->masker()->maskedImages($path, 'image/png', 'png');
        self::assertSame(0, $result['refused']);
        $this->assertMasked($result['images']);
    }

    public function testTheCustomerBlockTheThanksAndTheContactsAreHidden(): void
    {
        $lines = ['SUPERMARCHE EXEMPLE', 'Tel 03 88 12 34 56', 'CLIENT M. JEAN DUPONTEL', '12 RUE DES LILAS', '67350 PFAFFENHOFFEN', 'LAIT DEMI ECREME 1L     1,15 A', 'PAIN COMPLET            2,30 A', 'POMMES GOLDEN           3,45 A', 'CAFE MOULU 250G         4,10 A',
            'TOTAL A PAYER          11,00 EUR', 'CARTE BANCAIRE         11,00 EUR', 'Montant TVA             0,57 EUR', 'Kunde: Hans Tannenbaum', 'Lindenstr. 47', '77694 Kehl', 'jean.dupontel@example.com', 'Ticket client', 'Merci Jean DUPONTEL', 'Merci de votre visite'];
        $result = $this->masker()->maskedImages($this->receipt(0, 0, $lines), 'image/png', 'png');
        self::assertSame(0, $result['refused']);
        self::assertCount(1, $result['images']);
        $path = $this->folder . '/envoi.jpg';
        file_put_contents($path, (string) base64_decode($result['images'][0]['data'], true));
        $text = $this->read($path);
        self::assertDoesNotMatchRegularExpression('/jean|dupon|lilas|pfaff|hans|tannen|linden|kehl|@|example\.com|12 34/i', $text);
        foreach (['SUPERMARCHE', 'LAIT DEMI', 'PAIN COMPLET', 'POMMES', 'CAFE', 'TOTAL', 'CARTE BANCAIRE', 'Ticket client', 'Merci de votre visite'] as $kept) {
            self::assertStringContainsStringIgnoringCase($kept, $text);
        }
    }

    public function testAnArticleThatStartsLikeATitleStaysVisible(): void
    {
        $lines = ['SUPERMARCHE EXEMPLE', 'MR PROPRE CITRON        2,108', 'LAIT DEMI ECREME 1L     1,15 A', 'PAIN COMPLET            2,30 A', 'POMMES GOLDEN           3,45 A', 'CAFE MOULU 250G         4,10 A', 'TOTAL A PAYER          13,10 EUR', 'Montant TVA             0,57 EUR', 'Mme Jeanne DUPONTEL', '12 RUE DES LILAS', 'Ticket client', 'Merci de votre visite'];
        $result = $this->masker()->maskedImages($this->receipt(0, 0, $lines), 'image/png', 'png');
        self::assertSame(0, $result['refused']);
        self::assertCount(1, $result['images']);
        $path = $this->folder . '/envoi.jpg';
        file_put_contents($path, (string) base64_decode($result['images'][0]['data'], true));
        $text = $this->read($path);
        self::assertStringContainsString('PROPRE CITRON', $text);
        self::assertDoesNotMatchRegularExpression('/jeanne|dupon|lilas/i', $text);
    }

    public function testTheCustomerNumberIsHidden(): void
    {
        $lines = ['SUPERMARCHE EXEMPLE', 'N° client : 471147', 'LAIT DEMI ECREME 1L     1,15 A', 'PAIN COMPLET            2,30 A', 'POMMES GOLDEN           3,45 A', 'CAFE MOULU 250G         4,10 A', 'TOTAL A PAYER          11,00 EUR', 'Montant TVA             0,57 EUR',
            'Kundennummer: 471147', 'Kd-Nr 471147', 'Client N° 471147', 'Kunde 471147', 'Numéro client', '471147', 'Kunden-Nr. 471147     1,50 EUR', 'Ticket client', 'Merci de votre visite'];
        $result = $this->masker()->maskedImages($this->receipt(0, 0, $lines), 'image/png', 'png');
        self::assertSame(0, $result['refused']);
        self::assertCount(1, $result['images']);
        $path = $this->folder . '/envoi.jpg';
        file_put_contents($path, (string) base64_decode($result['images'][0]['data'], true));
        $text = $this->read($path);
        self::assertDoesNotMatchRegularExpression('/4711|1147/', $text);
        foreach (['SUPERMARCHE', 'LAIT DEMI', 'PAIN COMPLET', 'POMMES', 'CAFE', 'TOTAL', '1,50', 'Ticket client', 'Merci de votre visite'] as $kept) {
            self::assertStringContainsStringIgnoringCase($kept, $text);
        }
    }

    public function testAnAreaThatCannotBeCoveredIsReported(): void
    {
        $full = imagecreate(300, 300);
        self::assertNotFalse($full);
        for ($grey = 0; $grey < 256; ++$grey) {
            imagecolorallocate($full, $grey, $grey, 0);
        }
        self::assertFalse(imagecolorallocate($full, 255, 255, 255));
        $covers = new \ReflectionMethod(CourseReceiptImageMasker::class, 'covers');
        $area = ['left' => 20, 'top' => 20, 'right' => 120, 'bottom' => 60];
        self::assertFalse($covers->invoke(null, $full, $area, 0));
        $true = imagecreatetruecolor(300, 300);
        self::assertNotFalse($true);
        self::assertTrue($covers->invoke(null, $true, $area, (int) imagecolorallocate($true, 255, 255, 255)));
    }

    public function testABlurredReceiptIsNotSentAtAll(): void
    {
        self::assertSame(['images' => [], 'refused' => 1, 'reasons' => [CourseReceiptImageMasker::REASON_ILLEGIBLE], 'text' => null], $this->masker()->maskedImages($this->receipt(0, 40), 'image/png', 'png'));
    }

    public function testAPictureThatIsNotAReceiptIsNotSentEither(): void
    {
        self::assertSame(['images' => [], 'refused' => 1, 'reasons' => [CourseReceiptImageMasker::REASON_NO_RECEIPT_WORDS], 'text' => null], $this->masker()->maskedImages($this->receipt(0, 0, ['Mme Jeanne DUPONTEL', '12 rue des Lilas', '67000 EXEMPLEVILLE', 'Bonjour, voici une lettre', 'elle parle des vacances', 'dans une maison blanche']), 'image/png', 'png'));
    }

    /** Le nom annonce part, le montant de sa ligne reste visible. */
    public function testAnAnnouncedNameIsHiddenBesideItsAmount(): void
    {
        $lines = ['SUPERMARCHE EXEMPLE', 'LAIT DEMI ECREME 1L     1,15 A', 'PAIN COMPLET            2,30 A', 'Client : DUPONTEL       24,90', 'Titulaire : DUPONTEL    13,70', 'Nom : DUPONTEL', 'Carte 4970 1234 5678 9012', 'TOTAL A PAYER          11,00 EUR', 'Montant TVA             0,57 EUR', 'Ticket client', 'Merci de votre visite'];
        $result = $this->masker()->maskedImages($this->receipt(0, 0, $lines), 'image/png', 'png');
        self::assertSame([], $result['reasons']);
        $path = $this->folder . '/envoi.jpg';
        file_put_contents($path, (string) base64_decode($result['images'][0]['data'], true));
        $text = $this->read($path);
        self::assertDoesNotMatchRegularExpression('/dupon|4970|5678/i', $text);
        self::assertStringContainsString('24,90', $text);
        self::assertStringContainsString('13,70', $text);
        self::assertStringContainsString('PAIN COMPLET', $text);
    }

    /** @return iterable<string, array{string, string}> */
    public function refusedFiles(): iterable
    {
        yield 'TIFF' => ['tiff', CourseReceiptImageMasker::REASON_FORMAT];
        yield 'GIF anime' => ['gif', CourseReceiptImageMasker::REASON_FORMAT];
        yield 'JPEG coupe' => ['jpeg', CourseReceiptImageMasker::REASON_INCOMPLETE];
        yield 'PNG coupe' => ['png', CourseReceiptImageMasker::REASON_INCOMPLETE];
        yield 'image trop grande' => ['grande', CourseReceiptImageMasker::REASON_TOO_LARGE];
    }

    /** @dataProvider refusedFiles */
    public function testARefusedImageGivesItsTrueReason(string $case, string $reason): void
    {
        $source = $this->receipt(0, 0);
        $image = imagecreatefrompng($source);
        self::assertNotFalse($image);
        $path = $this->folder . '/refus';
        [$content, $type, $extension] = match ($case) {
            // En-tete d'un TIFF: aucun decodeur n'est appele avant le refus.
            'tiff' => ["II*\0" . str_repeat("\0", 200), 'image/tiff', 'tif'],
            'gif' => [$this->animatedGif($image), 'image/gif', 'gif'],
            'jpeg' => [substr($this->written(static fn (string $to): bool => imagejpeg($image, $to)), 0, 20000), 'image/jpeg', 'jpg'],
            'png' => [substr((string) file_get_contents($source), 0, 8000), 'image/png', 'png'],
            // Un PNG qui annonce 30000 sur 30000 points.
            default => [substr_replace((string) file_get_contents($source), pack('NN', 30000, 30000), 16, 8), 'image/png', 'png'],
        };
        file_put_contents($path, $content);
        $limit = (string) ini_get('memory_limit');
        ini_set('memory_limit', '1G');
        try {
            self::assertSame(['images' => [], 'refused' => 1, 'reasons' => [$reason], 'text' => null], $this->masker()->maskedImages($path, $type, $extension));
        } finally {
            ini_set('memory_limit', $limit);
        }
    }

    /** L'image depasse la memoire permise telle quelle, mais pas une fois reduite: elle part, masquee. */
    public function testALargeImageIsReducedThenMasked(): void
    {
        $image = imagecreatefrompng($this->receipt(0, 0));
        self::assertNotFalse($image);
        $limit = (string) ini_get('memory_limit');
        ini_set('memory_limit', '-1');
        $path = $this->folder . '/grande.jpg';
        $large = imagescale($image, 5400);
        self::assertNotFalse($large);
        imagejpeg($large, $path, 80);
        $points = imagesx($large) * imagesy($large);
        imagedestroy($large);
        gc_collect_cycles();
        gc_mem_caches();
        try {
            ini_set('memory_limit', (string) (memory_get_usage(true) + 9 * $points));
            self::assertFalse(CourseReceiptFilePreparer::fitsInMemory((string) file_get_contents($path)));
            $result = $this->masker()->maskedImages($path, 'image/jpeg', 'jpg');
        } finally {
            ini_set('memory_limit', $limit);
        }
        self::assertSame([], $result['reasons']);
        $this->assertMasked($result['images']);
    }

    /** Une image couchee et penchee, ouverte dans une memoire trop juste pour ses copies tournees, ne l'epuise pas: elle est reduite, ou refusee. */
    public function testAnImageToTurnNeverExhaustsTheMemory(): void
    {
        $image = imagecreatefrompng($this->receipt(93, 0));
        self::assertNotFalse($image);
        $limit = (string) ini_get('memory_limit');
        ini_set('memory_limit', '-1');
        $path = $this->folder . '/couchee.jpg';
        $large = imagescale($image, (int) (imagesx($image) * sqrt(8_900_000 / (imagesx($image) * imagesy($image)))));
        self::assertNotFalse($large);
        imagejpeg($large, $path, 85);
        $points = imagesx($large) * imagesy($large);
        unset($image, $large);
        $masker = $this->masker();
        try {
            foreach ([10.2, 10.6, 11.0, 12.0, 14.0, 18.0] as $bytes) {
                gc_collect_cycles();
                gc_mem_caches();
                ini_set('memory_limit', (string) (int) (memory_get_usage(true) + $bytes * $points + 16 * 1024 * 1024));
                self::assertTrue(CourseReceiptFilePreparer::fitsInMemory((string) file_get_contents($path)));
                $result = $masker->maskedImages($path, 'image/jpeg', 'jpg');
                ini_set('memory_limit', '-1');
                self::assertContains($result['reasons'], [[], [CourseReceiptImageMasker::REASON_TOO_LARGE]]);
                if ($result['images'] !== []) {
                    $this->assertMasked($result['images']);
                }
                unset($result);
            }
            self::assertTrue(true);
        } finally {
            ini_set('memory_limit', $limit);
        }
    }

    /** Les mots de ticket sont comptes sur la photo entiere: le morceau qui n'a que des articles part aussi, masque. */
    public function testAPieceWithOnlyArticlesLeavesWithTheOtherPiece(): void
    {
        $left = [...self::articles('GAUCHE', 28), 'Mme Jeanne DUPONTEL', '12 RUE DES LILAS', ...self::articles('GAUCHE', 28)];
        $result = $this->masker()->maskedImages($this->sideBySide($left, [...self::articles('DROITE', 30), ...self::ENDING]), 'image/png', 'png');
        self::assertSame([0, []], [$result['refused'], $result['reasons']]);
        $text = $this->sent($result['images']);
        self::assertStringContainsString('GAUCHE', $text);
        self::assertStringContainsString('DROITE', $text);
        self::assertStringContainsString('TOTAL', $text);
        self::assertLessThan(strpos($text, 'DROITE'), strpos($text, 'GAUCHE'));
        self::assertDoesNotMatchRegularExpression('/jeanne|dupon|lilas/i', $text);
    }

    /**
     * Un long ticket en image: chaque article est dans une seule partie, en image comme en texte, dans l'ordre; les lignes
     * personnelles sont masquees dans la partie ou elles sont. Un ticket court n'est pas coupe.
     */
    public function testALongReceiptIsCutBetweenItsArticles(): void
    {
        $articles = array_map(static fn (int $rank): string => sprintf('ARTICLE REF%04d %8s A', $rank, number_format(1 + $rank / 100, 2, ',', '')), range(1, 130));
        array_splice($articles, 30, 0, ['Mme Jeanne DUPONTEL']);
        $file = $this->receipt(0, 0, ['SUPERMARCHE EXEMPLE', 'Ticket client', ...$articles, ...self::ENDING]);
        $result = $this->masker()->maskedParts($file, 'image/png', 'png');
        self::assertSame([], $result['reasons']);
        self::assertCount(2, $result['parts']);
        $written = $shown = [];
        foreach ($result['parts'] as $part) {
            self::assertLessThanOrEqual(8, count($part['images']));
            $sent = $this->sent($part['images']);
            self::assertDoesNotMatchRegularExpression('/jeanne|dupon/i', $sent . $part['text']);
            // La lecture optique confond parfois le zero et la lettre O dans une reference, ou ajoute un zero: le rang compte.
            preg_match_all('/REF([\dO]+)/', $part['text'], $inText);
            preg_match_all('/REF([\dO]+)/', $sent, $inImage);
            $rank = static fn (string $read): int => (int) str_replace('O', '0', $read);
            array_push($written, ...array_map($rank, $inText[1]));
            // Les bandes d'une meme partie se chevauchent: un article peut y etre deux fois.
            array_push($shown, ...array_values(array_unique(array_map($rank, $inImage[1]))));
        }
        $expected = range(1, 130);
        self::assertSame($expected, $written);
        self::assertSame($expected, $shown);
        self::assertStringContainsString('SUPERMARCHE EXEMPLE', $result['parts'][0]['text']);
        self::assertStringContainsString('TOTAL A PAYER', str_replace('À', 'A', $result['parts'][1]['text']));

        self::assertSame([], $this->masker()->maskedParts($this->receipt(0, 0), 'image/png', 'png')['parts']);
    }

    public function testALetterBesideAReceiptDoesNotLeave(): void
    {
        $letter = [];
        foreach (range(1, 14) as $ignored) {
            array_push($letter, 'Bonjour chers voisins du quartier', 'nous partons bientot en vacances', 'dans une grande maison blanche', 'les enfants jouent sur la plage');
        }
        $result = $this->masker()->maskedImages($this->sideBySide($letter, [...self::articles('DROITE', 30), ...self::ENDING]), 'image/png', 'png');
        self::assertSame([1, [CourseReceiptImageMasker::REASON_NO_RECEIPT_WORDS]], [$result['refused'], $result['reasons']]);
        $text = $this->sent($result['images']);
        self::assertStringContainsString('DROITE', $text);
        self::assertDoesNotMatchRegularExpression('/voisins|vacances|maison|plage/i', $text);
        // Le texte rendu est celui du seul morceau rendu.
        self::assertStringContainsString('DROITE', (string) $result['text']);
        self::assertDoesNotMatchRegularExpression('/voisins|vacances|maison|plage/i', (string) $result['text']);
    }

    /**
     * Ce qui part selon la cause: une partie ecartee ne part ni en image ni en texte; un document qui n'est pas un ticket
     * ne laisse rien partir; a la demande comme d'office.
     */
    public function testTheTextOfARefusedPartDoesNotLeave(): void
    {
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $manager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($manager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        $user = (new User())->setUsername('partie')->setEmail('partie@example.test')->setPassword('x');
        $receipt = (new CourseReceipt())->setUser($user)->setSourceFormat(CourseReceipt::SOURCE_PHOTO)->setStatus(CourseReceipt::STATUS_PENDING_REVIEW);
        $manager->persist($user);
        $manager->persist($receipt);
        $manager->flush();
        static::getContainer()->get(CourseSettingsRepository::class)->forUser($user)->setAiPlanChosen(15)->setAiPlanPaid(15)->setAiAutoEnabled(true);
        $manager->flush();
        $reader = static::getContainer()->get(CourseAiReader::class);
        $service = static::getContainer()->get(CourseReceiptImportService::class);
        $automatic = new \ReflectionMethod(CourseReceiptImportService::class, 'withAiReading');
        $local = new CourseParsedReceipt('Exemple', null, 100.0, [new CourseParsedLine('PAIN', 1, 'piece', 99.0, 99.0)]);
        $line = ['label' => 'PAIN', 'kind' => 'product', 'quantity' => 1, 'unit' => 'piece', 'unit_price' => 1.2, 'line_total' => 1.2, 'discount' => 0, 'barcode' => null];
        FakeReceiptAiClient::$calls = [];
        FakeReceiptAiClient::$response = ['store_name' => 'Exemple', 'chain' => null, 'country' => 'FR', 'purchase_date' => '2026-11-07', 'total_to_pay' => 50, 'lines' => [$line], 'payments' => [], 'notes' => ''];
        try {
            // Une lettre a cote d'un ticket: le ticket part, image et texte; de la lettre, rien.
            $letter = [];
            foreach (range(1, 14) as $ignored) {
                array_push($letter, 'Bonjour chers voisins du quartier', 'nous partons bientot en vacances', 'dans une grande maison blanche', 'les enfants jouent sur la plage');
            }
            $photo = $this->sideBySide($letter, [...self::articles('DROITE', 30), ...self::ENDING]);
            $whole = "nous partons bientot en vacances\nLAIT DROITE 1,10 A\nTOTAL A PAYER 99,00";
            $note = 'Une partie de l\'image de ce ticket n\'a pas été envoyée à Claude : le serveur n\'y a pas reconnu au moins 4 mots différents propres à un ticket (total, TVA, caisse…). Le texte lu sur cette partie n\'a pas été envoyé non plus.';
            self::assertSame([$note], $reader->read($user, $receipt, $whole, $photo, 'image/png', 'png', CourseAiUsage::TRIGGER_MANUAL)->warnings);
            self::assertContains($note, $automatic->invoke($service, $receipt, $local, $whole, $photo, 'image/png', 'png', CourseAiUsage::TRIGGER_AUTO)->warnings);
            self::assertCount(2, FakeReceiptAiClient::$calls);
            foreach (FakeReceiptAiClient::$calls as $call) {
                self::assertGreaterThan(0, $call['images']);
                self::assertStringContainsString('DROITE', $call['instruction']);
                self::assertStringContainsString('TOTAL', $call['instruction']);
                self::assertDoesNotMatchRegularExpression('/voisins|vacances|maison|plage|jeanne|dupon/i', $call['instruction']);
            }

            // La lecture du serveur reste affichee, en echec comme en reussite de Claude: ses lignes sont retenues, car rien ne
            // dit laquelle vient de la lettre. Celles de Claude ne viennent que du ticket.
            $answer = FakeReceiptAiClient::$response;
            $good = ['total_to_pay' => 1.2] + $answer;
            foreach (['moins bonne' => [$answer, true], 'sans ligne' => [['lines' => []] + $answer, true], 'inutilisable' => [['lines' => 'x'] + $answer, true], 'adoptee' => [$good, false]] as $case => [$response, $retained]) {
                FakeReceiptAiClient::$response = $response;
                $read = $automatic->invoke($service, $receipt, $local, $whole, $photo, 'image/png', 'png', CourseAiUsage::TRIGGER_AUTO);
                self::assertSame($retained, in_array(CourseAiReader::PART_NOT_A_RECEIPT, $read->warnings, true), $case);
                self::assertSame($retained ? 99.0 : 1.2, $read->lines[0]->lineTotal, $case);
            }
            // A la demande, sans ligne rendue: le ticket garde ses lignes, avec la remarque.
            FakeReceiptAiClient::$response = ['lines' => []] + $answer;
            $receipt->setEncryptedOcrRawText(static::getContainer()->get(BankEncryptionService::class)->encrypt($whole));
            $manager->flush();
            try {
                $service->rereadWithAi($user, $receipt, $photo, 'image/png', 'png');
                self::fail('Une lecture sans ligne n\'est pas appliquee.');
            } catch (CourseAiException) {
                self::assertSame([CourseAiReader::PART_NOT_A_RECEIPT], $receipt->getReadingNotes());
            }
            // Lu par Claude, puis relu depuis le texte: les lignes redeviennent celles du serveur, retenues.
            FakeReceiptAiClient::$response = $good;
            $service->rereadWithAi($user, $receipt, $photo, 'image/png', 'png');
            self::assertFalse(static::getContainer()->get(CourseWithheldLines::class)->isWithheld($receipt));
            self::assertTrue($service->reread($user, $receipt));
            self::assertTrue(static::getContainer()->get(CourseWithheldLines::class)->isWithheld($receipt));
            $receipt->setReadingNotes([]);
            FakeReceiptAiClient::$response = $answer;

            // Une lettre seule, bien lue: rien ne part, ni a la demande ni d'office, et la remarque le dit.
            FakeReceiptAiClient::$calls = [];
            $alone = $this->receipt(0, 0, ['Mme Jeanne DUPONTEL', '12 rue des Lilas', '67000 EXEMPLEVILLE', 'Bonjour, voici une lettre', 'elle parle des vacances', 'dans une maison blanche']);
            $receipt->setEncryptedOcrRawText(static::getContainer()->get(BankEncryptionService::class)->encrypt('elle parle des vacances'));
            foreach (range(1, 2) as $ignored) {
                try {
                    $service->rereadWithAi($user, $receipt, $alone, 'image/png', 'png');
                    self::fail('Un document qui n\'est pas un ticket ne part pas.');
                } catch (CourseAiException $exception) {
                    self::assertSame(CourseAiReader::NOT_A_RECEIPT, $exception->getMessage());
                }
            }
            self::assertSame([CourseAiReader::NOT_A_RECEIPT], $receipt->getReadingNotes());
            $kept = $automatic->invoke($service, $receipt, $local, 'elle parle des vacances', $alone, 'image/png', 'png', CourseAiUsage::TRIGGER_AUTO);
            self::assertSame([CourseAiReader::NOT_A_RECEIPT], $kept->warnings);
            self::assertSame(99.0, $kept->lines[0]->lineTotal);
            self::assertSame([], FakeReceiptAiClient::$calls);
            // Une relecture du texte garde la remarque: le fichier est le meme.
            self::assertTrue($service->reread($user, $receipt));
            self::assertContains(CourseAiReader::NOT_A_RECEIPT, $receipt->getReadingNotes());

            // Une image illisible, d'un format inconnu, trop grande ou incomplete: le texte part seul.
            $png = (string) file_get_contents($this->receipt(0, 0));
            foreach ([
                'illisible' => (string) file_get_contents($this->receipt(0, 40)),
                'format' => "II*\0" . str_repeat("\0", 200),
                'trop grande' => substr_replace($png, pack('NN', 30000, 30000), 16, 8),
                'incomplete' => substr($png, 0, 8000),
            ] as $cause => $content) {
                FakeReceiptAiClient::$calls = [];
                file_put_contents($this->folder . '/cause', $content);
                $type = $cause === 'format' ? ['image/tiff', 'tif'] : ['image/png', 'png'];
                // Une image qui ne s'ouvre pas ne juge pas le document: son texte le fait. Une image illisible laisse partir le
                // sien.
                if ($cause !== 'illisible') {
                    try {
                        $reader->read($user, $receipt, 'PENSION ALIMENTAIRE 150,00', $this->folder . '/cause', ...[...$type, CourseAiUsage::TRIGGER_MANUAL]);
                        self::fail($cause);
                    } catch (CourseAiException $exception) {
                        self::assertSame(CourseAiReader::NOT_A_RECEIPT, $exception->getMessage(), $cause);
                    }
                }
                $text = $cause === 'illisible' ? 'PAIN 1,20' : "MAGASIN EXEMPLE\nPAIN 1,20\nTOTAL 1,20 EUR\nCARTE BANCAIRE 1,20";
                $warnings = $reader->read($user, $receipt, $text, $this->folder . '/cause', ...[...$type, CourseAiUsage::TRIGGER_MANUAL])->warnings;
                self::assertCount(1, FakeReceiptAiClient::$calls, $cause);
                self::assertSame(0, FakeReceiptAiClient::$calls[0]['images'], $cause);
                self::assertStringContainsString('PAIN 1,20', FakeReceiptAiClient::$calls[0]['instruction'], $cause);
                self::assertStringEndsWith('Seul le texte lu par l\'application a été envoyé.', $warnings[0]);
            }
        } finally {
            FakeReceiptAiClient::$response = null;
            FakeReceiptAiClient::$calls = [];
        }
    }

    /**
     * Le nom et l'adresse sous 46 mots de la page de confidentialite, dans une photo et dans un PDF d'images.
     *
     * @testWith ["png"]
     *           ["jpg"]
     *           ["pdf"]
     */
    public function testTheAnswerUnderAnAnnouncementIsHidden(string $format): void
    {
        $masker = $format === 'pdf' ? $this->pdfMasker() : $this->masker();
        $words = [];
        foreach (['person' => 10, 'action' => 6, 'pickup' => 3, 'place' => 8, 'cashier' => 8, 'weak' => 6, 'fact' => 5] as $kind => $count) {
            $words = [...$words, ...array_slice(CourseReceiptLabels::listed()[$kind], 0, $count)];
        }
        self::assertCount(46, $words);
        $names = ['A. TESTOVAL', 'Anne et Paul TESTOVAL', '12 Anne TESTOVAL', 'TESTOVAL', '(Anne TESTOVAL)'];
        $seen = [];
        foreach (array_chunk($words, $format === 'pdf' ? 4 : 8) as $rank => $chunk) {
            $lines = ['SUPERMARCHE EXEMPLE', '12 RUE DU COMMERCE', '67500 HAGUENAU'];
            foreach ($chunk as $index => $word) {
                array_push($lines, ucfirst($word) . ' :', $names[($rank + $index) % 5], '8 rue des Testovals', '67170 TESTOVAL', sprintf('RIZ BLANC 1KG %d         1,90 A', 10 + $index));
            }
            $image = $this->receipt(0, 0, [...$lines, 'TOTAL A PAYER          11,00 EUR', 'CARTE BANCAIRE         11,00 EUR', 'Montant TVA             0,57 EUR', 'Ticket caisse']);
            if ($format === 'jpg') {
                $source = imagecreatefrompng($image);
                self::assertNotFalse($source);
                $image = $this->folder . '/annonces' . $rank . '.jpg';
                imagejpeg($source, $image, 92);
            } elseif ($format === 'pdf') {
                $image = $this->pdf($image);
            }
            $result = $masker->maskedImages($image, ['png' => 'image/png', 'jpg' => 'image/jpeg', 'pdf' => 'application/pdf'][$format], $format);
            $text = $this->sent($result['images']);
            // Une ligne peut se lire au bas d'une bande et en haut de la suivante.
            self::assertGreaterThanOrEqual(count($chunk), preg_match_all('/RIZ BLANC/', $text), $text);
            if (preg_match_all('/.*(?:testov|anne|paul|67170).*/iu', $text, $left) > 0) {
                $seen[implode(', ', $chunk)] = $left[0];
            }
        }
        self::assertSame([], $seen);
    }

    /** « Client : » en bas d'une page, le nom et l'adresse en haut de la suivante. */
    public function testANameAtTheTopOfTheNextPageIsHidden(): void
    {
        $first = $this->receipt(0, 0, ['SUPERMARCHE EXEMPLE', ...self::articles('PREMIERE', 12), ...self::ENDING, 'Client :']);
        foreach (['A. TESTOVAL', 'Anne TESTOVAL'] as $name) {
            $second = (string) file_get_contents($this->receipt(0, 0, [$name, '8 rue des Testovals', '67170 TESTOVAL', ...self::LINES]));
            $result = $this->pdfMasker()->maskedImages($this->pdf($first, $second), 'application/pdf', 'pdf');
            self::assertSame(0, $result['refused']);
            $text = $this->sent($result['images']);
            self::assertStringContainsString('PREMIERE', $text);
            self::assertStringContainsString('POMMES GOLDEN', $text);
            self::assertDoesNotMatchRegularExpression('/testov|67170/i', $text);
        }
    }

    /** « Client : » en bas du premier morceau, le nom en haut du second: le nom est couvert. */
    public function testANameJustAfterACutIsHidden(): void
    {
        $image = $this->sideBySide([...self::articles('GAUCHE', 57), 'Client :'], ['Jean DUPONTEL', ...self::articles('DROITE', 30), ...self::ENDING]);
        $result = $this->masker()->maskedImages($image, 'image/png', 'png');
        self::assertSame(0, $result['refused']);
        $text = $this->sent($result['images']);
        self::assertStringContainsString('GAUCHE', $text);
        self::assertStringContainsString('DROITE', $text);
        self::assertDoesNotMatchRegularExpression('/jean|dupon/i', $text);
    }

    public function testTwoPiecesWithoutReceiptWordsDoNotLeave(): void
    {
        $result = $this->masker()->maskedImages($this->sideBySide(self::articles('GAUCHE', 58), self::articles('DROITE', 36)), 'image/png', 'png');
        self::assertSame(['images' => [], 'refused' => 2, 'reasons' => [CourseReceiptImageMasker::REASON_NO_RECEIPT_WORDS], 'text' => null], $result);
    }

    /** @return list<string> */
    private static function articles(string $brand, int $count): array
    {
        $names = ['LAIT', 'PAIN', 'POMMES', 'CAFE', 'BEURRE', 'FARINE'];

        return array_map(static fn (int $rank): string => sprintf('%-24s%6s A', $names[$rank % 6] . ' ' . $brand, number_format(1 + $rank / 10, 2, ',', '')), range(1, $count));
    }

    /**
     * @param list<string> $left
     * @param list<string> $right
     */
    private function sideBySide(array $left, array $right): string
    {
        $image = imagecreatetruecolor(1600, 2480);
        self::assertNotFalse($image);
        imagefill($image, 0, 0, 0xFFFFFF);
        foreach ([[$left, 30], [$right, 860]] as [$lines, $from]) {
            foreach ($lines as $rank => $line) {
                imagettftext($image, 19, 0, $from, 60 + 40 * $rank, 0, dirname(__DIR__, 2) . self::FONT, $line);
            }
        }
        $path = $this->folder . '/morceaux.png';
        imagepng($image, $path);
        $pieces = static::getContainer()->get(ImageTextExtractor::class)->pieces($path);
        array_map('unlink', $pieces);
        self::assertCount(2, $pieces);

        return $path;
    }

    /** @param list<array{mediaType:string, data:string}> $images */
    private function sent(array $images): string
    {
        $text = '';
        foreach ($images as $rank => $image) {
            $path = $this->folder . '/envoi' . $rank . '.jpg';
            file_put_contents($path, (string) base64_decode($image['data'], true));
            $text .= $this->read($path) . "\n";
        }

        return $text;
    }

    /** @param \Closure(string): bool $write */
    private function written(\Closure $write): string
    {
        $path = $this->folder . '/ecrit';
        self::assertTrue($write($path));

        return (string) file_get_contents($path);
    }

    /** Deux images identiques dans un seul GIF: la seconde suit la premiere, avant la marque de fin. */
    private function animatedGif(\GdImage $image): string
    {
        $gif = $this->written(static fn (string $to): bool => imagegif($image, $to));
        $start = 13 + 3 * (2 << (ord($gif[10]) & 7));
        $frame = substr($gif, $start, -1);

        return substr($gif, 0, $start) . "\x21\xF9\x04\0\x0A\0\0\0" . $frame . "\x21\xF9\x04\0\x0A\0\0\0" . $frame . ';';
    }

    private function pdfMasker(): CourseReceiptImageMasker
    {
        $scan = $this->pdf($this->receipt(90, 0));
        $image = static::getContainer()->get(ImageTextExtractor::class);
        foreach ([(string) static::getContainer()->getParameter('app.ghostscript_binary_path'), 'gs', ...(glob('C:/Program Files/gs/*/bin/gswin64c.exe') ?: [])] as $program) {
            try {
                $extractor = new PdfTextExtractor($image, $program);
                $extractor->withPageImages($scan, static fn (array $pages): array => $pages);

                return new CourseReceiptImageMasker($image, $extractor, new CourseReceiptRedactor());
            } catch (\Throwable) {
            }
        }
        self::markTestSkipped('Ghostscript n\'est pas installé ici.');
    }

    /** Un ticket numerise dont le PDF ne porte que le tampon d'une application: les articles sont lus sur l'image. */
    public function testAScannedPdfWithAStampIsReadOnItsImage(): void
    {
        $pdf = new Dompdf();
        $pdf->loadHtml('<img style="width:520px" src="data:image/png;base64,' . base64_encode((string) file_get_contents($this->receipt(0, 0))) . '"><p>Scanned with CamScanner</p>');
        $pdf->setPaper('A4');
        $pdf->render();
        $path = $this->folder . '/tampon.pdf';
        file_put_contents($path, (string) $pdf->output());
        $image = static::getContainer()->get(ImageTextExtractor::class);
        foreach ([(string) static::getContainer()->getParameter('app.ghostscript_binary_path'), 'gs', ...(glob('C:/Program Files/gs/*/bin/gswin64c.exe') ?: [])] as $program) {
            $extractor = new PdfTextExtractor($image, $program);
            try {
                $extractor->withPageImages($path, static fn (array $pages): array => $pages);
            } catch (\Throwable) {
                continue;
            }
            self::assertSame(['Scanned with CamScanner'], $extractor->nativePages($path));
            self::assertGreaterThanOrEqual(4, count(CourseReceiptImageMasker::receiptWords($extractor->extract($path))));

            return;
        }
        self::markTestSkipped('Ghostscript n\'est pas installé ici.');
    }

    public function testAScannedPdfFollowsTheSameRule(): void
    {
        $scan = $this->pdf($this->receipt(90, 0));
        $masker = $this->pdfMasker();
        $result = $masker->maskedImages($scan, 'application/pdf', 'pdf');
        self::assertSame(0, $result['refused']);
        $this->assertMasked($result['images']);
        self::assertSame(['images' => [], 'refused' => 1, 'reasons' => [CourseReceiptImageMasker::REASON_ILLEGIBLE], 'text' => null], $masker->maskedImages($this->pdf($this->receipt(0, 40)), 'application/pdf', 'pdf'));
        // Deux pages, un ticket puis une lettre: seul le texte de la page rendue est donne.
        $letter = $this->receipt(0, 0, ['Mme Jeanne DUPONTEL', '12 rue des Lilas', '67000 EXEMPLEVILLE', 'Bonjour, voici une lettre', 'elle parle des vacances', 'dans une maison blanche']);
        $letterContent = (string) file_get_contents($letter);
        $both = $masker->maskedImages($this->pdf($this->receipt(0, 0), $letterContent), 'application/pdf', 'pdf');
        self::assertSame([1, [CourseReceiptImageMasker::REASON_NO_RECEIPT_WORDS]], [$both['refused'], $both['reasons']]);
        self::assertStringContainsString('PAIN', (string) $both['text']);
        self::assertDoesNotMatchRegularExpression('/vacances|maison|lilas/i', (string) $both['text']);
        // Le nom est au bas de la page ecartee, son adresse en haut de la page rendue.
        $first = $this->receipt(0, 0, ['Bonjour, voici une lettre', 'elle parle des vacances', 'dans une maison blanche', 'avec un grand jardin', 'Client : Jeanne DUPONTEL']);
        $cut = $masker->maskedImages($this->pdf($first, (string) file_get_contents($this->receipt(0, 0, ['12 rue des Lilas', '67000 EXEMPLEVILLE', ...self::LINES]))), 'application/pdf', 'pdf');
        self::assertSame(1, $cut['refused']);
        foreach ([(string) $cut['text'], $this->sent($cut['images'])] as $left) {
            self::assertStringContainsString('PAIN', $left);
            self::assertDoesNotMatchRegularExpression('/lilas|exempleville/i', $left);
        }
    }

    /** La demande faite a la main et la relecture automatique disent toutes deux que l'image n'est pas partie. */
    public function testTheReadingSaysThatTheImageWasNotSent(): void
    {
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $manager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($manager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        $user = (new User())->setUsername('masque')->setEmail('masque@example.test')->setPassword('x');
        $receipt = (new CourseReceipt())->setUser($user)->setSourceFormat(CourseReceipt::SOURCE_PHOTO);
        $manager->persist($user);
        $manager->persist($receipt);
        $manager->flush();
        static::getContainer()->get(CourseSettingsRepository::class)->forUser($user)->setAiPlanChosen(15)->setAiPlanPaid(15);
        $manager->flush();
        $line = ['label' => 'PAIN', 'kind' => 'product', 'quantity' => 1, 'unit' => 'piece', 'unit_price' => 1.2, 'line_total' => 1.2, 'discount' => 0, 'barcode' => null];
        FakeReceiptAiClient::$calls = [];
        FakeReceiptAiClient::$response = ['store_name' => 'Exemple', 'chain' => null, 'country' => 'FR', 'purchase_date' => '2026-11-07', 'total_to_pay' => 1.2, 'lines' => [$line], 'payments' => [], 'notes' => ''];
        try {
            $reader = static::getContainer()->get(CourseAiReader::class);
            $blurred = $this->receipt(0, 40);
            $parsed = $reader->read($user, $receipt, 'PAIN 1,20', $blurred, 'image/png', 'png', CourseAiUsage::TRIGGER_MANUAL);
            self::assertSame([CourseAiReader::IMAGE_NOT_SENT], $parsed->warnings);
            self::assertSame(0, FakeReceiptAiClient::$calls[0]['images']);
            self::assertStringContainsString('PAIN 1,20', FakeReceiptAiClient::$calls[0]['instruction']);

            $clear = $reader->read($user, $receipt, 'PAIN 1,20', $this->receipt(180, 0), 'image/png', 'png', CourseAiUsage::TRIGGER_MANUAL);
            self::assertSame([], $clear->warnings);
            self::assertSame(1, FakeReceiptAiClient::$calls[1]['images']);

            // La lecture automatique, quand la lecture locale est gardee.
            $local = new CourseParsedReceipt('Exemple', null, 100.0, [new CourseParsedLine('PAIN', 1, 'piece', 99.0, 99.0)]);
            FakeReceiptAiClient::$response['total_to_pay'] = 50;
            $kept = (new \ReflectionMethod(CourseReceiptImportService::class, 'withAiReading'))->invoke(static::getContainer()->get(CourseReceiptImportService::class), $receipt, $local, 'PAIN 99,00', $blurred, 'image/png', 'png', CourseAiUsage::TRIGGER_AUTO);
            self::assertSame(99.0, $kept->lines[0]->lineTotal);
            self::assertContains(CourseAiReader::IMAGE_NOT_SENT, $kept->warnings);

            // Un fichier coupe: la remarque dit la vraie raison, pour les deux lectures.
            $cut = $this->folder . '/coupe.png';
            file_put_contents($cut, substr((string) file_get_contents($this->receipt(0, 0)), 0, 8000));
            $note = 'L\'image de ce ticket n\'a pas été envoyée à Claude : son fichier est incomplet ou abîmé. Seul le texte lu par l\'application a été envoyé.';
            self::assertSame([$note], $reader->read($user, $receipt, "MAGASIN EXEMPLE\nPAIN 1,20\nTOTAL 1,20 EUR\nCARTE BANCAIRE 1,20", $cut, 'image/png', 'png', CourseAiUsage::TRIGGER_MANUAL)->warnings);
            $kept = (new \ReflectionMethod(CourseReceiptImportService::class, 'withAiReading'))->invoke(static::getContainer()->get(CourseReceiptImportService::class), $receipt, $local, "MAGASIN EXEMPLE\nPAIN 99,00\nTOTAL 100,00 EUR\nCARTE BANCAIRE 100,00", $cut, 'image/png', 'png', CourseAiUsage::TRIGGER_AUTO);
            self::assertContains($note, $kept->warnings);

            // Ni image, ni texte: rien ne part.
            $sent = count(FakeReceiptAiClient::$calls);
            try {
                $reader->read($user, $receipt, '', $blurred, 'image/png', 'png', CourseAiUsage::TRIGGER_MANUAL);
                self::fail('Une lecture sans image ni texte est refusée.');
            } catch (CourseAiException $exception) {
                self::assertStringContainsString('n\'est pas assez lisible', $exception->getMessage());
            }
            self::assertCount($sent, FakeReceiptAiClient::$calls);
        } finally {
            FakeReceiptAiClient::$response = null;
            FakeReceiptAiClient::$calls = [];
        }
    }

    /** @param list<array{mediaType: string, data: string}> $images */
    private function assertMasked(array $images): void
    {
        self::assertNotSame([], $images);
        $text = '';
        foreach ($images as $rank => $image) {
            $path = $this->folder . '/rendu' . $rank . '.jpg';
            file_put_contents($path, (string) base64_decode($image['data'], true));
            $text .= $this->read($path) . "\n";
        }
        self::assertStringContainsString('TOTAL', $text);
        self::assertStringContainsString('PAIN', $text);
        self::assertDoesNotMatchRegularExpression('/jeanne|dupon|2990|34567/i', $text);
    }

    /** @param list<string> $lines */
    private function receipt(int $angle, int $blur, array $lines = self::LINES): string
    {
        $image = imagecreatetruecolor(900, 80 + 52 * count($lines));
        self::assertNotFalse($image);
        $white = (int) imagecolorallocate($image, 255, 255, 255);
        $ink = (int) imagecolorallocate($image, 30, 30, 30);
        imagefill($image, 0, 0, $white);
        foreach ($lines as $rank => $line) {
            imagettftext($image, 26, 0, 40, 70 + 52 * $rank, $ink, dirname(__DIR__, 2) . self::FONT, $line);
        }
        if ($angle !== 0) {
            $image = imagerotate($image, $angle, $white);
            self::assertNotFalse($image);
        }
        if ($blur > 0) {
            // Une image reduite puis agrandie, adoucie: les lettres se devinent, la lecture optique n'y trouve que des
            // mots au hasard.
            $small = imagescale($image, intdiv(imagesx($image), 7));
            self::assertNotFalse($small);
            $image = imagescale($small, imagesx($image), imagesy($image));
            self::assertNotFalse($image);
            for ($pass = 0; $pass < $blur; ++$pass) {
                imagefilter($image, \IMG_FILTER_GAUSSIAN_BLUR);
            }
        }
        $path = $this->folder . '/ticket' . bin2hex(random_bytes(3)) . '.png';
        imagepng($image, $path);

        return $path;
    }

    /**
     * La meme image, ecrite dans un autre format; un gris leger dans le fond fait employer les 256 valeurs de la
     * palette.
     */
    private function converted(string $path, string $format, string $extension): string
    {
        $image = imagecreatefrompng($path);
        self::assertNotFalse($image);
        $width = imagesx($image);
        $height = imagesy($image);
        $target = $this->folder . '/' . $format . '.' . $extension;
        if ($format === 'transparent') {
            $clear = imagecreatetruecolor($width, $height);
            self::assertNotFalse($clear);
            imagealphablending($clear, false);
            imagesavealpha($clear, true);
            for ($y = 0; $y < $height; ++$y) {
                for ($x = 0; $x < $width; ++$x) {
                    imagesetpixel($clear, $x, $y, intdiv((int) imagecolorat($image, $x, $y) & 0xFF, 2) << 24);
                }
            }
            imagepng($clear, $target);

            return $target;
        }
        $value = static fn (int $x, int $y): int => $y === 0 && $x < 256 ? $x : max(0, ((int) imagecolorat($image, $x, $y) & 0xFF) - ($x * 7 + $y * 13) % 12);
        if ($format === 'gif' || $format === 'palette') {
            $palette = imagecreate($width, $height);
            self::assertNotFalse($palette);
            for ($grey = 0; $grey < 256; ++$grey) {
                // Aucun blanc dans la palette: 256 teintes creme.
                imagecolorallocate($palette, $grey, $grey, (int) ($grey * 0.9));
            }
            for ($y = 0; $y < $height; ++$y) {
                for ($x = 0; $x < $width; ++$x) {
                    imagesetpixel($palette, $x, $y, $value($x, $y));
                }
            }
            self::assertFalse(imagecolorallocate($palette, 255, 255, 255));
            $format === 'gif' ? imagegif($palette, $target) : imagepng($palette, $target);

            return $target;
        }
        // PNG en gris, ecrit octet par octet: GD n'ecrit pas ce type.
        $bits = $format === 'gris16' ? 16 : 8;
        $rows = '';
        for ($y = 0; $y < $height; ++$y) {
            $rows .= "\0";
            for ($x = 0; $x < $width; ++$x) {
                $rows .= $bits === 16 ? pack('n', $value($x, $y) * 257) : chr($value($x, $y));
            }
        }
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        file_put_contents($target, "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $width, $height, $bits, 0, 0, 0, 0)) . $chunk('IDAT', (string) gzcompress($rows)) . $chunk('IEND', ''));

        return $target;
    }

    private function pdf(string $image, ?string $second = null): string
    {
        $pdf = new Dompdf();
        $pdf->loadHtml('<img style="width:520px" src="data:image/png;base64,' . base64_encode((string) file_get_contents($image)) . '">'
            . ($second !== null ? '<div style="page-break-before:always"><img style="width:520px" src="data:image/png;base64,' . base64_encode($second) . '"></div>' : ''));
        $pdf->setPaper('A4');
        $pdf->render();
        $path = $this->folder . '/scan' . bin2hex(random_bytes(3)) . '.pdf';
        file_put_contents($path, (string) $pdf->output());

        return $path;
    }

    private function read(string $path): string
    {
        return static::getContainer()->get(ImageTextExtractor::class)->extract($path);
    }

    private function masker(): CourseReceiptImageMasker
    {
        return static::getContainer()->get(CourseReceiptImageMasker::class);
    }
}
