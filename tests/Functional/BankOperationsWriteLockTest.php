<?php

namespace App\Tests\Functional;

use App\Controller\CourseAiJournalController;
use App\Controller\CourseConflictController;
use App\Controller\CourseProductController;
use App\Controller\CourseShopController;
use App\Controller\MonthlyPaiementController;
use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\BankImportBatch;
use App\Entity\BankTransaction;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptPayment;
use App\Entity\User;
use App\EventSubscriber\BankOperationsWriteSubscriber;
use App\Repository\BankTransactionSplitRepository;
use App\Service\BankEncryptionService;
use App\Service\BankImportUndoService;
use App\Service\BankOperationsWrite;
use App\Service\Course\CourseQueue;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Symfony\Component\Routing\RouterInterface;

/**
 * Actions de la Banque envoyees pendant qu'un autre processus ecrit un ticket du meme compte: elles attendent, puis
 * travaillent sur l'etat laisse par lui.
 */
final class BankOperationsWriteLockTest extends WebTestCase
{
    /** Actions de la Banque qui n'ecrivent ni montant, ni sens, ni categorie, ni ventilation, ni archivage d'une operation. */
    private const WITHOUT_OPERATIONS = [
        'AlertController::save', 'AlertController::delete',
        'AnalyticsController::categoryFamily', 'AnalyticsController::applyFamilyProposals',
        'BudgetController::budgets', 'BudgetController::budgetEdit', 'BudgetController::budgetArchive', 'BudgetController::budgetsSuggested',
        'CategoryController::categories', 'CategoryController::categoryReference', 'CategoryController::categoryEdit', 'CategoryController::categoryArchive', 'CategoryController::rules', 'CategoryController::ruleArchive',
        'ForecastController::hypothesisAdd', 'ForecastController::hypothesisAction',
        'GoalController::goals', 'GoalController::goalEdit', 'GoalController::goalArchive',
        'HouseholdController::memberSave', 'HouseholdController::memberArchive',
        'ImportController::import',
        'NetWorthController::netWorth', 'NetWorthController::assetArchive',
        'SyncController::credential', 'SyncController::connect', 'SyncController::link', 'SyncController::disconnect', 'SyncController::fetch',
        'TransactionController::attachmentArchive',
    ];

    private KernelBrowser $client;
    private EntityManagerInterface $manager;
    private User $user;
    private BankAccount $account;
    private BankCategory $category;
    private BankTransaction $operation;
    private CourseReceiptPayment $payment;
    private string $folder;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->manager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->manager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->manager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        $this->user = (new User())->setUsername('prudence')->setPassword('test-password')->setEmail('prudence@example.test')->setEmailVerified(true);
        $this->account = (new BankAccount())->setUser($this->user)->setEncryptedName($this->secret('Compte courant'))->setType(BankAccount::TYPE_CURRENT);
        $this->category = (new BankCategory())->setUser($this->user)->setName('Alimentation')->setType(BankCategory::TYPE_EXPENSE);
        $this->operation = $this->expense(18);
        $receipt = (new CourseReceipt())->setUser($this->user)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setStatus(CourseReceipt::STATUS_CONFIRMED)->setPurchaseDate(new \DateTime('2026-11-07'))->setTotalAmount(18);
        $this->payment = (new CourseReceiptPayment())->setUser($this->user)->setAmount(18)->setAccount($this->account)->setBankTransaction($this->operation);
        $receipt->addPayment($this->payment);
        foreach ([$this->user, $this->account, $this->category, $this->operation, $receipt] as $entity) {
            $this->manager->persist($entity);
        }
        $this->manager->flush();
        $this->client->loginUser($this->user);
        $this->folder = sys_get_temp_dir() . '/bank-lock-' . bin2hex(random_bytes(6));
        (new Filesystem())->mkdir($this->folder);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->folder);
        parent::tearDown();
    }

    public function testAnEditWaitsForTheReceiptAndChecksTheAmountItLeft(): void
    {
        $url = '/bank/transactions/' . $this->operation->getPublicId() . '/edit';
        $form = $this->client->request('GET', $url)->filter('form[name="bank_transaction"]')->form();
        $form['bank_transaction[amount]'] = '20';
        $page = $this->whileHeld(['payment' => $this->payment->getId(), 'amount' => 25], fn () => $this->client->submit($form));
        self::assertResponseStatusCodeSame(422, 'La saisie refusée est réaffichée.');
        self::assertStringContainsString('ne peut pas passer de 25,00 € à 20,00 €', $page->filter('main')->text());
        self::assertSame(-25.0, $this->reload($this->operation)->getAmount());
    }

    public function testASplitWaitsForTheReceiptAndIsCheckedAgainstTheAmountItLeft(): void
    {
        $url = '/bank/transactions/' . $this->operation->getPublicId() . '/split';
        $token = $this->client->request('GET', $url)->filter('input[name="_token"]')->first()->attr('value');
        $line = fn (string $label, string $amount): array => ['label' => $label, 'category' => $this->category->getPublicId(), 'amount' => $amount];
        $page = $this->whileHeld(['payment' => $this->payment->getId(), 'amount' => 25], fn () => $this->client->request('POST', $url, ['_token' => $token, 'lines' => [$line('Pain', '10'), $line('Fromage', '8')]]));
        self::assertResponseIsSuccessful('La ventilation de 18 € est refusée: l\'opération en fait 25.');
        self::assertSame(['10', '8'], $page->filter('input[name^="lines["][name$="[amount]"]')->each(static fn ($input): string => (string) $input->attr('value')));
        self::assertSame([], static::getContainer()->get(BankTransactionSplitRepository::class)->findForTransaction($this->reload($this->operation)));
    }

    public function testTheUndoOfAnImportWaitsAndKeepsTheOperationThatPaysAReceiptSince(): void
    {
        $batch = (new BankImportBatch())->setUser($this->user)->setAccount($this->account)->setOriginalFilename('releve.csv')->setImportedCount(1);
        $imported = $this->expense(18)->setImportBatch($batch);
        $imported->setImportedStateHash(static::getContainer()->get(BankImportUndoService::class)->fingerprint($imported));
        $this->manager->persist($batch);
        $this->manager->persist($imported);
        $this->manager->flush();
        $this->token('bank_import_undo_' . $batch->getPublicId());
        $this->whileHeld(['payment' => $this->payment->getId(), 'attach' => $imported->getId()], fn () => $this->client->request('POST', '/bank/imports/' . $batch->getPublicId() . '/undo', ['_token' => 'jeton']));
        self::assertFalse($this->reload($imported)->isArchived());
    }

    /** Le verrou reste pris: rien n'est ecrit, la page garde les champs, et « Réessayer » les renvoie tels quels. */
    public function testATakenLockWritesNothingAndKeepsWhatWasTyped(): void
    {
        $url = '/bank/transactions/' . $this->operation->getPublicId() . '/edit';
        $form = $this->client->request('GET', $url)->filter('form[name="bank_transaction"]')->form();
        $form['bank_transaction[label]'] = 'Libellé saisi';
        $page = $this->whileHeld(['seconds' => 40], fn () => $this->client->submit($form));
        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString(BankOperationsWriteSubscriber::MESSAGE, $page->filter('[data-bank-busy]')->text());
        self::assertSame('Libellé saisi', $page->filter('input[name="bank_transaction[label]"]')->attr('value'));
        self::assertNotSame('Libellé saisi', $this->label());

        $this->client->submit($page->selectButton('Réessayer')->form());
        self::assertResponseRedirects();
        self::assertSame('Libellé saisi', $this->label());
    }

    /** La mise a jour quotidienne passe un compte dont le verrou reste pris, et le dit. */
    public function testTheDailyUpdateSaysWhichAccountItSkipped(): void
    {
        $command = new CommandTester((new Application(self::$kernel))->find('app:bank:generate'));
        $this->whileHeld(['seconds' => 40], static fn (): int => $command->execute([]));
        self::assertSame(0, $command->getStatusCode());
        self::assertStringContainsString('1 compte utilisateur non traité : une autre écriture de ses opérations était en cours.', $command->getDisplay());
        $command->execute([]);
        self::assertStringNotContainsString('non traité', $command->getDisplay());
    }

    /** Dans un meme processus, un service qui reprend le verrou deja tenu par l'action ne s'attend pas lui-meme. */
    public function testTheLockIsSharedWithinAProcessAndReleasedWithItsLastHandle(): void
    {
        $queue = static::getContainer()->get(CourseQueue::class);
        $outer = $queue->receiptsWriteLock($this->user);
        $inner = $queue->receiptsWriteLock($this->user);
        self::assertTrue($outer->acquire());
        self::assertTrue($inner->acquire());
        $inner->release();
        self::assertFalse($this->otherProcessGetsTheLock(), 'La prise extérieure tient encore.');
        $outer->release();
        self::assertTrue($this->otherProcessGetsTheLock());
    }

    /** Toute action de la Banque qui ecrit prend le verrou, ou figure dans la liste de celles qui n'ecrivent aucune operation. */
    public function testEveryBankWriteTakesTheLockOrIsListed(): void
    {
        $missing = [];
        $listed = [];
        foreach (static::getContainer()->get(RouterInterface::class)->getRouteCollection() as $name => $route) {
            $controller = (string) $route->getDefault('_controller');
            if (!str_starts_with($controller, 'App\\Controller\\Bank\\') || ($route->getMethods() !== [] && array_diff($route->getMethods(), ['GET', 'HEAD']) === [])) {
                continue;
            }
            [$class, $method] = explode('::', $controller);
            $short = substr((string) strrchr($class, '\\'), 1) . '::' . $method;
            $locked = (new \ReflectionMethod($class, $method))->getAttributes(BankOperationsWrite::class) !== [];
            if (in_array($short, self::WITHOUT_OPERATIONS, true)) {
                $listed[] = $short;
                self::assertFalse($locked, $short . ' est à la fois verrouillée et dans la liste.');
            } elseif (!$locked) {
                $missing[] = $name . ' (' . $short . ')';
            }
        }
        // Hors de la Banque, ces actions ecrivent aussi des operations, ou reunissent et retirent des articles de tickets.
        foreach ([[MonthlyPaiementController::class, 'installmentAdd'], [MonthlyPaiementController::class, 'installmentDelete'], [CourseProductController::class, 'productMerge'], [CourseProductController::class, 'productArchive'], [CourseProductController::class, 'productDelete'], [CourseProductController::class, 'productSuggestionDecide'], [CourseAiJournalController::class, 'decide'], [CourseShopController::class, 'replay'], [CourseConflictController::class, 'resolve']] as [$class, $method]) {
            if ((new \ReflectionMethod($class, $method))->getAttributes(BankOperationsWrite::class) === []) {
                $missing[] = $class . '::' . $method;
            }
        }
        self::assertSame([], $missing);
        self::assertSame([], array_values(array_diff(self::WITHOUT_OPERATIONS, $listed)), 'La liste ne nomme que des actions qui existent.');
    }

    /**
     * Fait une action pendant qu'un autre processus tient le verrou du compte (1,5 seconde par defaut).
     *
     * @template T
     *
     * @param array<string, int|float> $task
     * @param \Closure(): T            $action
     *
     * @return T
     */
    private function whileHeld(array $task, \Closure $action): mixed
    {
        $process = $this->holder($task + ['seconds' => 1.5]);
        try {
            $end = microtime(true) + 60;
            while (!is_file($this->folder . '/pris') && $process->isRunning() && microtime(true) < $end) {
                usleep(1000);
            }
            self::assertFileExists($this->folder . '/pris', $process->getOutput() . $process->getErrorOutput());
            $this->manager->clear();
            $result = $action();
            if (($task['seconds'] ?? 0) < 10) {
                $process->wait();
                self::assertTrue($process->isSuccessful(), $process->getOutput() . $process->getErrorOutput());
            }

            return $result;
        } finally {
            $process->stop(0);
            (new Filesystem())->remove($this->folder . '/pris');
        }
    }

    private function otherProcessGetsTheLock(): bool
    {
        $process = $this->holder(['seconds' => 0]);
        $process->wait();
        $taken = is_file($this->folder . '/pris');
        (new Filesystem())->remove($this->folder . '/pris');

        return $taken;
    }

    /** @param array<string, int|float> $task */
    private function holder(array $task): Process
    {
        $root = dirname(__DIR__, 2);
        $process = new Process([PHP_BINARY, $root . '/tests/Fixtures/hold_account_lock_process.php', $this->folder . '/pris'], $root, ['APP_ENV' => 'test'], json_encode(['user' => 'prudence'] + $task, JSON_THROW_ON_ERROR), 120);
        $process->start();

        return $process;
    }

    private function expense(float $amount): BankTransaction
    {
        return (new BankTransaction())->setUser($this->user)->setAccount($this->account)->setDate(new \DateTime('2026-11-07'))->setEncryptedLabel($this->secret('MARCHE'))->setSignedAmount($amount, BankTransaction::TYPE_EXPENSE);
    }

    private function label(): string
    {
        return (string) static::getContainer()->get(BankEncryptionService::class)->decrypt($this->reload($this->operation)->getEncryptedLabel());
    }

    private function token(string $id): void
    {
        $this->client->request('GET', '/bank');
        $session = $this->client->getRequest()->getSession();
        $session->set('_csrf/' . $id, 'jeton');
        $session->save();
    }

    private function reload(BankTransaction $operation): BankTransaction
    {
        $this->manager->clear();
        $found = $this->manager->find(BankTransaction::class, $operation->getId());
        self::assertNotNull($found);

        return $found;
    }

    private function secret(string $text): string
    {
        return (string) static::getContainer()->get(BankEncryptionService::class)->encrypt($text);
    }
}
