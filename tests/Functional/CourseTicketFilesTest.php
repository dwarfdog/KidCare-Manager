<?php

namespace App\Tests\Functional;

use App\Entity\CourseReceipt;
use App\Entity\User;
use App\Service\Course\CourseAttachmentManager;
use App\Service\Course\CourseAttachmentStorage;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Les fichiers des tickets vivent hors de la base: un fichier chiffre par piece, dans le dossier
 * « tickets » voisin de la base; la base ne garde que l'empreinte. Tout est invente.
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
        // Le dossier suit la base d'essai (var/test.db -> var/tickets): il repart vide.
        self::assertStringEndsWith('/var/tickets', str_replace('\\', '/', $this->storage->directory()));
        foreach ($this->storage->files() as $file) {
            unlink($this->storage->directory() . '/' . $file);
        }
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

        // Un fichier, chiffre, que l'empreinte gardee dans la base designe; la base n'a plus de colonne pour le contenu.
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
        $stranger = (new User())->setUsername('voisin')->setPassword('test-password')->setEmail('voisin@example.test')->setEmailVerified(true);
        $this->entityManager->persist($stranger);
        $this->entityManager->flush();
        $this->client->loginUser($stranger);
        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(404);

        // (Les pages ont vide la memoire de Doctrine: on repart de la base.)
        $this->entityManager->clear();
        $attachment = $this->entityManager->find(\App\Entity\CourseAttachment::class, $attachment->getId());
        $user = $attachment->getUser();

        // Image allegee apres lecture: le nouveau fichier est ecrit a cote, l'original ne part qu'une fois la base enregistree.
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

        // La commande de controle: tout est juste; un fichier que rien ne designe est compte, puis supprime par --prune.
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
        @unlink($path);
    }
}
