<?php

namespace App\Tests\Functional;

use App\Entity\CourseAttachment;
use App\Entity\CourseReceipt;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseAttachmentManager;
use App\Service\Course\CourseAttachmentStorage;
use App\Service\Course\CourseReceiptFilePreparer;
use App\Service\Course\CourseReceiptImportService;
use App\Service\Course\CourseReceiptViewer;
use App\Tests\Support\SidewaysPhoto;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Les fichiers des tickets vivent hors de la base: un fichier chiffre par piece, dans le dossier « tickets » voisin de
 * la base; la base ne garde que l'empreinte.
 *
 * Tout est invente.
 */
final class CourseTicketFilesTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private CourseAttachmentStorage $storage;
    private CourseAttachmentManager $manager;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->storage = static::getContainer()->get(CourseAttachmentStorage::class);
        $this->manager = static::getContainer()->get(CourseAttachmentManager::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        // Le dossier suit la base d'essai, ou qu'elle soit; il repart vide. Jamais celui des vrais tickets.
        $directory = str_replace('\\', '/', $this->storage->directory());
        $database = str_replace('\\', '/', (string) ($this->entityManager->getConnection()->getParams()['path'] ?? ''));
        self::assertNotSame('', $database);
        self::assertSame(dirname($database) . '/tickets', $directory);
        self::assertStringEndsNotWith('/bdd/tickets', $directory, 'Ce test efface les fichiers de ce dossier: jamais celui de la vraie base.');
        foreach ($this->storage->files() as $file) {
            unlink($this->storage->directory() . '/' . $file);
        }
    }

    /**
     * Une photo enregistree couchee est gardee, relue et montree a l'endroit.
     *
     * @dataProvider sideways
     */
    public function testASidewaysPhotoIsKeptReadAndShownUpright(int $orientation, float $dark, float $light): void
    {
        $user = (new User())->setUsername('fichiers')->setPassword('test-password')->setEmail('fichiers@example.test')->setEmailVerified(true);
        $this->entityManager->persist($user);
        $this->entityManager->flush();
        $photo = SidewaysPhoto::jpeg(400, 200, $orientation);
        $upright = static function (string $content) use ($dark, $light): void {
            $size = getimagesizefromstring($content);
            self::assertIsArray($size);
            self::assertSame([200, 400], [$size[0], $size[1]]);
            self::assertLessThan(40, SidewaysPhoto::brightness($content, 0.5, $dark));
            self::assertGreaterThan(215, SidewaysPhoto::brightness($content, 0.5, $light));
        };

        // Envoyee telle quelle (« Sans retouche »): c'est la photo remise a l'endroit qui est gardee, donc lue ensuite.
        $path = sys_get_temp_dir() . '/ticket-' . bin2hex(random_bytes(4)) . '.jpg';
        file_put_contents($path, $photo);
        $receipt = static::getContainer()->get(CourseReceiptImportService::class)->import($user, new UploadedFile($path, 'ticket.jpg', 'image/jpeg', null, true), null, null, true);
        $this->entityManager->flush();
        $attachment = $this->entityManager->getRepository(CourseAttachment::class)->findOneBy(['receipt' => $receipt]);
        self::assertInstanceOf(CourseAttachment::class, $attachment);
        $upright($this->manager->content($attachment));
        self::assertSame(hash('sha256', $photo), $attachment->getOriginalHash(), 'Le même fichier envoyé deux fois se reconnaît encore.');

        // Une photo deja gardee couchee: la copie lue, la copie legere et l'image montree sont a l'endroit.
        $stored = (new CourseReceipt())->setUser($user)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setPurchaseDate(new \DateTime('2026-11-02'))->setTotalAmount(4.20);
        $this->entityManager->persist($stored);
        $this->manager->attach($user, $stored, new UploadedFile($path, 'ticket.jpg', 'image/jpeg', null, true), $path, 'image/jpeg');
        $this->entityManager->flush();
        $raw = $this->entityManager->getRepository(CourseAttachment::class)->findOneBy(['receipt' => $stored]);
        self::assertInstanceOf(CourseAttachment::class, $raw);
        $copy = $this->manager->temporaryCopy($raw);
        $upright((string) file_get_contents($copy));
        unlink($copy);
        $upright((string) static::getContainer()->get(CourseReceiptViewer::class)->image($stored, 1));
        $light = (new CourseReceiptFilePreparer())->light($path, 'image/jpeg');
        self::assertNotNull($light);
        $upright($light['content']);
        unlink($path);
    }

    /**
     * Une photo couchee trop grande pour la memoire est reduite, ou reste couchee: le ticket le dit, et une relecture garde
     * la remarque.
     *
     * @dataProvider largePhotos
     */
    public function testALargeSidewaysPhotoSaysWhatTheServerDid(int $margin, bool $asSent, ?string $expected, bool $turned): void
    {
        $user = (new User())->setUsername('grande')->setPassword('test-password')->setEmail('grande@example.test')->setEmailVerified(true);
        $this->entityManager->persist($user);
        $this->entityManager->flush();
        $before = (string) ini_get('memory_limit');
        ini_set('memory_limit', '1G');
        $path = sys_get_temp_dir() . '/ticket-' . bin2hex(random_bytes(4)) . '.jpg';
        try {
            file_put_contents($path, SidewaysPhoto::jpeg(5600, 4200, 6));
            $imports = static::getContainer()->get(CourseReceiptImportService::class);
            gc_collect_cycles();
            gc_mem_caches();
            ini_set('memory_limit', (string) (memory_get_usage(true) + $margin * 1024 * 1024));
            $receipt = $imports->import($user, new UploadedFile($path, 'ticket.jpg', 'image/jpeg', null, true), null, null, true, null, null, $asSent);
            ini_set('memory_limit', '1G');
            $this->entityManager->flush();
            self::assertSame($expected !== null ? [$expected] : [], $receipt->getReadingNotes());
            $attachment = $this->entityManager->getRepository(CourseAttachment::class)->findOneBy(['receipt' => $receipt]);
            self::assertInstanceOf(CourseAttachment::class, $attachment);
            $size = getimagesizefromstring($this->manager->content($attachment));
            self::assertIsArray($size);
            self::assertSame($turned, $size[0] < $size[1]);

            // Une nouvelle lecture remplace les remarques de lecture, pas celle qui tient au fichier.
            $receipt->setStatus(CourseReceipt::STATUS_PENDING_REVIEW)->setEncryptedOcrRawText(static::getContainer()->get(BankEncryptionService::class)->encrypt("PAIN 1,00\nTOTAL 1,00"));
            self::assertTrue($imports->reread($user, $receipt));
            self::assertCount(1, $receipt->getLines());
            self::assertSame($expected !== null ? [$expected] : [], $receipt->getReadingNotes());
        } finally {
            ini_set('memory_limit', $before);
            unlink($path);
        }
    }

    /** Une photo en miroir, sans quart de tour, garde sa taille et se lit dans le bon sens, copie legere comprise. */
    public function testAMirroredPhotoIsTurnedBack(): void
    {
        foreach ([1 => [0.2, 0.8], 2 => [0.8, 0.2], 3 => [0.8, 0.2], 4 => [0.2, 0.8]] as $orientation => [$dark, $light]) {
            $path = sys_get_temp_dir() . '/ticket-' . bin2hex(random_bytes(4)) . '.jpg';
            file_put_contents($path, SidewaysPhoto::jpeg(400, 200, $orientation));
            $copy = CourseReceiptFilePreparer::uprightCopy($path);
            self::assertSame($orientation === 1, $copy === null, 'orientation ' . $orientation);
            $contents = [(string) file_get_contents($copy ?? $path), (new CourseReceiptFilePreparer())->light($path, 'image/jpeg')['content'] ?? null];
            foreach (array_filter($contents) as $content) {
                self::assertLessThan(40, SidewaysPhoto::brightness($content, $dark, 0.5), 'orientation ' . $orientation);
                self::assertGreaterThan(215, SidewaysPhoto::brightness($content, $light, 0.5), 'orientation ' . $orientation);
            }
            self::assertNotNull($contents[1], 'orientation ' . $orientation);
            array_map('unlink', array_filter([$path, $copy]));
        }
    }

    /**
     * Une lecture qui arrete PHP net (memoire epuisee) ne laisse pas le ticket « Lecture en cours »: il passe en echec, ses
     * lignes a saisir; une relecture par Claude laisse le ticket tel quel, avec une remarque.
     */
    public function testAReadingThatStopsPhpLeavesTheReceiptUsable(): void
    {
        $user = (new User())->setUsername('arret')->setPassword('test-password')->setEmail('arret@example.test')->setEmailVerified(true);
        $this->entityManager->persist($user);
        $receipts = [];
        foreach ([CourseReceipt::STATUS_PROCESSING, CourseReceipt::STATUS_PENDING_REVIEW] as $status) {
            $this->entityManager->persist($receipts[] = (new CourseReceipt())->setUser($user)->setSourceFormat(CourseReceipt::SOURCE_PHOTO)->setStatus($status)->setReadingNotes(['Remarque gardée.']));
        }
        $this->entityManager->flush();
        foreach ($receipts as $rank => $receipt) {
            $process = new \Symfony\Component\Process\Process([\PHP_BINARY, '-d', 'memory_limit=96M', '-d', 'display_errors=1', dirname(__DIR__) . '/Support/crash_while_reading.php', $receipt->getPublicId(), (string) $rank]);
            $process->setTimeout(120);
            $process->run();
            self::assertStringContainsString('Allowed memory size', $process->getOutput() . $process->getErrorOutput());
            $this->entityManager->refresh($receipt);
        }
        self::assertSame([CourseReceipt::STATUS_FAILED, CourseReceipt::STATUS_PENDING_REVIEW], [$receipts[0]->getStatus(), $receipts[1]->getStatus()]);
        self::assertStringContainsString('a arrêté le serveur net', implode(' ', $receipts[0]->getProcessingErrors()));
        self::assertCount(2, $receipts[1]->getReadingNotes());
        self::assertStringContainsString('le serveur s\'est arrêté net', $receipts[1]->getReadingNotes()[1]);
    }

    /** @return array<string, array{int, bool, ?string, bool}> memoire laissee, en Mo, « Sans retouche », remarque attendue, photo a l'endroit */
    public static function largePhotos(): array
    {
        $kept = 'Cette photo est enregistrée couchée ou à l\'envers, et le serveur n\'a pas pu la remettre à l\'endroit : elle est trop grande pour sa mémoire (5600 × 4200 pixels). Elle est gardée et lue dans ce sens. Envoyez-la de nouveau et appuyez sur « Valider » dans l\'écran de recadrage : votre appareil la remet à l\'endroit et la réduit.';

        return [
            'assez de memoire' => [400, true, null, true],
            'reduite, « Sans retouche »' => [215, true, 'Photo envoyée « Sans retouche », mais réduite par le serveur : enregistrée couchée ou à l\'envers, elle était trop grande pour être remise à l\'endroit dans sa taille. Taille envoyée : 5600 × 4200 pixels. Taille gardée : 2449 × 3265 pixels.', true],
            'reduite, envoi ordinaire' => [215, false, null, true],
            'jamais remise a l\'endroit, « Sans retouche »' => [110, true, $kept, false],
            'jamais remise a l\'endroit, envoi ordinaire' => [110, false, $kept, false],
        ];
    }

    /** @return array<string, array{0: int, 1: float, 2: float}> orientation, puis hauteur de la moitie noire et de la blanche */
    public static function sideways(): array
    {
        return ['quart de tour vers la droite' => [6, 0.2, 0.8], 'quart de tour vers la gauche' => [8, 0.8, 0.2], 'miroir et quart de tour' => [5, 0.2, 0.8], 'miroir et quart de tour inverse' => [7, 0.8, 0.2]];
    }

    public function testATicketFileIsKeptEncryptedOutsideTheDatabaseAndReplacedCleanly(): void
    {
        $user = (new User())->setUsername('fichiers')->setPassword('test-password')->setEmail('fichiers@example.test')->setEmailVerified(true);
        $receipt = (new CourseReceipt())->setUser($user)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setPurchaseDate(new \DateTime('2026-11-02'))->setTotalAmount(4.20);
        $this->entityManager->persist($user);
        $this->entityManager->persist($receipt);
        $this->entityManager->flush();

        // Une photo de ticket: assez grande pour que sa version legere soit un autre fichier.
        $path = sys_get_temp_dir() . '/ticket-' . bin2hex(random_bytes(4)) . '.jpg';
        $image = imagecreatetruecolor(3000, 2000);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 250, 250, 245));
        // Du grain, comme une vraie photo: un aplat se compresse trop bien pour etre allege.
        for ($i = 0; $i < 30000; ++$i) {
            imagefilledrectangle($image, $x = random_int(0, 2990), $y = random_int(0, 1990), $x + random_int(1, 9), $y + random_int(1, 9), (int) imagecolorallocate($image, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
        }
        imagestring($image, 5, 40, 40, 'EXEMPLE MARCHE - TOTAL 4,20', (int) imagecolorallocate($image, 20, 20, 20));
        imagejpeg($image, $path, 100);
        $clear = (string) file_get_contents($path);

        $attachment = $this->manager->attach($user, $receipt, new UploadedFile($path, 'ticket du 2.jpg', 'image/jpeg', null, true), $path, 'image/jpeg');
        $this->entityManager->flush();
        $first = $this->storage->path($attachment->getPublicId(), $attachment->getContentHash());

        // Un fichier, chiffre, que l'empreinte gardee dans la base designe; la base ne garde pas le contenu.
        self::assertSame([hash('sha256', $clear), strlen($clear), true], [$attachment->getContentHash(), $attachment->getSizeBytes(), $attachment->isEncrypted()]);
        self::assertSame([basename($first)], $this->storage->files());
        self::assertStringNotContainsString(substr($clear, 0, 8), (string) file_get_contents($first));
        self::assertSame($clear, $this->manager->content($attachment));
        self::assertSame(0, (int) $this->entityManager->getConnection()->fetchOne("SELECT COUNT(*) FROM pragma_table_info('course_attachment') WHERE name = 'content'"));

        // La sauvegarde de la base emporte les fichiers des tickets.
        $backups = sys_get_temp_dir() . '/sauvegarde-' . bin2hex(random_bytes(4));
        $backup = new CommandTester((new Application(static::$kernel))->find('app:backup:database'));
        self::assertSame(0, $backup->execute(['--dir' => $backups]));
        self::assertFileEquals($first, $backups . '/tickets/' . basename($first));
        self::assertCount(1, glob($backups . '/data-*.db') ?: []);
        array_map('unlink', array_merge(glob($backups . '/tickets/*') ?: [], glob($backups . '/data-*.db') ?: []));
        rmdir($backups . '/tickets');
        rmdir($backups);

        // Le telechargement rend le fichier d'origine, a son proprietaire seulement.
        $this->client->loginUser($user);
        $url = sprintf('/courses/receipts/%s/attachments/%s/download', $receipt->getPublicId(), $attachment->getPublicId());
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSame($clear, $this->client->getResponse()->getContent());
        self::assertSame('nosniff', $this->client->getResponse()->headers->get('X-Content-Type-Options'));
        $stranger = (new User())->setUsername('voisin')->setPassword('test-password')->setEmail('voisin@example.test')->setEmailVerified(true);
        $this->entityManager->persist($stranger);
        $this->entityManager->flush();
        $this->client->loginUser($stranger);
        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(404);

        // Les pages ont vide la memoire de Doctrine: les objets sont relus depuis la base.
        $this->entityManager->clear();
        $attachment = $this->entityManager->find(\App\Entity\CourseAttachment::class, $attachment->getId());
        $user = $attachment->getUser();

        // Image allegee apres lecture: le nouveau fichier est ecrit a cote, l'original ne part qu'une fois la base
        // enregistree.
        $this->manager->lighten($attachment);
        $second = $this->storage->path($attachment->getPublicId(), $attachment->getContentHash());
        self::assertNotSame($first, $second);
        self::assertSame('image/jpeg', $attachment->getMimeType());
        self::assertFileExists($first);
        self::assertFileExists($second);
        $this->entityManager->flush();
        self::assertFileDoesNotExist($first);
        self::assertSame([basename($second)], $this->storage->files());
        self::assertSame($attachment->getContentHash(), hash('sha256', $this->manager->content($attachment)));

        // Une bande de deux tickets: chaque ticket a son propre fichier.
        $sibling = (new CourseReceipt())->setUser($user)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setPurchaseDate(new \DateTime('2026-11-02'))->setTotalAmount(1.00);
        $this->entityManager->persist($sibling);
        $copy = $this->manager->duplicate($attachment, $sibling);
        $this->entityManager->flush();
        self::assertCount(2, $this->storage->files());
        self::assertSame($this->manager->content($attachment), $this->manager->content($copy));

        // La commande de controle: tout est juste; un fichier que rien ne designe est compte, puis supprime par
        // --prune.
        $command = new CommandTester((new Application(static::$kernel))->find('app:courses:ticket-files'));
        self::assertSame(0, $command->execute([]));
        self::assertStringContainsString('2 pièce(s) dans la base, 2 fichier(s) présent(s) et juste(s)', preg_replace('/\s+/', ' ', $command->getDisplay()));
        $orphan = $this->storage->directory() . '/01ORPHELIN0000000000000000-0000000000000000.bin';
        file_put_contents($orphan, 'reste');
        self::assertSame(0, $command->execute([]));
        self::assertStringContainsString('1 fichier(s) que plus rien ne désigne', preg_replace('/\s+/', ' ', $command->getDisplay()));
        self::assertFileExists($orphan);
        self::assertSame(0, $command->execute(['--prune' => true]));
        self::assertFileDoesNotExist($orphan);
        self::assertCount(2, $this->storage->files());

        // Un fichier abime ou absent est signale, et rien n'est supprime tant qu'il y a un probleme.
        file_put_contents($orphan, 'reste');
        unlink($second);
        self::assertSame(1, $command->execute(['--prune' => true]));
        self::assertStringContainsString('fichier absent', $command->getDisplay());
        self::assertFileExists($orphan);
        unlink($orphan);

        // Sa perte est acceptee: il n'est plus une erreur, et sa page le dit sans proposer de le telecharger.
        self::assertSame(0, $command->execute(['--accept-missing' => true]), $command->getDisplay());
        self::assertStringContainsString('1 fichier(s) présent(s) et juste(s), 0 écrit(s) à l\'instant, 1 fichier(s) perdu(s) dont la perte est acceptée', preg_replace('/\s+/', ' ', $command->getDisplay()));
        self::assertSame(0, $command->execute([]));
        $this->entityManager->clear();
        $lost = $this->entityManager->find(\App\Entity\CourseAttachment::class, $attachment->getId());
        self::assertSame(date('Y-m-d'), $lost->getMissingAcceptedAt()?->format('Y-m-d'));
        $this->client->loginUser($this->entityManager->find(User::class, $user->getId()));
        $page = $this->client->request('GET', '/courses/receipts/' . $lost->getReceipt()->getPublicId());
        self::assertStringContainsString('est perdu, et vous avez accepté sa perte le ' . date('d/m/Y'), $page->filter('[data-file-lost="accepted"]')->text());
        self::assertCount(0, $page->filter('a[href*="/download"]'));

        // Un autre fichier qui manque ensuite reste une erreur; quand plus aucun n'est la, c'est le dossier qui manque:
        // rien n'est accepte.
        $rest = $this->storage->files();
        self::assertCount(1, $rest);
        unlink($this->storage->directory() . '/' . $rest[0]);
        self::assertSame(1, $command->execute([]));
        self::assertStringContainsString('fichier absent', $command->getDisplay());
        self::assertSame(1, $command->execute(['--accept-missing' => true]));
        self::assertStringContainsString('aucune perte n\'est acceptée', preg_replace('/\s+/', ' ', $command->getDisplay()));
        self::assertSame(1, $command->execute([]));
        @unlink($path);
    }
}
