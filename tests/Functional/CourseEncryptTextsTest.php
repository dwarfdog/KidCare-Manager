<?php

namespace App\Tests\Functional;

use App\Command\CourseEncryptTextsCommand;
use App\Entity\CoursePicture;
use App\Entity\CourseShoppingList;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Entity\UserNotification;
use App\Repository\UserNotificationRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseTextKey;
use App\Service\UlidGenerator;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Conversion des textes lisibles des Courses (app:courses:encrypt-texts), sur une base qui porte les deux sortes de
 * colonnes.
 *
 * Tout est invente.
 */
final class CourseEncryptTextsTest extends KernelTestCase
{
    private Connection $connection;
    private int $user;

    protected function setUp(): void
    {
        self::bootKernel();
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $manager->getConnection();
        $metadata = $manager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($manager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        // Une base en cours de conversion porte les deux sortes de colonnes, toutes facultatives (Version20261224000000
        // et 010000).
        foreach (CourseEncryptTextsCommand::COLUMNS as $table => $columns) {
            $this->addColumns($table, array_keys($columns));
        }
        foreach (CourseEncryptTextsCommand::ALSO_READABLE as $table => $columns) {
            $this->addColumns($table, $columns);
        }
        $user = (new User())->setUsername('essai')->setEmail('essai@example.test')->setPassword('x');
        $manager->persist($user);
        $manager->flush();
        $this->user = (int) $user->getId();
        $this->connection->insert('course_store', $this->row('course_store', ['encrypted_name' => $this->encryption()->encrypt('Magasin inventé'), 'chain' => 'Enseigne Zébulon', 'osm_ref' => 'node/123', 'latitude' => 48.5, 'longitude' => 7.75]));
        $this->connection->insert('course_picture', $this->row('course_picture', ['data' => base64_encode("\x89PNG\0image"), 'source_url' => 'https://example.test/Zebulon.png']));
        $this->connection->insert('course_product', $this->row('course_product', ['encrypted_name' => $this->encryption()->encrypt('Biscuit'), 'barcode' => '0123456789012']));
        $this->connection->insert('course_receipt_line', $this->row('course_receipt_line', ['receipt_id' => 1, 'encrypted_raw_label' => $this->encryption()->encrypt('BISC'), 'barcode' => '123456789012']));
        $this->connection->insert('course_store_alias', $this->row('course_store_alias', ['store_id' => 1, 'normalized_label' => 'zebulon centre']));
        $this->connection->insert('course_product_alias', $this->row('course_product_alias', ['store_id' => 1, 'product_id' => 1, 'normalized_label' => 'bisc farfadet']));
        $this->connection->insert('course_chain', $this->row('course_chain', ['name' => 'Enseigne Zébulon', 'chain_key' => 'enseignezebulon']));
        $this->connection->insert('course_shopping_list', $this->row('course_shopping_list', ['name' => 'Fête de Farfadet']));
        $this->connection->insert('course_line_hint', $this->row('course_line_hint', ['chain_key' => 'enseignezebulon', 'label_hash' => hash('sha256', 'bisc farfadet'), 'encrypted_hint' => $this->encryption()->encrypt('{}')]));
        $this->connection->insert('course_receipt', $this->row('course_receipt', ['store_chain_guess' => 'Enseigne Zébulon', 'reading_notes' => '["Remarque farfadet"]', 'detected_payments' => '[]']));
    }

    public function testADryRunVerifiesEverythingAndWritesNothing(): void
    {
        $before = $this->rows();
        $tester = $this->convert(['--dry-run' => true]);
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('rien n\'a été enregistré', $tester->getDisplay());
        self::assertSame($before, $this->rows());
        // Des nombres, jamais un texte.
        self::assertDoesNotMatchRegularExpression('/z[ée]bulon|farfadet/i', $tester->getDisplay());
    }

    public function testEveryTextIsEncryptedWithItsKeyAndASecondRunChangesNothing(): void
    {
        $tester = $this->convert();
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame('Fête de Farfadet', $this->opened('course_shopping_list', 'encrypted_name'));
        self::assertSame('Enseigne Zébulon', $this->opened('course_store', 'encrypted_chain'));
        self::assertSame('Enseigne Zébulon', $this->opened('course_receipt', 'encrypted_store_chain_guess'));
        self::assertSame('["Remarque farfadet"]', $this->opened('course_receipt', 'encrypted_reading_notes'));
        self::assertNull($this->value('course_receipt', 'encrypted_detected_payments'));
        self::assertSame(['node/123', '48.500000,7.750000'], [$this->opened('course_store', 'encrypted_osm_ref'), $this->opened('course_store', 'encrypted_position')]);
        self::assertSame("\x89PNG\0image", $this->opened('course_picture', 'encrypted_data'));
        self::assertSame('0123456789012', $this->opened('course_product', 'encrypted_barcode'));
        // Un code lu sans son zero de tete designe le meme article.
        self::assertSame($this->value('course_product', 'barcode_key'), $this->value('course_receipt_line', 'barcode_key'));

        $keys = static::getContainer()->get(CourseTextKey::class);
        self::assertSame($keys->of($this->user, CourseTextKey::PRODUCT_ALIAS, 'bisc farfadet'), $this->value('course_product_alias', 'label_key'));
        self::assertSame($keys->of($this->user, CourseTextKey::STORE_ALIAS, 'zebulon centre'), $this->value('course_store_alias', 'label_key'));
        self::assertSame($keys->of($this->user, CourseTextKey::CHAIN, 'enseignezebulon'), $this->value('course_chain', 'name_key'));
        self::assertSame($keys->ofHint($this->user, 'enseignezebulon', hash('sha256', 'bisc farfadet')), $this->value('course_line_hint', 'hint_key'));
        // La meme chose chez un autre compte, ou dans une autre colonne, ne se reconnait pas.
        self::assertNotSame($keys->of($this->user + 1, CourseTextKey::PRODUCT_ALIAS, 'bisc farfadet'), $this->value('course_product_alias', 'label_key'));
        self::assertNotSame($keys->of($this->user, CourseTextKey::STORE_ALIAS, 'bisc farfadet'), $this->value('course_product_alias', 'label_key'));

        $before = $this->rows();
        self::assertSame(0, $this->convert()->getStatusCode());
        self::assertSame($before, $this->rows());
    }

    public function testARowCreatedInBetweenIsConvertedByTheNextRun(): void
    {
        $this->convert();
        $this->connection->insert('course_shopping_list', $this->row('course_shopping_list', ['name' => 'Seconde liste']));
        self::assertSame(0, $this->convert()->getStatusCode());
        self::assertSame('Seconde liste', $this->encryption()->decrypt((string) $this->connection->fetchOne('SELECT encrypted_name FROM course_shopping_list ORDER BY id DESC LIMIT 1')));
    }

    public function testTheReadableColumnsAreEmptiedThenRemovedAndNotBefore(): void
    {
        require_once dirname(__DIR__, 2) . '/migrations/Version20261224020000.php';
        /** @var \Doctrine\Migrations\AbstractMigration $migration */
        $migration = (new \ReflectionClass('DoctrineMigrations\\Version20261224020000'))->newInstance($this->connection, new \Psr\Log\NullLogger());
        $refused = null;
        try {
            $migration->up(new Schema());
        } catch (\Doctrine\Migrations\Exception\AbortMigration $error) {
            $refused = $error->getMessage();
        }
        self::assertStringContainsString('encore lisible(s)', (string) $refused);

        self::assertSame(0, $this->convert(['--clear-readable' => true])->getStatusCode());
        self::assertDoesNotMatchRegularExpression('/z[ée]bulon|farfadet|node\/123|\d{12}/iu', (string) json_encode(array_map(static fn (array $rows): array => array_map(static fn (array $row): array => array_diff_key($row, ['public_id' => 1]), $rows), $this->rows()), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
        self::assertSame('Fête de Farfadet', $this->opened('course_shopping_list', 'encrypted_name'));

        require_once dirname(__DIR__, 2) . '/migrations/Version20261224050000.php';
        /** @var \Doctrine\Migrations\AbstractMigration $notifications */
        $notifications = (new \ReflectionClass('DoctrineMigrations\\Version20261224050000'))->newInstance($this->connection, new \Psr\Log\NullLogger());
        foreach ([$migration, $notifications] as $last) {
            $last->up(new Schema());
            foreach ($last->getSql() as $query) {
                $this->connection->executeStatement($query->getStatement());
            }
        }
        $columns = array_column($this->connection->fetchAllAssociative('PRAGMA table_info(course_shopping_list)'), 'name');
        self::assertNotContains('name', $columns);
        // La commande sert alors de controle: tout se dechiffre, rien a ecrire.
        $before = $this->rows();
        $tester = $this->convert();
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame($before, $this->rows());
        // Et la base est celle que les entites attendent.
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        self::assertSame([], (new SchemaTool($manager))->getUpdateSchemaSql($manager->getMetadataFactory()->getAllMetadata()));
        self::assertSame('Fête de Farfadet', $manager->getRepository(CourseShoppingList::class)->findOneBy([])->getName());
        self::assertSame(7.75, $manager->getRepository(CourseStore::class)->findOneBy([])->getLongitude());
        self::assertSame("\x89PNG\0image", $manager->getRepository(CoursePicture::class)->findOneBy([])->getBinary());
    }

    /**
     * Le titre et le texte des notifications suivent le meme chemin; la regle « une seule fois par evenement » ne les
     * lit pas.
     */
    public function testNotificationsAreEncryptedAndStillShownAndNeverRepeated(): void
    {
        require_once dirname(__DIR__, 2) . '/migrations/Version20261224050000.php';
        /** @var \Doctrine\Migrations\AbstractMigration $migration */
        $migration = (new \ReflectionClass('DoctrineMigrations\\Version20261224050000'))->newInstance($this->connection, new \Psr\Log\NullLogger());
        $this->connection->insert('user_notification', $this->row('user_notification', ['kind' => 'warning', 'title' => 'Opération à vérifier', 'message' => 'La mensualité « Zébulon » de 12,34 €.', 'dedupe_key' => 'bank_unverified:X']));
        try {
            $migration->up(new Schema());
            self::fail('Le titre lisible aurait dû être refusé.');
        } catch (\Doctrine\Migrations\Exception\AbortMigration $error) {
            self::assertStringContainsString('app:courses:encrypt-texts --clear-readable', $error->getMessage());
        }
        self::assertSame(0, $this->convert(['--clear-readable' => true])->getStatusCode());
        self::assertSame(['title' => null, 'message' => null], $this->connection->fetchAssociative('SELECT title, message FROM user_notification'));

        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $user = $manager->find(User::class, $this->user);
        $found = static::getContainer()->get(UserNotificationRepository::class)->findOneByDedupe($user, 'bank_unverified:X');
        self::assertSame(['Opération à vérifier', 'La mensualité « Zébulon » de 12,34 €.'], [$found->getTitle(), $found->getMessage()]);
        $manager->persist((new UserNotification())->setUser($user)->setKind('information')->setTitle('Garde imminente')->setMessage('Demain.')->setDedupeKey('care_upcoming:Y'));
        $manager->flush();
        self::assertStringStartsWith('v1:', (string) $this->connection->fetchOne("SELECT encrypted_title FROM user_notification WHERE dedupe_key = 'care_upcoming:Y'"));
        self::assertNull($this->connection->fetchOne("SELECT title FROM user_notification WHERE dedupe_key = 'care_upcoming:Y'"));
        $this->expectException(\Doctrine\DBAL\Exception\UniqueConstraintViolationException::class);
        $manager->persist((new UserNotification())->setUser($user)->setKind('information')->setTitle('Garde imminente')->setMessage('Demain.')->setDedupeKey('care_upcoming:Y'));
        $manager->flush();
    }

    /**
     * Vider une colonne ne vide pas le fichier: l'essai a blanc dit ce qui s'y lit encore, et plus rien une fois le
     * fichier reecrit.
     */
    public function testTheDryRunTellsWhenOldTextsAreStillReadableInTheFile(): void
    {
        for ($list = 1; $list <= 40; ++$list) {
            $this->connection->insert('course_shopping_list', $this->row('course_shopping_list', ['name' => 'Fête de Farfadet numéro ' . $list]));
        }
        $this->convert(['--clear-readable' => true]);
        $file = (string) $this->connection->getParams()['path'];
        self::assertStringContainsString('Fête de Farfadet numéro', (string) file_get_contents($file), 'Le scenario ne laisse aucun ancien texte: il ne prouve rien.');

        $display = (string) preg_replace('/\s+/', ' ', $this->convert(['--dry-run' => true])->getDisplay());
        self::assertMatchesRegularExpression('/[1-9]\d* ancien\(s\) texte\(s\) des Courses ou des notifications se lisent encore dans le fichier de la base/', $display);
        self::assertStringContainsString('VACUUM', $display);
        self::assertDoesNotMatchRegularExpression('/z[ée]bulon|farfadet/i', $display);

        $this->connection->executeStatement('VACUUM');
        $this->connection->executeStatement('PRAGMA wal_checkpoint(TRUNCATE)');
        self::assertStringNotContainsString('Fête de Farfadet', (string) file_get_contents($file));
        $display = (string) preg_replace('/\s+/', ' ', $this->convert(['--dry-run' => true])->getDisplay());
        self::assertStringContainsString('aucun ancien texte des Courses ni des notifications ne s\'y lit', $display);
        self::assertStringNotContainsString('se lisent encore', $display);
    }

    public function testAnotherKeyIsRefusedAndNothingIsWritten(): void
    {
        $before = $this->rows();
        $other = base64_encode(str_repeat('k', 32));
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $tester = new CommandTester(new CourseEncryptTextsCommand($this->connection, $manager, new BankEncryptionService($other), new CourseTextKey($other)));
        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('BANK_ENCRYPTION_KEY', $tester->getDisplay());
        self::assertSame($before, $this->rows());
    }

    /**
     * Base d'une version sans chiffrement: refus sans l'option, conversion complete avec elle, puis plus rien a
     * accepter.
     */
    public function testABaseWithoutAnyEncryptedValueNeedsAnExplicitOption(): void
    {
        $this->withoutEncryptedValue();
        $before = $this->rows();
        foreach ([[], ['--dry-run' => true], ['--clear-readable' => true]] as $options) {
            $tester = $this->convert($options);
            self::assertSame(1, $tester->getStatusCode());
            self::assertStringContainsString('--first-encryption', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
            self::assertSame($before, $this->rows());
        }
        $tester = $this->convert(['--dry-run' => true, '--first-encryption' => true]);
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame($before, $this->rows());

        $tester = $this->convert(['--first-encryption' => true, '--clear-readable' => true]);
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('acceptée sans preuve', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        self::assertSame('Fête de Farfadet', $this->opened('course_shopping_list', 'encrypted_name'));
        self::assertNull($this->value('course_shopping_list', 'name'));
        // Le passage suivant prouve la cle sur ce que celui-ci a ecrit, meme si seules les listes sont chiffrees.
        $this->connection->insert('course_shopping_list', $this->row('course_shopping_list', ['name' => 'Autre fête']));
        self::assertSame(0, $this->convert()->getStatusCode());
    }

    /** L'option n'ecarte jamais une cle fausse: une valeur chiffree, dans n'importe quelle table, doit s'ouvrir. */
    public function testTheOptionDoesNotAcceptAnotherKeyWhenAValueIsEncrypted(): void
    {
        $this->withoutEncryptedValue();
        $this->connection->insert('course_category', $this->row('course_category', ['encrypted_name' => $this->encryption()->encrypt('Épicerie')]));
        self::assertSame(0, $this->convert(['--dry-run' => true])->getStatusCode());
        $before = $this->rows();
        $other = base64_encode(str_repeat('k', 32));
        $tester = new CommandTester(new CourseEncryptTextsCommand($this->connection, static::getContainer()->get(EntityManagerInterface::class), new BankEncryptionService($other), new CourseTextKey($other)));
        self::assertSame(1, $tester->execute(['--first-encryption' => true]));
        self::assertStringContainsString('n\'ouvre pas une valeur déjà chiffrée (course_category.encrypted_name)', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        self::assertSame($before, $this->rows());
    }

    private function withoutEncryptedValue(): void
    {
        foreach (['course_product', 'course_receipt_line', 'course_line_hint', 'course_product_alias'] as $table) {
            $this->connection->executeStatement('DELETE FROM ' . $table);
        }
        $this->connection->executeStatement("UPDATE course_store SET encrypted_name = ''");
    }

    /** @param array<string, bool> $options */
    private function convert(array $options = []): CommandTester
    {
        $tester = new CommandTester(static::getContainer()->get(CourseEncryptTextsCommand::class));
        $tester->execute($options);

        return $tester;
    }

    /** @param list<string> $columns */
    private function addColumns(string $table, array $columns): void
    {
        $known = array_column($this->connection->fetchAllAssociative('PRAGMA table_info(' . $table . ')'), 'name');
        foreach (array_diff($columns, $known) as $column) {
            $this->connection->executeStatement(sprintf('ALTER TABLE %s ADD COLUMN %s CLOB DEFAULT NULL', $table, $column));
        }
    }

    /**
     * Une ligne complete d'apres la table: les colonnes obligatoires absentes de $values recoivent une valeur neutre.
     *
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private function row(string $table, array $values): array
    {
        $row = $values + ['user_id' => $this->user];
        foreach ($this->connection->fetchAllAssociative('PRAGMA table_info(' . $table . ')') as $column) {
            $name = (string) $column['name'];
            if ($name !== 'id' && !array_key_exists($name, $row) && (bool) $column['notnull'] && $column['dflt_value'] === null) {
                $row[$name] = match (true) {
                    $name === 'public_id' => UlidGenerator::generate(),
                    str_contains((string) $column['type'], 'DATE') => '2026-12-01 10:00:00',
                    (string) $column['type'] === 'CLOB' => '[]',
                    default => 0,
                };
            }
        }

        return $row;
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function rows(): array
    {
        $rows = [];
        foreach (array_keys(CourseEncryptTextsCommand::COLUMNS + CourseEncryptTextsCommand::KEYS) as $table) {
            $rows[$table] = $this->connection->fetchAllAssociative('SELECT * FROM ' . $table);
        }

        return $rows;
    }

    private function value(string $table, string $column): ?string
    {
        $value = $this->connection->fetchOne(sprintf('SELECT %s FROM %s', $column, $table));

        return $value === null ? null : (string) $value;
    }

    private function opened(string $table, string $column): string
    {
        $value = $this->value($table, $column);
        self::assertStringStartsWith('v1:', (string) $value);

        return $this->encryption()->decrypt($value);
    }

    private function encryption(): BankEncryptionService
    {
        return static::getContainer()->get(BankEncryptionService::class);
    }
}
