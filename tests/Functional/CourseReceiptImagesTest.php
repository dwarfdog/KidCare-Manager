<?php

namespace App\Tests\Functional;

use App\Entity\CourseAttachment;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseAttachmentManager;
use App\Service\Course\CourseAttachmentStorage;
use App\Service\Course\CourseReadingException;
use App\Service\Course\CourseReceiptFilePreparer;
use App\Service\Course\CourseReceiptImportService;
use App\Service\Course\CourseReceiptLocalReader;
use App\Service\Course\CourseReceiptViewer;
use App\Service\DocumentEncryptionService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Une image de ticket reste lisible apres chaque reduction: sa hauteur seule n'est jamais bornee.
 *
 * Les tickets dessines ici sont inventes; ceux de docs/tickets, quand le dossier est present, sont lus aussi.
 */
final class CourseReceiptImagesTest extends KernelTestCase
{
    private const FONT = '/vendor/dompdf/dompdf/lib/fonts/DejaVuSansMono.ttf';

    private EntityManagerInterface $entityManager;
    private CourseReceiptFilePreparer $preparer;
    private string $folder;
    private string $limit;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        self::assertStringEndsNotWith('/bdd/tickets', str_replace('\\', '/', self::getContainer()->get(CourseAttachmentStorage::class)->directory()));
        $this->preparer = new CourseReceiptFilePreparer();
        $this->folder = sys_get_temp_dir() . '/images-ticket-' . bin2hex(random_bytes(4));
        mkdir($this->folder);
        $this->limit = (string) ini_get('memory_limit');
        ini_set('memory_limit', '1G');
    }

    protected function tearDown(): void
    {
        ini_set('memory_limit', $this->limit);
        array_map('unlink', glob($this->folder . '/*') ?: []);
        rmdir($this->folder);
        parent::tearDown();
    }

    /**
     * @dataProvider sizes
     *
     * @param array{int, int} $size
     * @param array{int, int} $kept
     */
    public function testTheKeptCopyBoundsTheWidthAndThePixelsNeverTheHeight(array $size, array $kept): void
    {
        $light = $this->preparer->light($this->grain($size), 'image/jpeg');
        self::assertNotNull($light);
        $measured = getimagesizefromstring($light['content']);
        self::assertNotFalse($measured);
        self::assertEqualsWithDelta($kept[0], $measured[0], 1);
        self::assertEqualsWithDelta($kept[1], $measured[1], 1);
    }

    /** @return array<string, array{array{int, int}, array{int, int}}> taille du fichier, puis de la copie gardee */
    public static function sizes(): array
    {
        return [
            'photo en hauteur' => [[3000, 4000], [1500, 2000]],
            'photo en largeur' => [[4000, 3000], [2000, 1500]],
            'long ticket numerique' => [[1080, 9150], [1080, 9150]],
            'long ticket large' => [[2000, 9000], [1500, 6750]],
            'plus de pixels que la borne, a peine' => [[1080, 15500], [1056, 15154]],
            'si haut que la reduction retrecirait trop sa largeur' => [[1080, 20000], [1080, 20000]],
        ];
    }

    /** @dataProvider lineCounts */
    public function testALongReceiptReadsTheSameBeforeAndAfter(int $count): void
    {
        $path = $this->receipt(range(1, $count));
        $before = $this->facts($path, 'image/png');
        self::assertCount($count, $before['lines']);
        $light = $this->preparer->light($path, 'image/png');
        file_put_contents($this->folder . '/copie.jpg', $light['content'] ?? (string) file_get_contents($path));
        self::assertSame($before, $this->facts($this->folder . '/copie.jpg', 'image/jpeg'));
    }

    /**
     * Un ticket haut, coupe a tort en une colonne de libelles et une colonne de montants, est relu d'un trait: la memoire
     * rendue par la coupe ne compte plus.
     *
     * @dataProvider tallReceipts
     */
    public function testATallReceiptIsReadWholeInTheMemoryOfTheServer(int $count, string $limit): void
    {
        $path = $this->receipt(range(1, $count));
        $total = array_sum(array_map(static fn (int $number): int => 100 + $number * 7 % 890, range(1, $count))) / 100;
        gc_collect_cycles();
        gc_mem_caches();
        // Le processus des tests, plus lourd qu'une requete quand il vient de compiler le conteneur, laisse la meme place libre: 72 Mo sont pris au depart.
        self::assertNotFalse(ini_set('memory_limit', (string) max((int) $limit * 1024 ** 2, memory_get_usage(true) + ((int) $limit - 72) * 1024 ** 2)));
        $facts = $this->facts($path, 'image/png');
        self::assertCount($count, $facts['lines']);
        self::assertEqualsWithDelta($total, $facts['total'], 0.001);
    }

    /** @return iterable<string, array{int, string}> nombre de lignes, puis memoire permise a PHP */
    public static function tallReceipts(): iterable
    {
        foreach (['256M', '128M'] as $limit) {
            foreach ([300, 380, 460] as $count) {
                yield $count . ' lignes, ' . $limit => [$count, $limit];
            }
        }
    }

    /** @return array<string, array{int}> */
    public static function lineCounts(): array
    {
        return ['150 lignes' => [150], '300 lignes' => [300]];
    }

    /**
     * Les tickets numeriques du poste, apres la reduction du serveur: meme total, meme date, autant de lignes et autant de
     * lignes avec un montant. Un montant isole peut etre lu dans une version et pas dans l'autre, dans les deux sens.
     */
    public function testTheReceiptsOfTheFolderReadTheSameBeforeAndAfter(): void
    {
        $files = glob(dirname(__DIR__, 2) . '/docs/tickets/num*/*.png') ?: [];
        if ($files === []) {
            self::markTestSkipped('Aucun ticket numérique sur ce poste.');
        }
        $different = [];
        foreach ($files as $file) {
            $light = $this->preparer->light($file, 'image/png');
            file_put_contents($this->folder . '/copie.jpg', $light['content'] ?? (string) file_get_contents($file));
            $measure = static fn (array $facts): array => [$facts['total'], $facts['date'], count($facts['lines']), count(array_filter($facts['lines']))];
            if ($measure($this->facts($file, 'image/png')) !== $measure($this->facts($this->folder . '/copie.jpg', 'image/jpeg'))) {
                $different[] = basename($file);
            }
        }
        self::assertSame([], $different);
    }

    /** La memoire annoncee pour une image etroite et haute couvre celle qu'elle prend. */
    public function testTheMemoryOfATallImageIsNotUnderestimated(): void
    {
        $before = memory_get_usage(true);
        $image = imagecreatetruecolor(1080, 9150);
        self::assertGreaterThanOrEqual(memory_get_usage(true) - $before, CourseReceiptFilePreparer::imageBytes(1080, 9150) + 2 * 1024 * 1024);
        imagedestroy($image);
        // La copie gardee est preparee dans la memoire que fitsInMemory() a jugee suffisante.
        $path = $this->grain([1080, 7300]);
        $content = (string) file_get_contents($path);
        gc_collect_cycles();
        gc_mem_caches();
        for ($limit = 40; $limit < 900; $limit += 10) {
            if (@ini_set('memory_limit', $limit . 'M') !== false && CourseReceiptFilePreparer::fitsInMemory($content)) {
                break;
            }
        }
        // light() ouvre sa propre copie du fichier: celle-ci ne compte pas en plus.
        unset($content);
        self::assertNotNull($this->preparer->light($path, 'image/jpeg'));
    }

    public function testAnImageSentUntouchedIsKeptUntouched(): void
    {
        $user = $this->user('retouche');
        $path = $this->grain([3000, 4000]);
        $clear = (string) file_get_contents($path);
        $manager = self::getContainer()->get(CourseAttachmentManager::class);
        foreach ([true, false] as $asSent) {
            $receipt = (new CourseReceipt())->setUser($user)->setSourceFormat(CourseReceipt::SOURCE_MANUAL);
            $this->entityManager->persist($receipt);
            $attachment = $manager->attach($user, $receipt, new UploadedFile($path, 'ticket.jpg', 'image/jpeg', null, true), $path, 'image/jpeg', $asSent);
            $manager->lighten($attachment);
            $this->entityManager->flush();
            self::assertSame($asSent, $manager->content($attachment) === $clear);
        }
    }

    public function testAnImageTallerThanTheReadingAllowsIsRefusedBeforeAnyReceiptIsCreated(): void
    {
        // Un PNG d'une ligne de large suffit: seule sa taille annoncee est lue.
        $image = imagecreatetruecolor(2, 32768);
        imagepng($image, $path = $this->folder . '/haute.png');
        $user = $this->user('haute');
        try {
            self::getContainer()->get(CourseReceiptImportService::class)->import($user, new UploadedFile($path, 'haute.png', 'image/png', null, true), null, null, true);
            self::fail('Une image que la lecture optique ne sait pas ouvrir a été enregistrée.');
        } catch (CourseReadingException $refusal) {
            self::assertStringContainsString('2 × 32768 pixels : la lecture optique s\'arrête à 32767 pixels de côté', $refusal->getMessage());
        }
        $this->entityManager->flush();
        self::assertSame(0, $this->entityManager->getRepository(CourseReceipt::class)->count([]));
    }

    /** Trop grande pour etre reduite en memoire, l'image gardee est montree telle quelle. */
    public function testAnImageTooLargeToReduceIsStillShown(): void
    {
        $user = $this->user('vue');
        $receipt = (new CourseReceipt())->setUser($user)->setSourceFormat(CourseReceipt::SOURCE_MANUAL);
        $this->entityManager->persist($receipt);
        $path = $this->receipt(range(1, 150));
        self::getContainer()->get(CourseAttachmentManager::class)->attach($user, $receipt, new UploadedFile($path, 'ticket.png', 'image/png', null, true), $path, 'image/png');
        $this->entityManager->flush();
        gc_collect_cycles();
        gc_mem_caches();
        ini_set('memory_limit', (string) (memory_get_usage(true) + 40 * 1024 * 1024));
        $shown = self::getContainer()->get(CourseReceiptViewer::class)->image($receipt, 1);
        ini_set('memory_limit', '1G');
        self::assertSame((string) file_get_contents($path), $shown);
    }

    public function testATooSmallImageIsReplacedByItsCertainOriginalOnly(): void
    {
        $user = $this->user('origine');
        $originals = $this->folder . '/originaux';
        mkdir($originals);
        $aside = null;
        try {
            // Un seul original correspond; deux originaux correspondent; aucun ne correspond.
            $certain = $this->stored($user, range(1, 60), $originals . '/certain.png');
            $ambiguous = $this->stored($user, range(61, 120), $originals . '/double-a.png');
            $this->copyOf($originals . '/double-a.png', $originals . '/double-b.png');
            $missing = $this->stored($user, range(121, 175), null);
            $before = $this->facts2($certain);
            $files = fn (): array => array_map(fn (CourseAttachment $one): string => $one->getContentHash(), [$certain, $ambiguous, $missing]);
            $hashes = $files();

            $command = new CommandTester((new Application(self::$kernel))->find('app:courses:ticket-files'));
            self::assertSame(0, $command->execute(['--restore-images' => $originals]), $command->getDisplay());
            $said = (string) preg_replace('/\s+/', ' ', $command->getDisplay());
            self::assertStringContainsString('3 image(s) trop réduite(s), dont 1 avec une image d\'origine certaine', $said);
            self::assertStringContainsString('plusieurs images conviennent', $said);
            self::assertStringContainsString('aucune image du dossier n\'a ce total', $said);
            self::assertStringContainsString('Rien n\'a été écrit', $said);
            self::assertSame($hashes, $files());

            self::assertSame(0, $command->execute(['--restore-images' => $originals, '--apply' => true]));
            self::assertStringContainsString('1 image(s) remplacée(s)', $command->getDisplay());
            self::assertSame(1, preg_match('#images-de-tickets-remplacees/[0-9a-f-]+#', (string) preg_replace('/\s+/', '', $command->getDisplay()), $match));
            $aside = dirname(__DIR__, 2) . '/var/' . $match[0];
            self::assertNotSame($hashes[0], $files()[0]);
            self::assertSame(array_slice($hashes, 1), array_slice($files(), 1));
            // Rien d'autre que le fichier n'a change, et il se lit de nouveau.
            self::assertSame($before, $this->facts2($certain));
            file_put_contents($this->folder . '/relue.jpg', self::getContainer()->get(CourseAttachmentManager::class)->content($certain));
            self::assertCount(60, $this->facts($this->folder . '/relue.jpg', 'image/jpeg')['lines']);

            // Une seconde fois: l'image se lit, elle n'est plus a remplacer.
            self::assertSame(0, $command->execute(['--restore-images' => $originals, '--apply' => true]));
            self::assertStringContainsString('0 image(s) remplacée(s)', $command->getDisplay());

            // Un fichier mis de cote qui n'est plus le meme, abime ou remplace par un autre du meme service: rien n'est remis.
            $kept = (glob($aside . '/*.bin') ?: [])[0];
            $content = (string) file_get_contents($kept);
            $now = $files();
            foreach (['abîmé' => substr_replace($content, 'xxxx', 40, 4), 'autre' => self::getContainer()->get(DocumentEncryptionService::class)->encrypt('un autre fichier'), 'absent' => null] as $how => $tampered) {
                $tampered === null ? unlink($kept) : file_put_contents($kept, $tampered);
                self::assertSame(1, $command->execute(['--put-back' => $aside]), $how);
                self::assertStringContainsString('Rien n\'a été remis', (string) preg_replace('/\s+/', ' ', $command->getDisplay()), $how);
                self::assertSame($now, $files(), $how);
            }
            file_put_contents($kept, $content);

            self::assertSame(0, $command->execute(['--put-back' => $aside]));
            self::assertSame($hashes, $files());
        } finally {
            array_map('unlink', glob($originals . '/*') ?: []);
            rmdir($originals);
            if ($aside !== null) {
                array_map('unlink', glob($aside . '/*') ?: []);
                rmdir($aside);
            }
        }
    }

    /** Remplacee par son origine, une image dont la somme des lignes n'est pas le total du ticket n'est pas remplacee de nouveau. */
    public function testAnImageAlreadyReplacedByItsOriginalIsLeftAlone(): void
    {
        $user = $this->user('deux-fois');
        $originals = $this->folder . '/originaux';
        mkdir($originals);
        $asides = [];
        try {
            $attachment = $this->stored($user, range(1, 60), $originals . '/origine.png', 50);
            $command = new CommandTester((new Application(self::$kernel))->find('app:courses:ticket-files'));
            $apply = function () use ($command, $originals, &$asides): string {
                self::assertSame(0, $command->execute(['--restore-images' => $originals, '--apply' => true]), $command->getDisplay());
                if (preg_match('#images-de-tickets-remplacees/[0-9a-f-]+#', (string) preg_replace('/\s+/', '', $command->getDisplay()), $match) === 1) {
                    $asides[] = dirname(__DIR__, 2) . '/var/' . $match[0];
                }

                return (string) preg_replace('/\s+/', ' ', $command->getDisplay());
            };
            self::assertStringContainsString('1 image(s) remplacée(s)', $apply());
            $file = self::getContainer()->get(CourseAttachmentStorage::class)->path($attachment->getPublicId(), $attachment->getContentHash());
            $bytes = hash_file('sha256', $file);
            $row = fn (): array|false => $this->entityManager->getConnection()->fetchAssociative('SELECT * FROM course_attachment WHERE id = ?', [$attachment->getId()]);
            $before = $row();

            $second = $apply();
            self::assertStringContainsString('0 image(s) remplacée(s)', $second);
            self::assertSame([$bytes, $before], [hash_file('sha256', $file), $row()]);
            self::assertCount(1, $asides);
        } finally {
            foreach ([$originals, ...$asides] as $folder) {
                array_map('unlink', glob($folder . '/*') ?: []);
                rmdir($folder);
            }
        }
    }

    /**
     * @param list<int> $numbers
     * @param int       $gap     centimes ajoutes au total imprime: les lignes ne font alors pas ce total
     */
    private function stored(User $user, array $numbers, ?string $original, int $gap = 0): CourseAttachment
    {
        $path = $this->receipt($numbers, $gap);
        $receipt = (new CourseReceipt())->setUser($user)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setPurchaseDate(new \DateTime('2026-11-02'));
        $facts = $this->facts($path, 'image/png');
        $receipt->setTotalAmount((float) $facts['total']);
        foreach ($facts['lines'] as $amount) {
            $receipt->addLine((new CourseReceiptLine())->setUser($user)->setEncryptedRawLabel((string) self::getContainer()->get(BankEncryptionService::class)->encrypt('ARTICLE'))->setQuantity(1)->setLineTotal($amount));
        }
        $receipt->markConfirmed();
        $this->entityManager->persist($receipt);
        // La copie gardee: 800 points de haut, comme si la hauteur avait ete bornee.
        $image = imagecreatefrompng($path);
        self::assertNotFalse($image);
        $small = imagescale($image, (int) round(imagesx($image) * 800 / imagesy($image)), 800);
        self::assertNotFalse($small);
        imagejpeg($small, $kept = $this->folder . '/gardee-' . $numbers[0] . '.jpg', 80);
        $attachment = self::getContainer()->get(CourseAttachmentManager::class)->attach($user, $receipt, new UploadedFile($kept, 'ticket.jpg', 'image/jpeg', null, true), $kept, 'image/jpeg');
        $this->entityManager->flush();
        if ($original !== null) {
            copy($path, $original);
        }

        return $attachment;
    }

    /** La meme image, ecrite autrement. */
    private function copyOf(string $from, string $to): void
    {
        $image = imagecreatefrompng($from);
        self::assertNotFalse($image);
        imagepng($image, $to, 1);
    }

    /** @return array<string, mixed> ce que la base garde du ticket */
    private function facts2(CourseAttachment $attachment): array
    {
        $id = $attachment->getReceipt()?->getId();
        $connection = $this->entityManager->getConnection();

        return ['receipt' => $connection->fetchAssociative('SELECT * FROM course_receipt WHERE id = ?', [$id]), 'lines' => $connection->fetchAllAssociative('SELECT * FROM course_receipt_line WHERE receipt_id = ? ORDER BY id', [$id])];
    }

    /** @return array{total: ?float, date: ?string, lines: list<float>} */
    private function facts(string $path, string $mimeType): array
    {
        $parts = self::getContainer()->get(CourseReceiptLocalReader::class)->read($path, $mimeType, '')['parts'];
        self::assertCount(1, $parts);

        return ['total' => $parts[0]->total, 'date' => $parts[0]->date?->format('Y-m-d'), 'lines' => array_values(array_map(static fn (\App\Model\CourseParsedLine $line): float => $line->paid(), $parts[0]->lines))];
    }

    private function user(string $name): User
    {
        $user = (new User())->setUsername($name)->setPassword('test-password')->setEmail($name . '@example.test')->setEmailVerified(true);
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }

    /**
     * Une image pleine de grain, comme une photo: un aplat se compresse trop bien pour etre allege.
     *
     * @param array{int, int} $size
     */
    private function grain(array $size): string
    {
        $image = imagecreatetruecolor(...$size);
        self::assertNotFalse($image);
        for ($i = 0; $i < 40000; ++$i) {
            imagefilledrectangle($image, $x = random_int(0, $size[0] - 10), $y = random_int(0, $size[1] - 10), $x + random_int(1, 9), $y + random_int(1, 9), random_int(0, 0xFFFFFF));
        }
        imagejpeg($image, $path = $this->folder . '/grain.jpg', 100);

        return $path;
    }

    /**
     * Un ticket dessine, une ligne par numero.
     *
     * @param list<int> $numbers
     * @param int       $gap     centimes ajoutes au total imprime
     */
    private function receipt(array $numbers, int $gap = 0): string
    {
        $words = ['PAIN COMPLET', 'LAIT ENTIER', 'BEURRE DOUX', 'POMMES GOLDEN', 'RIZ LONG', 'YAOURT NATURE', 'FARINE BLE'];
        $rows = ['MARCHE EXEMPLE', '12 RUE DES ESSAIS', 'Le 02/11/2026 a 10:15'];
        $sum = 0;
        foreach ($numbers as $number) {
            $cents = 100 + $number * 7 % 890;
            $sum += $cents;
            $rows[] = str_pad($words[$number % 7], 26) . str_pad(number_format($cents / 100, 2, ',', ''), 8, ' ', STR_PAD_LEFT);
        }
        $rows = [...$rows, str_pad('TOTAL A PAYER', 26) . str_pad(number_format(($sum + $gap) / 100, 2, ',', ''), 8, ' ', STR_PAD_LEFT), 'MERCI DE VOTRE VISITE'];
        $image = imagecreatetruecolor(1000, 80 + 48 * count($rows));
        self::assertNotFalse($image);
        imagefilledrectangle($image, 0, 0, 999, imagesy($image) - 1, 0xFFFFFF);
        foreach ($rows as $rank => $row) {
            // Chasse fixe: libelle a gauche, montant aligne a droite.
            foreach (str_split($row) as $column => $letter) {
                imagettftext($image, 25, 0, 60 + $column * 26, 70 + 48 * $rank, 0x202020, dirname(__DIR__, 2) . self::FONT, $letter);
            }
        }
        imagepng($image, $path = $this->folder . '/ticket-' . $numbers[0] . '-' . count($numbers) . '.png');

        return $path;
    }
}
