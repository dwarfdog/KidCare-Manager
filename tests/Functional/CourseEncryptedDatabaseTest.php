<?php

namespace App\Tests\Functional;

use App\Entity\BankCategory;
use App\Entity\BankSyncConnection;
use App\Entity\CourseCategory;
use App\Entity\CourseChain;
use App\Entity\CourseImportProfile;
use App\Entity\CourseLabelReading;
use App\Entity\CourseOffer;
use App\Entity\CourseOfflineAction;
use App\Entity\CoursePicture;
use App\Entity\CoursePriceObservation;
use App\Entity\CourseProduct;
use App\Entity\CourseProductAlias;
use App\Entity\CourseProductGroup;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptFormat;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseReceiptPayment;
use App\Entity\CourseSettings;
use App\Entity\CourseShoppingList;
use App\Entity\CourseStore;
use App\Entity\CourseStoreAlias;
use App\Entity\CourseSubcategory;
use App\Entity\User;
use App\Repository\CourseChainRepository;
use App\Repository\CourseProductAliasRepository;
use App\Repository\CourseStoreAliasRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseBarcodeLookup;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Rien de ce qui est ecrit dans les Courses ne se lit dans le fichier de la base, et tout se relit et se retrouve par
 * l'application.
 *
 * Tout est invente.
 */
final class CourseEncryptedDatabaseTest extends KernelTestCase
{
    /**
     * Colonnes de texte de toute l'application qui restent lisibles.
     *
     * Dans les Courses: identifiants, codes, reglages, dates, empreintes, jamais un texte lu ou saisi. Ailleurs: ce que
     * la page de confidentialite dit lisible (categories, noms des objectifs, identite des nounous...), et ce qui est
     * chiffre ou hache avant d'arriver a l'entite (user.totp_secret, user.backup_codes).
     */
    private const READABLE = [
        'activity_log' => ['public_id', 'actor_identifier', 'action', 'message', 'context'],
        'bank_account' => ['public_id', 'type', 'sync_account_uid'],
        'bank_alert_setting' => ['public_id', 'type', 'target_type', 'target_public_id'],
        'bank_anticipated_charge' => ['public_id', 'frequency'],
        'bank_anticipated_skip' => ['period'],
        'bank_asset' => ['public_id', 'name', 'type'],
        'bank_attachment' => ['public_id', 'mime_type', 'content', 'content_hash'],
        'bank_audit_log' => ['public_id', 'actor_identifier', 'action', 'entity_type', 'entity_public_id', 'context'],
        'bank_balance_check' => ['public_id'],
        'bank_budget' => ['public_id', 'period_type'],
        'bank_category' => ['public_id', 'name', 'type', 'color', 'icon', 'budget_family', 'income_nature'],
        'bank_category_rule' => ['public_id', 'match_type', 'pattern'],
        'bank_goal' => ['public_id', 'name', 'status'],
        'bank_household_member' => ['public_id', 'name', 'color'],
        'bank_import_batch' => ['public_id', 'original_filename', 'errors'],
        'bank_import_profile' => ['public_id', 'delimiter', 'date_format', 'mapping'],
        'bank_loan_postponement' => ['public_id', 'month'],
        'bank_loan_statement' => ['public_id'],
        'bank_recurring_rule' => ['public_id', 'frequency', 'period_attachment'],
        'bank_simulation' => ['public_id', 'name', 'horizon', 'assumptions'],
        'bank_sync_connection' => ['public_id', 'bank_name', 'country', 'status', 'state', 'session_id'],
        'bank_sync_credential' => ['public_id', 'application_id'],
        'bank_transaction' => ['public_id', 'type', 'status', 'source', 'import_hash', 'imported_state_hash', 'transfer_group', 'nature', 'anticipated_period', 'receipt_split'],
        'bank_transaction_split' => ['public_id'],
        'calendar_subscription' => ['public_id', 'access_token'],
        'care' => ['public_id', 'nanny_display_name', 'nanny_snapshot_key', 'month', 'segment_group', 'status', 'non_realization_reason', 'notes'],
        'care_absence' => ['public_id', 'type', 'notes'],
        'care_slot_preset' => ['public_id', 'label', 'start_time', 'end_time'],
        'care_template' => ['public_id', 'name', 'week_schedule'],
        'course_ai_change' => ['public_id', 'batch_id', 'kind', 'status'],
        'course_ai_usage' => ['public_id', 'model', 'trigger_kind', 'status', 'purpose'],
        'course_attachment' => ['public_id', 'mime_type', 'content_hash', 'original_hash'],
        'course_audit_log' => ['public_id', 'actor_identifier', 'action', 'entity_type', 'entity_public_id', 'context'],
        'course_budget' => ['period_key', 'excluded_families', 'family_amounts'],
        'course_category' => ['public_id', 'color', 'icon'],
        'course_chain' => ['public_id', 'picture_ref', 'name_key'],
        'course_import_profile' => ['public_id', 'delimiter', 'date_format'],
        'course_label_reading' => ['public_id'],
        'course_line_hint' => ['public_id', 'hint_key'],
        'course_offer' => ['public_id', 'unit', 'content_unit'],
        'course_offline_action' => ['action_id', 'op', 'outcome'],
        'course_offline_conflict' => ['public_id', 'kind', 'op', 'target_kind', 'target_id', 'action_id', 'field', 'resolution'],
        'course_picture' => ['public_id', 'mime', 'source'],
        'course_price_observation' => ['source', 'origin', 'origin_ref', 'unit', 'content_unit', 'confidence', 'currency'],
        'course_product' => ['public_id', 'default_unit', 'content_unit', 'compare_unit', 'barcode_source', 'research_source', 'research_confidence', 'picture_ref', 'proposed_unit', 'proposed_source', 'content_source', 'barcode_key'],
        'course_product_alias' => ['public_id', 'label_key'],
        'course_product_group' => ['public_id', 'compare_unit', 'picture_ref'],
        'course_product_merge_suggestion' => ['public_id', 'status'],
        'course_receipt' => ['public_id', 'source_format', 'status', 'store_country_guess'],
        'course_receipt_format' => ['public_id', 'country'],
        'course_receipt_line' => ['public_id', 'unit', 'confidence', 'kind', 'content_unit', 'kept_unit', 'barcode_key'],
        'course_receipt_payment' => ['public_id', 'kind'],
        'course_settings' => ['public_id', 'ai_model', 'product_ai_model'],
        'course_shop_gesture' => ['gesture_id', 'item_public_id', 'op'],
        'course_shopping_list' => ['public_id'],
        'course_shopping_list_item' => ['public_id', 'unit'],
        'course_store' => ['public_id', 'country'],
        'course_store_alias' => ['public_id', 'label_key'],
        'course_subcategory' => ['public_id'],
        'course_tidy_request' => ['public_id', 'products', 'model', 'status', 'batch_id', 'error'],
        'course_tidy_run' => ['public_id', 'status', 'summary'],
        'monthly_payment' => ['public_id', 'nanny_display_name', 'nanny_snapshot_key', 'month'],
        'monthly_payment_adjustment' => ['public_id', 'nanny_snapshot_key', 'kind', 'origin_month', 'label'],
        'monthly_payment_installment' => ['public_id', 'mode', 'note'],
        'nanny' => ['public_id', 'firstname', 'lastname', 'address_line1', 'address_line2', 'postal_code', 'city', 'country', 'invite_code'],
        'nanny_assignment' => ['public_id', 'week_mode', 'cycle'],
        'nanny_document' => ['public_id', 'type', 'mime_type', 'content_hash'],
        'nanny_rate' => ['public_id', 'nanny_snapshot_key'],
        'school_holiday_period' => ['zone', 'label', 'school_year'],
        'user' => ['public_id', 'username', 'email', 'email_verification_token_hash', 'roles', 'password', 'dashboard_preferences', 'school_zone', 'totp_secret', 'backup_codes'],
        'user_notification' => ['public_id', 'kind', 'link', 'dedupe_key'],
    ];

    /**
     * Colonnes dont le code chiffre lui-meme le contenu (BankEncryptionService, DocumentEncryptionService): le type de
     * Doctrine n'y veille pas.
     *
     * Une nouvelle colonne prend un type encrypted_*.
     */
    private const ENCRYPTED_BY_THE_CODE = [
        'bank_account' => ['encrypted_name', 'encrypted_iban'],
        'bank_anticipated_charge' => ['encrypted_label'],
        'bank_attachment' => ['encrypted_original_name'],
        'bank_recurring_rule' => ['encrypted_label'],
        'bank_sync_credential' => ['encrypted_private_key'],
        'bank_transaction' => ['encrypted_label', 'encrypted_receipt_label'],
        'bank_transaction_split' => ['encrypted_label'],
        'course_ai_change' => ['encrypted_before', 'encrypted_after'],
        'course_attachment' => ['encrypted_original_name'],
        'course_line_hint' => ['encrypted_hint'],
        'course_offline_conflict' => ['encrypted_label', 'encrypted_mine', 'encrypted_theirs', 'encrypted_message', 'encrypted_payload'],
        'course_price_observation' => ['encrypted_label'],
        'course_product' => ['encrypted_name', 'encrypted_precision', 'encrypted_german_name', 'encrypted_brand'],
        'course_product_group' => ['encrypted_name'],
        'course_product_merge_suggestion' => ['encrypted_reason'],
        'course_receipt' => ['encrypted_ocr_raw_text', 'encrypted_store_name_guess'],
        'course_receipt_line' => ['encrypted_raw_label'],
        'course_shopping_list_item' => ['encrypted_brand', 'encrypted_label'],
        'course_store' => ['encrypted_name', 'encrypted_address'],
        'course_tidy_request' => ['encrypted_types', 'encrypted_notes'],
        'nanny_document' => ['encrypted_original_name', 'encrypted_content'],
    ];

    /** Types de Doctrine qui ne portent jamais un texte. Tout autre type est regarde. */
    private const NO_TEXT = ['integer', 'smallint', 'bigint', 'boolean', 'decimal', 'float', 'date', 'date_immutable', 'time', 'time_immutable', 'datetime', 'datetime_immutable'];

    private EntityManagerInterface $manager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->manager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->manager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->manager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }

    public function testEveryTextColumnIsEncryptedOrKnownToHoldNoText(): void
    {
        // Le type de Doctrine decide du chiffrement, pas le nom: chaque colonne de chaque entite, d'apres sa
        // declaration.
        $readable = $byTheCode = [];
        $encrypted = 0;
        foreach ($this->manager->getMetadataFactory()->getAllMetadata() as $entity) {
            foreach ($entity->getFieldNames() as $field) {
                [$type, $column] = [(string) $entity->getTypeOfField($field), $entity->getColumnName($field)];
                if (str_starts_with($type, 'encrypted_')) {
                    self::assertStringStartsWith('encrypted_', $column, $entity->getTableName());
                    ++$encrypted;
                } elseif (in_array($type, self::NO_TEXT, true)) {
                    // Une position exacte est aussi personnelle qu'une adresse.
                    self::assertDoesNotMatchRegularExpression('/^(lat|lon|lng|latitude|longitude)$/', $column, $entity->getTableName());
                } elseif (str_starts_with($column, 'encrypted_')) {
                    $byTheCode[$entity->getTableName()][] = $column;
                } else {
                    $readable[$entity->getTableName()][] = $column;
                }
            }
        }
        self::assertGreaterThan(30, $encrypted);
        $sorted = static fn (array $tables): array => array_map(static function (array $columns): array {
            sort($columns);

            return $columns;
        }, $tables);
        self::assertEquals($sorted(self::READABLE), $sorted($readable), 'Une nouvelle colonne de texte est chiffrée (types encrypted_*), ou inscrite ici si elle ne porte aucun texte lu ou saisi (Courses), ou si la page de confidentialité la dit lisible (Banque, Nounou, compte).');
        self::assertEquals($sorted(self::ENCRYPTED_BY_THE_CODE), $sorted($byTheCode), 'Une colonne nommée encrypted_* sans un type encrypted_* n\'est chiffrée par personne : lui donner ce type.');
    }

    public function testNothingWrittenCanBeReadInTheDatabaseFileAndEverythingIsFoundAgain(): void
    {
        $user = $this->fill();
        $this->manager->clear();

        $connection = $this->manager->getConnection();
        $path = (string) ($connection->getParams()['path'] ?? '');
        self::assertFileExists($path);
        $file = (string) file_get_contents($path) . (is_file($path . '-wal') ? (string) file_get_contents($path . '-wal') : '');
        self::assertStringContainsString('essai@example.test', $file, 'Le fichier lu est bien celui de la base.');
        self::assertDoesNotMatchRegularExpression('/zorblax/i', $file);
        foreach (['0123456789012', '4006381333931', 'node/987654321', '48.123456', '7.654321', base64_encode('zorblax-image')] as $value) {
            self::assertStringNotContainsString($value, $file, $value);
        }

        // Et l'application relit et retrouve tout.
        $user = $this->manager->find(User::class, $user->getId());
        $one = fn (string $class): object => $this->manager->getRepository($class)->findOneBy([]);
        self::assertSame('Zorblax liste', $one(CourseShoppingList::class)->getName());
        self::assertSame(['Zorblax marché', 'node/987654321', 48.123456, 7.654321], [$one(CourseStore::class)->getChain(), $one(CourseStore::class)->getOsmRef(), $one(CourseStore::class)->getLatitude(), $one(CourseStore::class)->getLongitude()]);
        self::assertSame('zorblax-image', $one(CoursePicture::class)->getBinary());
        self::assertSame([['method' => 'zorblax carte', 'amount' => 12.0]], $one(CourseReceipt::class)->getDetectedPayments());
        self::assertSame([], $one(CourseReceipt::class)->getProcessingErrors());
        self::assertSame(['label' => 'zorblax'], $one(CourseLabelReading::class)->getReading());
        self::assertSame(['category' => null, 'splits' => [['label' => 'Zorblax cadeau', 'amount' => 12.0, 'category' => null]]], $one(CourseReceiptPayment::class)->getPreviousState());
        self::assertSame([[['uid' => 'u1', 'name' => 'Zorblax compte', 'iban_tail' => '7391']], 'Refus : Zorblax compte'], [$one(BankSyncConnection::class)->getRemoteAccounts(), $one(BankSyncConnection::class)->getLastError()]);
        self::assertNotNull(static::getContainer()->get(CourseStoreAliasRepository::class)->findOneForUserByLabel($user, 'zorblax centre'));
        self::assertNotNull(static::getContainer()->get(CourseProductAliasRepository::class)->findOneForUserStoreAndLabel($user, $one(CourseStore::class), 'zorblax bisc'));
        self::assertNull(static::getContainer()->get(CourseStoreAliasRepository::class)->findOneForUserByLabel($user, 'zorblax'));
        self::assertSame(['zorblaxmarche'], array_keys(static::getContainer()->get(CourseChainRepository::class)->mapForUser($user)));
        // Le code lu sans son zero de tete designe le meme article; sa fiche d'Open Food Facts n'est pas demandee: le
        // contenu est connu.
        $found = static::getContainer()->get(CourseBarcodeLookup::class)->lookup($user, '123456789012');
        self::assertSame(['sure', $one(CourseProduct::class)->getPublicId()], [$found['certainty'], $found['product']['publicId'] ?? null]);
    }

    public function testReadingARowThenSavingItDoesNotRewriteItAndAChangedTextMovesItsKey(): void
    {
        $user = $this->fill();
        $this->manager->clear();
        $row = fn (): array => $this->manager->getConnection()->fetchAssociative('SELECT encrypted_label, label_key FROM course_store_alias');
        $before = $row();
        $alias = $this->manager->getRepository(CourseStoreAlias::class)->findOneBy([]);
        $this->manager->flush();
        self::assertSame($before, $row());
        $alias->setNormalizedLabel('zorblax gare');
        $this->manager->flush();
        self::assertNotSame($before['label_key'], $row()['label_key']);
        $aliases = static::getContainer()->get(CourseStoreAliasRepository::class);
        $user = $this->manager->find(User::class, $user->getId());
        self::assertSame([false, true], [$aliases->findOneForUserByLabel($user, 'zorblax centre') !== null, $aliases->findOneForUserByLabel($user, 'zorblax gare') !== null]);

        // Une enseigne n'a qu'une fiche, quelle que soit son ecriture.
        $this->expectException(UniqueConstraintViolationException::class);
        $this->manager->persist((new CourseChain())->setUser($user)->setName('ZORBLAX MARCHE'));
        $this->manager->flush();
    }

    /** L'etat lisible d'une operation passe dans la colonne chiffree, sans perte dans un sens ni dans l'autre. */
    public function testTheStateBeforeAReceiptMovesToItsEncryptedColumnAndBack(): void
    {
        $this->fill();
        $connection = $this->manager->getConnection();
        $connection->executeStatement('ALTER TABLE course_receipt_payment DROP COLUMN encrypted_previous_state');
        $connection->executeStatement('ALTER TABLE course_receipt_payment ADD COLUMN previous_state CLOB DEFAULT NULL');
        $state = (string) json_encode(['category' => null, 'splits' => [['label' => 'Zorblax été', 'amount' => 4.0, 'category' => null]]], JSON_PRESERVE_ZERO_FRACTION);
        $connection->executeStatement('UPDATE course_receipt_payment SET previous_state = ?, attached_existing = 1', [$state]);
        $row = static fn (): array => $connection->fetchAssociative('SELECT * FROM course_receipt_payment') ?: [];
        $run = $this->migrate(...);

        $run('20261225110000', 'up');
        $first = $row();
        self::assertSame($state, $first['previous_state']);
        self::assertStringStartsWith('v1:', $first['encrypted_previous_state']);
        $run('20261225110000', 'up');
        self::assertSame($first, $row(), 'Relancée, la migration ne change rien.');

        // Un etat ecrit dans la seule colonne lisible entre les deux migrations n'est pas perdu.
        $connection->executeStatement('UPDATE course_receipt_payment SET encrypted_previous_state = NULL');
        $run('20261225120000', 'up');
        self::assertArrayNotHasKey('previous_state', $row());
        $this->manager->clear();
        self::assertSame(json_decode($state, true), $this->manager->getRepository(CourseReceiptPayment::class)->findOneBy([])?->getPreviousState());

        $run('20261225120000', 'down');
        self::assertSame($state, $row()['previous_state']);
        $run('20261225110000', 'down');
        self::assertSame([$state, false], [$row()['previous_state'], array_key_exists('encrypted_previous_state', $row())]);
    }

    /** Les comptes et la derniere erreur d'une connexion bancaire passent dans leurs colonnes chiffrees, et en reviennent. */
    public function testTheAccountsOfABankConnectionMoveToTheirEncryptedColumnsAndBack(): void
    {
        $this->fill();
        $connection = $this->manager->getConnection();
        foreach ([
            'ALTER TABLE bank_sync_connection DROP COLUMN encrypted_remote_accounts',
            'ALTER TABLE bank_sync_connection DROP COLUMN encrypted_last_error',
            "ALTER TABLE bank_sync_connection ADD COLUMN remote_accounts CLOB DEFAULT '[]' NOT NULL",
            'ALTER TABLE bank_sync_connection ADD COLUMN last_error VARCHAR(255) DEFAULT NULL',
            "ALTER TABLE bank_import_profile ADD COLUMN name VARCHAR(120) DEFAULT '' NOT NULL",
        ] as $statement) {
            $connection->executeStatement($statement);
        }
        $accounts = (string) json_encode([['uid' => 'u/1', 'name' => 'Zorblax été', 'iban_tail' => '7391']]);
        $readable = ['remote_accounts' => $accounts, 'last_error' => 'Refus : « Zorblax été »'];
        $connection->update('bank_sync_connection', $readable, ['bank_name' => 'Banque']);
        $row = static fn (): array => $connection->fetchAssociative('SELECT * FROM bank_sync_connection') ?: [];

        $this->migrate('20261225130000', 'up');
        $first = $row();
        self::assertSame($readable, array_intersect_key($first, $readable));
        self::assertStringStartsWith('v1:', $first['encrypted_remote_accounts']);
        self::assertStringStartsWith('v1:', $first['encrypted_last_error']);
        $this->migrate('20261225130000', 'up');
        self::assertSame($first, $row(), 'Relancée, la migration ne change rien.');

        // Des valeurs ecrites dans les seules colonnes lisibles entre les deux migrations ne sont pas perdues.
        $connection->executeStatement('UPDATE bank_sync_connection SET encrypted_remote_accounts = NULL, encrypted_last_error = NULL');
        $this->migrate('20261225140000', 'up');
        self::assertSame([], array_intersect_key($row(), $readable));
        self::assertNotContains('name', $connection->fetchFirstColumn("SELECT name FROM pragma_table_info('bank_import_profile')"));
        $this->manager->clear();
        $saved = $this->manager->getRepository(BankSyncConnection::class)->findOneBy([]);
        self::assertSame([json_decode($accounts, true), $readable['last_error']], [$saved?->getRemoteAccounts(), $saved?->getLastError()]);

        $this->migrate('20261225140000', 'down');
        self::assertEquals($readable, array_intersect_key($row(), $readable));
        $this->migrate('20261225130000', 'down');
        self::assertEquals($readable, array_intersect_key($row(), $readable));
        self::assertArrayNotHasKey('encrypted_remote_accounts', $row());
    }

    /** Joue une migration sur la base du test, dans un sens (« up ») ou dans l'autre (« down »). */
    private function migrate(string $version, string $way): void
    {
        // Les migrations ne sont pas chargees d'office (hors de l'autoload): la classe est lue depuis son fichier.
        require_once dirname(__DIR__, 2) . '/migrations/Version' . $version . '.php';
        $connection = $this->manager->getConnection();
        $class = 'DoctrineMigrations\\Version' . $version;
        $migration = new $class($connection, new NullLogger());
        $migration->{$way}(new Schema());
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement(), $query->getParameters());
        }
    }

    private function fill(): User
    {
        $secret = static fn (string $text): string => (string) static::getContainer()->get(BankEncryptionService::class)->encrypt($text);
        $user = (new User())->setUsername('essai')->setEmail('essai@example.test')->setPassword('x');
        $this->manager->persist($user);
        $bank = (new BankCategory())->setUser($user)->setName('Alimentation')->setType(BankCategory::TYPE_EXPENSE);
        $this->manager->persist($bank);
        $this->manager->flush();

        $family = (new CourseCategory())->setUser($user)->setName('Zorblax famille')->setParentCategory($bank);
        $store = (new CourseStore())->setUser($user)->setEncryptedName($secret('Zorblax centre'))->setChain('Zorblax marché')->setOsmRef('node/987654321')->setPosition(48.123456, 7.654321);
        $type = (new CourseProductGroup())->setUser($user)->setEncryptedName($secret('Zorblax type'))->setCompare('unit', 'zorblaxon');
        $product = (new CourseProduct())->setUser($user)->setEncryptedName($secret('Zorblax biscuit'))->setCategory($family)->setGroup($type)->setBarcode('0123456789012')->setBarcodeSource(CourseProduct::BARCODE_SOURCE_USER)->setPackageQuantity(200)->setContentUnit('g')->setImageUrl('https://example.test/zorblax.jpg')->markResearched('claude', 'high', 'https://example.test/zorblax');
        $receipt = (new CourseReceipt())->setUser($user)->setStore($store)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setPurchaseDate(new \DateTime('2026-12-01'))->setTotalAmount(12)->setStoreChainGuess('Zorblax marché')->setReadingFormat('zorblax')->setDetectedPayments([['method' => 'zorblax carte', 'amount' => 12.0]])->setReadingNotes(['Zorblax : remarque']);
        $receipt->addLine((new CourseReceiptLine())->setUser($user)->setEncryptedRawLabel($secret('ZORBLAX BISC'))->setProduct($product)->setCategory($family)->setQuantity(1)->setUnit('piece')->setUnitPrice(12)->setLineTotal(12)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH)->setBarcode('4006381333931'));
        $receipt->addPayment((new CourseReceiptPayment())->setUser($user)->setAmount(12)->setAttachedExisting(true)->setPreviousState(['category' => null, 'splits' => [['label' => 'Zorblax cadeau', 'amount' => 12.0, 'category' => null]]]));
        $action = (new CourseOfflineAction())->setUser($user)->setActionId('a1')->setOp('add')->setOutcome('done')->setMadeAtMs(1)->setResult(['reason' => 'zorblax']);
        foreach ([
            $family, $store, $type, $product, $receipt, $action,
            (new CourseSubcategory())->setUser($user)->setCategory($family)->setName('Zorblax sous-famille'),
            (new CourseShoppingList())->setUser($user)->setName('Zorblax liste'),
            (new CourseStoreAlias())->setUser($user)->setStore($store)->setNormalizedLabel('zorblax centre'),
            (new CourseProductAlias())->setUser($user)->setStore($store)->setProduct($product)->setNormalizedLabel('zorblax bisc'),
            (new CourseChain())->setUser($user)->setName('Zorblax marché'),
            (new CourseOffer())->setUser($user)->setProduct($product)->setStore($store)->setUnitPrice(1)->setUnit('piece')->setStartsOn(new \DateTime('2026-12-01'))->setEndsOn(new \DateTime('2026-12-02'))->setNote('zorblax note'),
            (new CourseSettings())->setUser($user)->setSearchPlaces([['label' => 'Zorblax-ville', 'lat' => 48.1, 'lon' => 7.6]]),
            new CourseLabelReading($user, $product, $store, ['label' => 'zorblax'], new \DateTimeImmutable('2026-12-01')),
            (new CoursePriceObservation())->setUser($user)->setProduct($product)->setSource(CoursePriceObservation::SOURCE_PUBLIC)->setObservedOn(new \DateTime('2026-12-01'))->setUnit('piece')->setUnitPrice(1)->setSourceLabel('zorblax label')->setPlaceName('Zorblax place')->setSourceUrl('https://example.test/zorblax')->setRecordedAt(new \DateTime()),
            (new CoursePicture())->setUser($user)->setBinary('zorblax-image')->setSize(1, 1)->setSourceUrl('https://example.test/zorblax.png'),
            (new CourseReceiptFormat())->setUser($user)->setName('Zorblax format')->setDetectText('ZORBLAX')->setCountry('FR')->setConfig(['total' => 'zorblax']),
            (new BankSyncConnection())->setUser($user)->setBank('Banque', 'FR')->activate('session', null, [['uid' => 'u1', 'name' => 'Zorblax compte', 'iban_tail' => '7391']])->recordSync('Refus : Zorblax compte'),
            (new CourseImportProfile())->setUser($user)->setName('Zorblax profil')->setMapping(['label' => 'zorblax']),
        ] as $entity) {
            $this->manager->persist($entity);
        }
        $this->manager->flush();

        return $user;
    }
}
