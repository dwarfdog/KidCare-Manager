<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\BankTransaction;
use App\Entity\CourseReceipt;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Entity\UserNotification;
use App\Service\ActivityLogger;
use App\Service\BankAuditLogger;
use App\Service\Course\CourseAttachmentManager;
use App\Service\Course\CourseAuditLogger;
use App\Service\Course\CoursePendingUploadStore;
use App\Service\UserAccountManager;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Supprimer un compte efface toutes ses donnees, Banque et Courses comprises.
 *
 * SQLite tourne sans controle des cles etrangeres.
 */
final class AccountDeletionTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }

    public function testDeletingAnAccountRemovesItsBankCoursesAndNotificationDataOnly(): void
    {
        $leaving = $this->household('partant');
        $staying = $this->household('voisin');
        $leavingId = (int) $leaving->getId();
        $stayingId = (int) $staying->getId();
        $uploads = static::getContainer()->get(CoursePendingUploadStore::class);
        $tokens = [];
        foreach ([$leaving, $staying] as $user) {
            $source = (string) tempnam(sys_get_temp_dir(), 'ticket_');
            file_put_contents($source, 'contenu inventé');
            $tokens[] = $uploads->keep($user, new UploadedFile($source, 'ticket.pdf', 'application/pdf', null, true), []);
            @unlink($source);
        }
        // Les envois en attente d'une suite de tests ne vont jamais dans le dossier de l'application.
        $directory = (string) static::getContainer()->getParameter('app.courses.pending_uploads_dir');
        self::assertStringNotContainsString('/var/course-pending-uploads', str_replace('\\', '/', $directory));

        static::getContainer()->get(UserAccountManager::class)->deleteAccount($leaving);
        $this->entityManager->clear();

        foreach (['bank_account', 'bank_category', 'bank_transaction', 'course_store', 'user_notification'] as $table) {
            self::assertSame(0, $this->rows($table, $leavingId), $table . ': il reste des lignes du compte supprime.');
            self::assertSame($table === 'bank_transaction' ? 2 : 1, $this->rows($table, $stayingId), $table . ': les lignes de l\'autre compte ont ete touchees.');
        }
        self::assertSame([], glob($directory . '/' . $tokens[0] . '.*'), 'Un envoi du compte supprime est reste sur le disque.');
        self::assertCount(2, glob($directory . '/' . $tokens[1] . '.*') ?: []);

        // Le menage planifie (app:courses:read) retire celui qui reste une fois son heure passee.
        foreach (glob($directory . '/' . $tokens[1] . '.*') ?: [] as $path) {
            touch($path, time() - 3700);
        }
        (new CommandTester((new Application(self::$kernel))->find('app:courses:read')))->execute([]);
        self::assertSame([], glob($directory . '/' . $tokens[1] . '.*'));
        self::assertNull($this->entityManager->getRepository(User::class)->find($leavingId));
        self::assertNotNull($this->entityManager->getRepository(User::class)->find($stayingId));
    }

    /** Les images de tickets mises de cote par un remplacement partent avec le compte; celles des autres comptes restent. */
    public function testDeletingAnAccountRemovesItsReplacedTicketImages(): void
    {
        $manager = static::getContainer()->get(CourseAttachmentManager::class);
        $ids = [];
        foreach (['partant', 'voisin'] as $name) {
            $user = $this->household($name);
            $receipt = (new CourseReceipt())->setUser($user)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setPurchaseDate(new \DateTime('2026-11-02'));
            $this->entityManager->persist($receipt);
            $source = (string) tempnam(sys_get_temp_dir(), 'ticket_');
            file_put_contents($source, 'image inventée de ' . $name);
            $ids[$name] = $manager->attach($user, $receipt, new UploadedFile($source, 'ticket.jpg', 'image/jpeg', null, true), $source, 'image/jpeg')->getPublicId();
            $this->entityManager->flush();
            @unlink($source);
        }
        $root = dirname(__DIR__, 2) . '/var/images-de-tickets-remplacees/essai-' . bin2hex(random_bytes(4));
        $folders = [$root . '-a' => ['partant'], $root . '-b' => ['partant', 'voisin']];
        try {
            foreach ($folders as $folder => $names) {
                mkdir($folder, 0700, true);
                foreach ($names as $name) {
                    file_put_contents($folder . '/' . $name . '.bin', $name);
                }
                file_put_contents($folder . '/fichiers-remplaces.json', json_encode(array_map(static fn (string $name): array => ['attachment' => $ids[$name], 'file' => $name . '.bin'], $names)));
            }
            $user = $this->entityManager->getRepository(User::class)->findOneBy(['username' => 'partant']);
            self::assertNotNull($user);
            static::getContainer()->get(UserAccountManager::class)->deleteAccount($user);

            self::assertDirectoryDoesNotExist($root . '-a');
            self::assertSame(['fichiers-remplaces.json', 'voisin.bin'], array_map('basename', glob($root . '-b/*') ?: []));
            self::assertSame([['attachment' => $ids['voisin'], 'file' => 'voisin.bin']], json_decode((string) file_get_contents($root . '-b/fichiers-remplaces.json'), true));
        } finally {
            foreach (array_keys($folders) as $folder) {
                array_map('unlink', glob($folder . '/*') ?: []);
                @rmdir($folder);
            }
        }
    }

    /**
     * Les trois journaux gardent les actions d'un compte supprime sans son identifiant, sauf la ligne qui note la
     * suppression.
     */
    public function testTheJournalsForgetTheLoginOfADeletedAccount(): void
    {
        $leaving = $this->household('partant');
        $staying = $this->household('voisin');
        $container = static::getContainer();
        $record = static function (User $user) use ($container): void {
            $container->get(ActivityLogger::class)->record($user, 'account.profile_update', 'Profil utilisateur modifié.');
            $container->get(BankAuditLogger::class)->record($user, 'bank.account.create', 'bank_account', 'compte');
            $container->get(CourseAuditLogger::class)->record($user, 'courses.store.create', 'course_store', 'magasin');
        };
        $record($leaving);
        $record($staying);
        $this->entityManager->flush();
        // Un identifiant change depuis: l'ancien, deja ecrit, part aussi.
        $leaving->setUsername('parti');
        $record($leaving);
        $this->entityManager->flush();

        $container->get(UserAccountManager::class)->deleteAccount($leaving);

        $connection = $container->get(Connection::class);
        foreach (['activity_log' => ['parti'], 'bank_audit_log' => [], 'course_audit_log' => []] as $table => $kept) {
            self::assertSame($kept, $connection->fetchFirstColumn("SELECT actor_identifier FROM $table WHERE user_id IS NULL AND actor_identifier IS NOT NULL"), $table);
            self::assertSame(2 + count($kept), (int) $connection->fetchOne("SELECT COUNT(*) FROM $table WHERE user_id IS NULL"), $table . ': une action a disparu.');
            self::assertSame(['voisin'], $connection->fetchFirstColumn("SELECT actor_identifier FROM $table WHERE user_id = ?", [$staying->getId()]), $table);
        }
        self::assertSame('account.delete', $connection->fetchOne("SELECT action FROM activity_log WHERE actor_identifier = 'parti'"));
    }

    /**
     * Les details d'une action nomment une nounou ou une semaine type: ces noms partent avec le compte, pas les nombres
     * ni les dates.
     */
    public function testTheJournalsForgetTheNamesNotedByADeletedAccount(): void
    {
        $leaving = $this->household('partant');
        $staying = $this->household('voisin');
        $container = static::getContainer();
        $logger = $container->get('monolog.logger');
        self::assertInstanceOf(Logger::class, $logger);
        $logger->pushHandler($file = new TestHandler());
        $details = ['nanny' => 'Zorblaxine DUPONTEL', 'template' => 'zorblax', 'copy' => 'Zorblax (copie)', 'segments' => 2, 'start' => '2026-11-02T08:00:00+01:00', 'payment' => '01JDZZZZZZZZZZZZZZZZZZZZZZ', 'lines' => [['label' => 'Zorblax', 'from' => 'product']]];
        foreach ([$leaving, $staying] as $user) {
            $container->get(ActivityLogger::class)->record($user, 'care.create', 'Garde créée.', $details);
            $container->get(BankAuditLogger::class)->record($user, 'bank.sync.begin', 'bank_sync_connection', 'lien', $details);
            $container->get(CourseAuditLogger::class)->record($user, 'courses.list.merge', 'course_shopping_list_item', 'ligne', $details);
        }
        $this->entityManager->flush();
        $container->get(UserAccountManager::class)->deleteAccount($leaving);

        $connection = $container->get(Connection::class);
        $kept = ['segments' => 2, 'start' => '2026-11-02T08:00:00+01:00', 'payment' => '01JDZZZZZZZZZZZZZZZZZZZZZZ', 'lines' => [['from' => 'product']]];
        foreach (['activity_log', 'bank_audit_log', 'course_audit_log'] as $table) {
            self::assertSame($kept, json_decode((string) $connection->fetchOne("SELECT context FROM $table WHERE user_id IS NULL AND action <> 'account.delete'"), true), $table);
            self::assertSame($details, json_decode((string) $connection->fetchOne("SELECT context FROM $table WHERE user_id = ?", [$staying->getId()]), true), $table);
        }
        // Les fichiers du serveur ne s'effacent pas avec un compte: ces noms n'y sont jamais ecrits.
        $lines = (string) json_encode(array_map(static fn (LogRecord $record): array => $record->context, $file->getRecords()));
        self::assertStringContainsString('bank_sync_connection', $lines);
        self::assertStringNotContainsStringIgnoringCase('zorblax', $lines);
    }

    private function household(string $username): User
    {
        $user = (new User())->setUsername($username)->setEmail($username . '@example.test')->setPassword('x');
        $account = (new BankAccount())->setUser($user)->setEncryptedName('Compte ' . $username)->setType(BankAccount::TYPE_CURRENT);
        $category = (new BankCategory())->setUser($user)->setName('Courses')->setType(BankCategory::TYPE_EXPENSE);
        $this->entityManager->persist($user);
        $this->entityManager->persist($account);
        $this->entityManager->persist($category);
        foreach (['2026-11-02', '2026-11-03'] as $date) {
            $this->entityManager->persist((new BankTransaction())
                ->setUser($user)->setAccount($account)->setCategory($category)
                ->setDate(new \DateTimeImmutable($date))->setEncryptedLabel('Achat')
                ->setSignedAmount(12.5, BankTransaction::TYPE_EXPENSE)->setStatus(BankTransaction::STATUS_REAL));
        }
        $this->entityManager->persist((new CourseStore())->setUser($user)->setEncryptedName('Magasin')->setChain('Enseigne')->setCountry('FR'));
        $this->entityManager->persist((new UserNotification())->setUser($user)->setKind('information')->setTitle('Essai')->setMessage('Message')->setDedupeKey('essai-' . $username));
        $this->entityManager->flush();

        return $user;
    }

    private function rows(string $table, int $userId): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE user_id = ?', $table), [$userId]);
    }
}
