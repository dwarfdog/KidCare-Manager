<?php

namespace App\Tests\Functional;

use App\Entity\CourseOfflineConflict;
use App\Entity\CourseProductGroup;
use App\Entity\CourseShopGesture;
use App\Entity\CourseShoppingList;
use App\Entity\CourseShoppingListItem;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseListLineMerger;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Gestes envoyes pendant qu'un autre processus ecrit la meme liste: ils attendent, puis partent de ce qu'il a laisse.
 */
final class CourseListWriteLockTest extends WebTestCase
{
    private KernelBrowser $client;
    private string $token = '';
    private CourseShoppingList $list;
    private CourseShoppingListItem $line;
    private string $folder;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $manager = $this->em();
        $metadata = $manager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($manager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        $user = (new User())->setUsername('attente')->setPassword('test-password')->setEmail('attente@example.test')->setEmailVerified(true);
        $group = (new CourseProductGroup())->setUser($user)->setEncryptedName((string) static::getContainer()->get(BankEncryptionService::class)->encrypt('Mimolette'))->setCompare('kg');
        $this->line = (new CourseShoppingListItem())->setGroup($group)->setDesiredQuantity(3)->setUnit('piece');
        $this->list = (new CourseShoppingList())->setUser($user)->setName('Essai')->addItem($this->line);
        foreach ([$user, $group, $this->list] as $entity) {
            $manager->persist($entity);
        }
        $manager->flush();
        $this->client->loginUser($user);
        $this->token = json_decode($this->client->request('GET', '/courses')->filter('#course-shop-config')->text(), true, 512, JSON_THROW_ON_ERROR)['token'];
        $this->folder = sys_get_temp_dir() . '/list-lock-' . bin2hex(random_bytes(6));
        (new Filesystem())->mkdir($this->folder);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->folder);
        parent::tearDown();
    }

    /**
     * @dataProvider gestures
     *
     * @param callable(string, string): array{0: string, 1: array<string, mixed>} $request adresse et corps, selon la cle du type et la ligne
     * @param list<string>                                                        $elsewhere ce que l'autre processus ecrit (« ligne »: colonne = valeur)
     * @param list<array{0: int|float, 1: bool}>                                  $lines     la liste a la fin
     */
    public function testAGestureStartsFromWhatTheOtherOneLeft(callable $request, array $elsewhere, array $lines): void
    {
        [$url, $body] = $request('g' . $this->line->getGroup()?->getPublicId(), $this->line->getPublicId());
        $sql = array_map(fn (string $set): string => sprintf('UPDATE course_shopping_list_item SET %s WHERE id = %d', $set, $this->line->getId()), $elsewhere);
        $this->whileHeld(1.5, [...$sql, 'UPDATE course_shopping_list SET version = version + 1'], fn () => $this->post(str_replace('LISTE', $this->list->getPublicId(), $url), $body));
        self::assertResponseIsSuccessful();
        $rows = $this->em()->getConnection()->fetchAllAssociative('SELECT desired_quantity, checked FROM course_shopping_list_item ORDER BY checked, desired_quantity');
        self::assertEquals($lines, array_map(static fn (array $row): array => [(float) $row['desired_quantity'], (bool) $row['checked']], $rows));
        self::assertSame(2, (int) $this->em()->getConnection()->fetchOne('SELECT version FROM course_shopping_list'), 'Chaque changement avance le compteur de la liste.');
    }

    /** @return iterable<string, array{0: callable, 1: list<string>, 2: list<array{0: int|float, 1: bool}>}> */
    public static function gestures(): iterable
    {
        $item = static fn (array $body): callable => static fn (string $key, string $line): array => ['/courses/shop/lists/LISTE/items/' . $line, $body];
        yield 'deux « + »' => [$item(['step' => 1, 'stepUnit' => 'piece']), ['desired_quantity = 4'], [[5, false]]];
        yield '« + » sur une ligne cochee entre-temps' => [$item(['step' => 1, 'stepUnit' => 'piece']), ['checked = 1'], [[1, false], [3, true]]];
        yield 'coche, puis plus demande' => [$item(['checked' => true, 'shown' => ['quantity' => 3, 'unit' => 'piece']]), ['desired_quantity = 5'], [[2, false], [3, true]]];
        yield 'deux ajouts' => [static fn (string $key): array => ['/courses/shop/add', ['list' => 'LISTE', 'key' => $key, 'quantity' => 2]], ['desired_quantity = 4'], [[6, false]]];
        yield '« Retirer les articles pris »' => [static fn (string $key, string $line): array => ['/courses/shop/lists/LISTE', ['removeChecked' => true, 'lines' => [['id' => $line, 'quantity' => 3, 'unit' => 'piece', 'checked' => true]]]], ['checked = 1', 'desired_quantity = 5'], [[2, true]]];
        yield 'envoi des gestes gardes' => [static fn (string $key, string $line): array => ['/courses/shop/replay', ['actions' => [['id' => 'r-1', 'at' => gmdate('Y-m-d\TH:i:s\Z'), 'op' => 'step', 'delta' => 1, 'unit' => 'piece', 'list' => 'LISTE', 'item' => $line]]]], ['desired_quantity = 4'], [[5, false]]];
    }

    /** Le meme envoi arrive deux fois en meme temps: le second attend, et reconnait l'action du premier. */
    public function testAnActionReceivedMeanwhileIsNotDoneTwice(): void
    {
        $user = (int) $this->em()->getConnection()->fetchOne('SELECT id FROM user');
        $known = sprintf("INSERT INTO course_offline_action (user_id, action_id, op, made_at_ms, outcome, encrypted_result, received_at) VALUES (%d, 'c-1', 'list.create', 1, 'applied', '%s', datetime('now'))", $user, static::getContainer()->get(BankEncryptionService::class)->encrypt((string) json_encode(['map' => ['tmp-x' => $this->list->getPublicId()]])));
        $answer = $this->whileHeld(1.5, [$known], fn (): array => $this->post('/courses/shop/replay', ['actions' => [['id' => 'c-1', 'at' => gmdate('Y-m-d\TH:i:s\Z'), 'op' => 'list.create', 'tempId' => 'tmp-x', 'name' => 'Essai']]]));
        self::assertSame(['c-1'], $answer['applied'] ?? null);
        self::assertSame([], $answer['rejected']);
        self::assertSame(['tmp-x' => $this->list->getPublicId()], $answer['idMap']);
        self::assertSame(1, $this->em()->getRepository(CourseShoppingList::class)->count([]));
        self::assertSame(0, $this->em()->getRepository(CourseOfflineConflict::class)->count([]));
    }

    /** Une page de l'application archive la liste telle que l'autre l'a laissee: elle a change, elle reste. */
    public function testArchivingWaitsAndSeesTheChange(): void
    {
        $form = $this->client->request('GET', '/courses/shopping-lists')->filter('form[action$="' . $this->list->getPublicId() . '/archive"]')->form();
        $this->whileHeld(1.5, ['UPDATE course_shopping_list_item SET desired_quantity = 5', 'UPDATE course_shopping_list SET version = version + 1'], fn () => $this->client->submit($form));
        self::assertResponseRedirects('/courses/shopping-lists');
        self::assertNull($this->em()->getConnection()->fetchOne('SELECT archived_at FROM course_shopping_list'));
    }

    public function testLinesAreJoinedFromWhatTheOtherOneLeft(): void
    {
        $twin = (new CourseShoppingListItem())->setGroup($this->line->getGroup())->setDesiredQuantity(1)->setUnit('piece');
        $this->list->addItem($twin);
        $this->em()->persist($twin);
        $this->em()->flush();
        $user = $this->list->getUser() ?? throw new \LogicException('Compte absent.');
        $this->whileHeld(1.5, ['UPDATE course_shopping_list_item SET desired_quantity = 4 WHERE id = ' . $this->line->getId()], static fn (): array => static::getContainer()->get(CourseListLineMerger::class)->merge($user));
        self::assertSame([5.0], array_map('floatval', $this->em()->getConnection()->fetchFirstColumn('SELECT desired_quantity FROM course_shopping_list_item')));
    }

    /** La base reste prise: rien n'est ecrit, et la reponse est celle qu'un appareil garde dans sa file (503 sans « error »). */
    public function testABusyBaseAnswersThatTheGestureIsToBeSentAgain(): void
    {
        $send = fn (): array => $this->post('/courses/shop/lists/' . $this->list->getPublicId() . '/items/' . $this->line->getPublicId(), ['step' => 1, 'stepUnit' => 'piece', 'ids' => ['step' => 'a-1']]);
        [$answer, $waited] = $this->whileHeld(19, [], static function () use ($send): array {
            $start = microtime(true);

            return [$send(), microtime(true) - $start];
        });
        self::assertResponseStatusCodeSame(503);
        self::assertLessThan(18, $waited, 'La reponse arrive avant que l\'appareil cesse d\'attendre (20 s).');
        self::assertSame(['busy' => true], $answer);
        self::assertSame(0, $this->em()->getRepository(CourseShopGesture::class)->count([]));

        // Renvoye par la file, sous le meme identifiant: compte une fois.
        $row = ['id' => 'a-1', 'at' => gmdate('Y-m-d\TH:i:s\Z'), 'op' => 'step', 'delta' => 1, 'unit' => 'piece', 'list' => $this->list->getPublicId(), 'item' => $this->line->getPublicId()];
        $this->whileHeld(19, [], fn (): array => $this->post('/courses/shop/replay', ['actions' => [$row]]));
        self::assertResponseStatusCodeSame(503, 'La file garde tout, et renvoie plus tard.');
        foreach ([1, 2] as $_) {
            self::assertSame(['a-1'], $this->post('/courses/shop/replay', ['actions' => [$row]])['applied']);
        }
        self::assertSame(4.0, (float) $this->em()->getConnection()->fetchOne('SELECT desired_quantity FROM course_shopping_list_item'));
    }

    /**
     * @template T
     *
     * @param list<string>  $sql
     * @param callable(): T $do
     *
     * @return T
     */
    private function whileHeld(float $seconds, array $sql, callable $do): mixed
    {
        $signal = $this->folder . '/pris-' . bin2hex(random_bytes(4));
        $path = (string) $this->em()->getConnection()->fetchAssociative('PRAGMA database_list')['file'];
        $process = new Process([\PHP_BINARY, dirname(__DIR__) . '/Fixtures/hold_base_lock_process.php', $signal], input: json_encode(['path' => $path, 'seconds' => $seconds, 'sql' => $sql], JSON_THROW_ON_ERROR), timeout: 60);
        $process->start();
        $end = microtime(true) + 20;
        while (!is_file($signal)) {
            if (!$process->isRunning() || microtime(true) > $end) {
                self::fail($process->getOutput() . $process->getErrorOutput());
            }
            usleep(5000);
        }
        $result = $do();
        $process->wait();
        self::assertTrue($process->isSuccessful(), $process->getErrorOutput());
        $this->em()->clear();

        return $result;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function post(string $url, array $body): array
    {
        $json = str_replace('"LISTE"', '"' . $this->list->getPublicId() . '"', (string) json_encode($body));
        $this->client->request('POST', $url, [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->token, 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], $json);

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
