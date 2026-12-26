<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseCategorySeeder;
use App\Service\Course\CourseReceiptReviewService;
use App\Service\UlidGenerator;
use App\Tests\Support\ShopListFixture;
use App\Tests\Support\SwitchableCsrfTokenManager;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * Toutes les adresses de Courses qui modifient quelque chose, lues dans la liste des adresses de l'application (une
 * adresse ajoutee plus tard y entre d'elle-meme).
 *
 * Trois regles, verifiees sur les lignes de la base et pas seulement sur la reponse:
 *  - sans jeton valable, rien ne change;
 *  - l'identifiant d'un autre compte dans l'adresse: refus, rien ne change;
 *  - l'identifiant d'un autre compte dans les donnees envoyees: rien ne change chez lui, et rien chez soi n'y renvoie.
 *
 * Tout est invente.
 */
final class CourseWriteAccessTest extends WebTestCase
{
    /**
     * Table designee par l'identifiant d'une adresse: la premiere dont le debut convient.
     *
     * Une adresse sans correspondance fait echouer la suite.
     */
    private const TARGETS = [
        '/courses/card/{key}/article/{publicId}' => 'course_product',
        '/courses/products/suggestions/' => 'course_product_merge_suggestion',
        '/courses/products/' => 'course_product',
        '/courses/complete/prices/' => 'course_product',
        '/courses/categories/' => 'course_category',
        '/courses/subcategories/' => 'course_subcategory',
        '/courses/chains/' => 'course_chain',
        '/courses/conflicts/' => 'course_offline_conflict',
        '/courses/import-profiles/' => 'course_import_profile',
        '/courses/formats/' => 'course_receipt_format',
        '/courses/labels/' => 'course_label_reading',
        '/courses/offers/' => 'course_offer',
        '/courses/receipts/' => 'course_receipt',
        '/courses/shopping-lists/' => 'course_shopping_list',
        '/courses/shop/lists/' => 'course_shopping_list',
        '/courses/stores/' => 'course_store',
    ];

    /** Tables de la Banque que les Courses designent ou ecrivent: elles suivent les memes regles. */
    private const BANK = ['bank_account', 'bank_category', 'bank_transaction', 'bank_transaction_split'];

    /**
     * Famille fournie des deux comptes dont la categorie de la Banque est a choisir: « /courses/bank-family » la
     * designe par son nom.
     */
    private const PENDING_FAMILY = 'Sport';

    private KernelBrowser $client;
    private Connection $connection;

    /** @var list<string> */
    private array $tables = [];

    /** @var array<string, int> dernier numero de ligne du premier compte, par table */
    private array $limit = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // Le noyau est relance ici avant chaque demande (restart()), pas par le client: les jetons y sont remplaces.
        $this->client->disableReboot();
        SwitchableCsrfTokenManager::$valid = true;
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $manager->getConnection();
        $metadata = $manager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($manager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        $this->tables = [...self::BANK, ...array_map('strval', $this->connection->fetchFirstColumn("SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE 'course\\_%' ESCAPE '\\'"))];
    }

    protected function tearDown(): void
    {
        @unlink($this->connection->getParams()['path'] . '.depart');
        SwitchableCsrfTokenManager::$valid = true;
        parent::tearDown();
    }

    public function testNothingChangesWithoutAValidToken(): void
    {
        [$first] = $this->accounts();
        $this->client->loginUser($first);
        SwitchableCsrfTokenManager::$valid = false;
        $before = $this->rows();
        $checked = 0;
        foreach ($this->writes() as $name => $path) {
            foreach ([true, false] as $json) {
                $status = $this->send($this->url($path, true), $this->fields(true), $json);
                self::assertSame([], $this->changes($before), sprintf('%s modifie la base sans jeton (réponse %d).', $name, $status));
                self::assertLessThan(500, $status, $name);
                ++$checked;
            }
        }
        // La liste vient du routeur: si elle se vidait (prefixe change), ce test ne prouverait plus rien.
        self::assertGreaterThan(140, $checked);
    }

    public function testAnotherAccountsIdentifierInTheAddressIsRefused(): void
    {
        [, $second] = $this->accounts();
        $this->client->loginUser($second);
        $before = $this->rows();
        $checked = 0;
        foreach ($this->writes() as $name => $path) {
            if (!str_contains($path, '{')) {
                continue;
            }
            foreach ([true, false] as $json) {
                $status = $this->send($this->url($path, true), $this->fields(false), $json);
                self::assertSame(404, $status, $name . ' ouvre un objet d\'un autre compte.');
                self::assertSame([], $this->changes($before), $name . ' modifie un autre compte.');
                ++$checked;
            }
        }
        self::assertGreaterThan(80, $checked);
    }

    public function testAnotherAccountsIdentifierInTheFieldsIsIgnored(): void
    {
        [, $second] = $this->accounts();
        $this->client->loginUser($second);
        $before = $this->rows();
        $accepted = 0;
        foreach ($this->writes() as $name => $path) {
            foreach ([true, false] as $json) {
                // Avant de lire les identifiants: la demande precedente a pu supprimer l'objet vise.
                $this->restart();
                $status = $this->send($this->url($path, false), $this->fields(true), $json);
                if ($status === 400) {
                    // Quelques adresses attendent des groupes de valeurs sous ces deux noms.
                    $status = $this->send($this->url($path, false), ['category' => [$this->identifier('course_product', false) => $this->identifier('course_category', true)], 'format' => ['name' => 'Nom inventé']] + $this->fields(true), $json);
                }
                self::assertNotSame(400, $status, $name . ' n\'a pas compris la demande: elle ne prouve rien.');
                self::assertLessThan(500, $status, $name);
                self::assertSame([], $this->changes($before), $name . ' modifie un autre compte.');
                self::assertSame([], $this->crossLinks(), $name . ' rattache une ligne à un autre compte.');
                $accepted += $status < 400 ? 1 : 0;
            }
        }
        // La plupart des demandes sont bien arrivees jusqu'au traitement.
        self::assertGreaterThan(80, $accepted);
    }

    /**
     * Le paiement d'un ticket: ni le compte bancaire ni l'operation d'un autre ne sont pris, meme quand tout le reste
     * est juste.
     */
    public function testAPaymentNeverReachesTheBankOfAnotherAccount(): void
    {
        [, $second] = $this->accounts();
        $this->client->loginUser($second);
        $receipt = $this->identifier('course_receipt', false);
        $this->connection->executeStatement("UPDATE course_receipt SET status = 'pending_review' WHERE public_id = ?", [$receipt]);
        $before = $this->rows();
        $confirm = function (bool $firstAccount, ?bool $firstOperation) use ($receipt): string {
            $this->send('/courses/receipts/' . $receipt . '/review', [
                '_token' => 'x', 'purchaseDate' => '2026-12-01', 'store' => $this->identifier('course_store', false), 'totalToPay' => '1,00',
                'lines' => [['rawLabel' => 'Article inventé', 'kind' => 'product', 'category' => $this->identifier('course_category', false), 'quantity' => '1', 'unit' => 'piece', 'unitPrice' => '1,00', 'lineTotal' => '1,00', 'product' => $this->identifier('course_product', false)]],
                'payments' => [['kind' => 'card', 'amount' => '1,00', 'account' => $this->identifier('bank_account', $firstAccount), 'operation' => $firstOperation === null ? 'new' : $this->identifier('bank_transaction', $firstOperation)]],
            ], false);
            $page = $this->client->getResponse()->isRedirection() ? $this->client->followRedirect() : $this->client->getCrawler();

            // Un refus se lit dans la page, une reussite dans les messages.
            return $page->filter('main')->text() . json_encode(json_decode((string) $page->filter('#flash-messages')->attr('data-flashes'), true), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        };

        self::assertStringContainsString('le compte choisi n\'est pas un compte actif', $confirm(true, null));
        self::assertStringContainsString('le compte choisi n\'est pas un compte actif', $confirm(true, true));
        self::assertStringContainsString('l\'opération choisie est introuvable', $confirm(false, true));
        self::assertSame([[], []], [$this->changes($before), $this->crossLinks()]);
        // La meme demande avec son propre compte passe: les refus tiennent bien au proprietaire.
        self::assertStringContainsString('1,00 € passés en Banque', $confirm(false, null));
        self::assertSame([[], []], [$this->changes($before), $this->crossLinks()]);
    }

    /**
     * Le rattachement d'une famille et la categorie par defaut: la categorie d'un autre compte est refusee, la sienne
     * est prise.
     */
    public function testABankCategoryOfAnotherAccountIsRefusedForTheFamilies(): void
    {
        [, $second] = $this->accounts();
        $sport = (int) $this->connection->fetchOne('SELECT id FROM bank_category WHERE user_id = ? AND name = ?', [$second->getId(), self::PENDING_FAMILY]);
        $this->client->loginUser($second);
        $before = $this->rows();
        $family = (int) $this->connection->fetchOne('SELECT id FROM course_category WHERE user_id = ? AND parent_category_id = ?', [$second->getId(), $sport]);
        self::assertGreaterThan(0, $family);
        $parent = fn (): int => (int) $this->connection->fetchOne('SELECT parent_category_id FROM course_category WHERE id = ?', [$family]);

        $this->send('/courses/bank-family', ['_token' => 'x', 'family' => self::PENDING_FAMILY, 'bankCategory' => $this->identifier('bank_category', true)], false);
        self::assertSame($sport, $parent(), 'La catégorie d\'un autre compte a été acceptée.');
        self::assertSame([[], []], [$this->changes($before), $this->crossLinks()]);

        $this->send('/courses/bank-family', ['_token' => 'x', 'family' => self::PENDING_FAMILY, 'bankCategory' => $this->identifier('bank_category', false)], false);
        self::assertNotSame($sport, $parent(), 'La même demande avec sa propre catégorie doit passer, sinon le refus ne prouve rien.');
        self::assertGreaterThan($this->limit['bank_category'], $parent());
        self::assertSame([[], []], [$this->changes($before), $this->crossLinks()]);
    }

    /**
     * Chaque page de Courses qui prend un identifiant, avec celui de chaque sorte d'objet d'un autre compte:
     * introuvable.
     */
    public function testNoPageOpensWithAnIdentifierOfAnotherAccount(): void
    {
        [, $second] = $this->accounts();
        $this->client->loginUser($second);
        $foreign = [];
        foreach ($this->tables as $table) {
            if (in_array('public_id', array_column($this->connection->fetchAllAssociative('PRAGMA table_info(' . $table . ')'), 'name'), true)) {
                $foreign[$table] = $this->identifier($table, true);
            }
        }
        $checked = $opened = 0;
        foreach (static::getContainer()->get(RouterInterface::class)->getRouteCollection() as $name => $route) {
            $path = $route->getPath();
            if (!str_starts_with($path, '/courses') || !in_array('GET', $route->getMethods() ?: ['GET'], true) || preg_match('/\{(publicId|key)\}/', $path) !== 1) {
                continue;
            }
            foreach ($foreign as $table => $id) {
                foreach (str_contains($path, '{key}') ? ['g' . $id, 'p' . $id] : [$id] as $value) {
                    $url = strtr($path, ['{publicId}' => $value, '{key}' => $value, '{receiptPublicId}' => $this->identifier('course_receipt', false), '{page}' => '1']);
                    $this->client->request('GET', $url);
                    self::assertSame(404, $this->client->getResponse()->getStatusCode(), sprintf('%s ouvre un identifiant de %s d\'un autre compte.', $name, $table));
                    ++$checked;
                }
            }
            // Le meme genre d'objet, chez soi: la page s'ouvre (ou repond autre chose qu'« introuvable »).
            foreach ($foreign as $table => $id) {
                $own = $this->identifier($table, false);
                $this->client->request('GET', strtr($path, ['{publicId}' => $own, '{key}' => 'g' . $own, '{receiptPublicId}' => $this->identifier('course_receipt', false), '{page}' => '1']));
                if ($this->client->getResponse()->getStatusCode() < 400) {
                    ++$opened;
                    break;
                }
            }
        }
        self::assertGreaterThan(400, $checked);
        self::assertGreaterThan(14, $opened);
    }

    /**
     * @return array{User, User} deux comptes, chacun avec au moins une ligne dans chaque table de Courses et dans celles de la Banque qu'elles designent
     */
    private function accounts(): array
    {
        $first = $this->account('premier', []);
        foreach ($this->tables as $table) {
            $this->limit[$table] = (int) $this->connection->fetchOne('SELECT MAX(id) FROM ' . $table);
            self::assertGreaterThan(0, $this->limit[$table], $table . ' est vide: rien n\'y serait verifie.');
        }

        return [$first, $this->account('second', $this->limit)];
    }

    /** @param array<string, int> $after */
    private function account(string $name, array $after): User
    {
        $container = static::getContainer();
        $manager = $container->get(EntityManagerInterface::class);
        $user = (new User())->setUsername($name)->setEmail($name . '@example.test')->setEmailVerified(true)->setPassword('x');
        $manager->persist($user);
        $manager->flush();
        new ShopListFixture($manager, $container->get(BankEncryptionService::class), $container->get(CourseCategorySeeder::class), $user);
        $account = (new BankAccount())->setUser($user)->setEncryptedName((string) $container->get(BankEncryptionService::class)->encrypt('Compte inventé'))->setType(BankAccount::TYPE_CURRENT);
        $manager->persist($account);
        $manager->persist((new BankTransaction())->setUser($user)->setAccount($account)->setDate(new \DateTimeImmutable('2026-12-01'))
            ->setEncryptedLabel((string) $container->get(BankEncryptionService::class)->encrypt('Achat inventé'))
            ->setSignedAmount(1.0, BankTransaction::TYPE_EXPENSE)->setStatus(BankTransaction::STATUS_REAL));
        $manager->flush();
        // La famille fournie « Sport » perd sa categorie de la Banque: elle est a rattacher.
        self::assertSame(1, $this->connection->executeStatement("UPDATE bank_category SET archived_at = '2026-12-01 10:00:00' WHERE user_id = ? AND name = ?", [$user->getId(), self::PENDING_FAMILY]));
        $this->fillEmptyTables((int) $user->getId(), $after);

        return $user;
    }

    /**
     * Une ligne minimale dans chaque table que le jeu d'essai ne remplit pas, d'apres le schema lui-meme: une table
     * ajoutee plus tard est couverte.
     *
     * Plusieurs passes: une ligne peut en demander une autre.
     *
     * @param array<string, int> $after
     */
    private function fillEmptyTables(int $userId, array $after): void
    {
        for ($pass = 0; $pass < 4; ++$pass) {
            foreach ($this->tables as $table) {
                if ($this->connection->fetchOne(sprintf('SELECT 1 FROM %s WHERE id > %d', $table, $after[$table] ?? 0)) !== false) {
                    continue;
                }
                $links = $this->links($table);
                $row = [];
                foreach ($this->connection->fetchAllAssociative('PRAGMA table_info(' . $table . ')') as $column) {
                    $name = (string) $column['name'];
                    $type = strtoupper((string) $column['type']);
                    if (isset($links[$name])) {
                        $target = $links[$name];
                        $row[$name] = $target === 'user' ? $userId : ($this->connection->fetchOne(sprintf('SELECT MAX(id) FROM %s WHERE id > %d', $target, $after[$target] ?? 0)) ?: null);
                        if ($row[$name] === null && (bool) $column['notnull']) {
                            continue 2;
                        }
                    } elseif ($name !== 'id' && (bool) $column['notnull'] && $column['dflt_value'] === null) {
                        $row[$name] = match (true) {
                            $name === 'public_id' => UlidGenerator::generate(),
                            str_contains($type, 'DATE') => '2026-12-01' . (str_contains($type, 'TIME') ? ' 10:00:00' : ''),
                            preg_match('/INT|NUMERIC|BOOL|FLOAT|DOUBLE/', $type) === 1 => 1,
                            $type === 'CLOB' && !str_starts_with($name, 'encrypted') => '[]',
                            // Un type chiffre refuse une valeur lisible; une liste vide se lit aussi bien en texte.
                            str_starts_with($name, 'encrypted') => (string) static::getContainer()->get(BankEncryptionService::class)->encrypt('[]'),
                            default => 'x' . $userId,
                        };
                    }
                }
                $this->connection->insert($table, $row);
            }
        }
    }

    /** @return array<string, string> colonne => table designee */
    private function links(string $table): array
    {
        return array_column($this->connection->fetchAllAssociative('PRAGMA foreign_key_list(' . $table . ')'), 'table', 'from');
    }

    /** @return array<string, string> nom => adresse de chaque ecriture de Courses */
    private function writes(): array
    {
        $writes = [];
        foreach (static::getContainer()->get(RouterInterface::class)->getRouteCollection() as $name => $route) {
            if (str_starts_with($route->getPath(), '/courses') && array_diff($route->getMethods() ?: ['POST'], ['GET', 'HEAD']) !== []) {
                $writes[$name] = $route->getPath();
            }
        }

        return $writes;
    }

    private function url(string $path, bool $first): string
    {
        $table = null;
        foreach (self::TARGETS as $start => $candidate) {
            if (str_starts_with($path, $start)) {
                $table = $candidate;
                break;
            }
        }

        return (string) preg_replace_callback('/\{(\w+)\}/', function (array $match) use ($path, $first, $table): string {
            return match ($match[1]) {
                'decision' => 'accept',
                'key' => 'g' . $this->identifier('course_product_group', $first),
                'itemId' => $this->identifier('course_shopping_list_item', $first),
                'linePublicId' => $this->identifier('course_receipt_line', $first),
                'id' => (string) $this->number('course_price_observation', $first),
                'publicId' => $this->identifier($table ?? self::fail('Adresse à ajouter à TARGETS: ' . $path), $first),
                default => self::fail('Place inconnue dans ' . $path),
            };
        }, $path);
    }

    /** Tous les noms de champs que les ecrans envoient, avec les identifiants d'un des deux comptes. */
    private function fields(bool $first): array
    {
        $product = $this->identifier('course_product', $first);
        $group = 'g' . $this->identifier('course_product_group', $first);
        $store = $this->identifier('course_store', $first);
        $item = $this->identifier('course_shopping_list_item', $first);
        $line = $this->identifier('course_receipt_line', $first);
        $receipt = $this->identifier('course_receipt', $first);
        $list = $this->identifier('course_shopping_list', $first);
        $format = $this->identifier('course_receipt_format', $first);
        $category = $this->identifier('course_category', $first);
        $account = $this->identifier('bank_account', $first);
        $operation = $this->identifier('bank_transaction', $first);
        $row = [
            'account' => $account, 'operation' => $operation, 'transaction' => $operation, 'bankCategory' => $this->identifier('bank_category', $first), 'bankAccount' => $account, 'profile' => $this->identifier('course_import_profile', $first),
            'product' => $product, 'article' => $product, 'target' => $product, 'store' => $store, 'group' => $group, 'key' => $group, 'groupKey' => $group, 'into' => $group,
            'item' => $item, 'list' => $list, 'receipt' => $receipt, 'pending' => $receipt, 'format' => $format, 'formatId' => $format, 'type' => 'Type inventé',
            'category' => $category, 'family' => self::PENDING_FAMILY, 'families' => '1', 'picks' => $item . ',' . $product, 'subcategory' => $this->identifier('course_subcategory', $first),
            'name' => 'Nom inventé', 'label' => 'Nom inventé', 'brand' => 'Marque inventée', 'price' => '1,00', 'amount' => '100', 'unit' => 'piece', 'unitPrice' => '1,00',
            'quantity' => 3, 'contentQuantity' => '5', 'contentUnit' => 'g', 'compareUnit' => 'kg', 'checked' => true, 'op' => 'add', 'action' => 'apply', 'choice' => 'mine',
            'decision' => 'keep', 'scope' => 'list', 'purchaseDate' => '2026-12-01', 'startsOn' => '2026-12-01', 'endsOn' => '2026-12-31', 'totalToPay' => '1,00', 'flash' => '1', 'remove' => '1',
        ];

        return $row + [
            '_token' => 'x',
            'items' => [$item],
            'stores' => [$store],
            'products' => [$product],
            'members' => [$product],
            'counted' => [$category],
            'amounts' => [$category => '10'],
            'rebuyExcluded' => [$category],
            'ids' => [$this->number('course_ai_change', $first)],
            'rows' => [$product => $row, $group => $row, 0 => $row],
            'lines' => [$line => $row, 0 => $row],
            'payments' => [$row],
            // Les ecrans faits d'un formulaire de Symfony: ses champs sous son nom.
            'course_product' => ['_token' => 'x', 'name' => 'Nom inventé', 'usualName' => 'Type inventé', 'category' => $row['category'], 'subcategory' => $row['subcategory'], 'defaultUnit' => 'piece'],
            'course_category' => ['_token' => 'x', 'name' => 'Nom inventé', 'parentCategory' => (string) $this->number('bank_category', $first), 'color' => '#336699', 'icon' => 'fa-solid fa-tag'],
            'bankSplit' => [$operation => CourseReceiptReviewService::SPLIT_REDO],
            'course_shopping_list' => ['_token' => 'x', 'name' => 'Nom inventé'],
            'course_store' => ['_token' => 'x', 'name' => 'Nom inventé', 'country' => 'FR'],
            'course_import_profile' => ['_token' => 'x', 'name' => 'Nom inventé', 'mappingLabel' => 'libelle', 'mappingTotal' => 'total'],
            'course_receipt_upload' => ['_token' => 'x', 'importProfile' => (string) $this->number('course_import_profile', $first), 'account' => $account],
            'actions' => [
                ['id' => 'w-1' . (int) $first, 'op' => 'list.rename', 'at' => '2026-12-01T10:00:00+01:00', 'list' => $list, 'name' => 'Nom inventé', 'base' => ['name' => 'x']],
                ['id' => 'w-2' . (int) $first, 'op' => 'product.edit', 'at' => '2026-12-01T10:00:01+01:00', 'target' => $product, 'fields' => ['brand' => 'X'], 'base' => ['brand' => '']],
                ['id' => 'w-3' . (int) $first, 'op' => 'shelf.price', 'at' => '2026-12-01T10:00:02+01:00', 'product' => $product, 'store' => $store, 'price' => '1,00', 'unit' => 'piece'],
                ['id' => 'w-4' . (int) $first, 'op' => 'product.delete', 'at' => '2026-12-01T10:00:03+01:00', 'target' => $product, 'base' => []],
            ],
        ];
    }

    private function identifier(string $table, bool $first): string
    {
        return (string) $this->connection->fetchOne(sprintf('SELECT public_id FROM %s WHERE id %s %d ORDER BY id LIMIT 1', $table, $first ? '<=' : '>', $this->limit[$table]));
    }

    private function number(string $table, bool $first): int
    {
        return (int) $this->connection->fetchOne(sprintf('SELECT MAX(id) FROM %s WHERE id %s %d', $table, $first ? '<=' : '>', $this->limit[$table]));
    }

    /**
     * Chaque demande part de la meme base: ce que la precedente a archive ou supprime chez son auteur ne ferme pas la
     * porte a la suivante.
     *
     * Rien de ce qu'elle a garde en memoire ne sert non plus, comme en service.
     */
    private function restart(): void
    {
        $path = (string) $this->connection->getParams()['path'];
        $this->connection->close();
        static::$kernel->shutdown();
        if (!is_file($path . '.depart')) {
            copy($path, $path . '.depart');
        }
        copy($path . '.depart', $path);
        static::$kernel->boot();
        static::getContainer()->set('security.csrf.token_manager', new SwitchableCsrfTokenManager());
        $this->connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }

    /** @param array<string, mixed> $fields */
    private function send(string $url, array $fields, bool $json): int
    {
        $this->restart();
        if ($json) {
            $this->client->request('POST', $url, [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'x'], json_encode($fields, JSON_THROW_ON_ERROR));
        } else {
            $this->client->request('POST', $url, $fields, [], ['HTTP_REFERER' => 'http://localhost/courses']);
        }

        return $this->client->getResponse()->getStatusCode();
    }

    /** @return array<string, string> empreinte de chaque ligne du premier compte */
    private function rows(): array
    {
        $rows = [];
        foreach ($this->tables as $table) {
            foreach ($this->connection->fetchAllAssociative(sprintf('SELECT * FROM %s WHERE id <= %d', $table, $this->limit[$table])) as $row) {
                $rows[$table . ' ' . $row['id']] = md5(serialize($row));
            }
        }

        return $rows;
    }

    /**
     * @param array<string, string> $before
     *
     * @return list<string> lignes du premier compte modifiees ou disparues
     */
    private function changes(array $before): array
    {
        return array_keys(array_diff_assoc($before, $this->rows()));
    }

    /** @return list<string> colonnes par lesquelles une ligne d'un compte en designe une de l'autre */
    private function crossLinks(): array
    {
        $found = [];
        foreach ($this->tables as $table) {
            foreach ($this->links($table) as $column => $target) {
                if (isset($this->limit[$target]) && (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %1$s WHERE (id > %2$d AND %3$s <= %4$d) OR (id <= %2$d AND %3$s > %4$d)', $table, $this->limit[$table], $column, $this->limit[$target])) > 0) {
                    $found[] = $table . '.' . $column;
                }
            }
        }

        return $found;
    }
}
