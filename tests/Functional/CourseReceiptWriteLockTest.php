<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\BankTransaction;
use App\Entity\CourseCategory;
use App\Entity\CourseProduct;
use App\Entity\CourseReceipt;
use App\Entity\CourseReceiptLine;
use App\Entity\CourseReceiptPayment;
use App\Entity\CourseStore;
use App\Entity\User;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseQueue;
use App\Service\Course\CourseReceiptReviewService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Ecritures d'un ticket faites en meme temps par plusieurs processus: une seule s'applique, l'autre lit l'etat laisse
 * par elle.
 */
final class CourseReceiptWriteLockTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $manager;
    private User $user;
    private BankAccount $account;
    private CourseStore $store;
    /** @var array<string, BankCategory> */
    private array $bank = [];
    /** @var array<string, CourseCategory> */
    private array $families = [];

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
        $this->store = (new CourseStore())->setUser($this->user)->setEncryptedName($this->secret('Marché Exemple'))->setChain('Exemple')->setCountry('FR');
        foreach ([$this->user, $this->account, $this->store] as $entity) {
            $this->manager->persist($entity);
        }
        foreach (['Alimentation', 'Maison', 'Loisirs'] as $name) {
            $this->bank[$name] = (new BankCategory())->setUser($this->user)->setName($name)->setType(BankCategory::TYPE_EXPENSE);
            $this->families[$name] = (new CourseCategory())->setUser($this->user)->setName('Famille ' . $name)->setParentCategory($this->bank[$name]);
            $this->manager->persist($this->bank[$name]);
            $this->manager->persist($this->families[$name]);
        }
        $this->manager->flush();
    }

    /** Un envoi double (deux onglets, deux appareils) ne confirme le ticket qu'une fois. */
    public function testTwoProcessesConfirmAReceiptOnce(): void
    {
        for ($trial = 1; $trial <= 3; ++$trial) {
            $receipt = $this->pending([['PAIN', 2.0, 'Alimentation', $this->article('PAIN ' . $trial, 'Alimentation')]]);
            $url = '/courses/receipts/' . $receipt->getPublicId();
            $before = $this->operations();
            $answers = $this->race([[$url . '/review', $this->body(2.0)], [$url . '/review', $this->body(2.0)]]);
            self::assertSame([302, 302], array_column($answers, 'status'));
            $receipt = $this->reload($receipt);
            self::assertSame([true, 1, 1, 1], [$receipt->isConfirmed(), $receipt->getLines()->count(), $receipt->getPayments()->count(), $this->operations() - $before], 'Essai ' . $trial);
            $this->refreshFixture();
        }
    }

    /** Deux corrections simultanees: une seule operation, les lignes d'une seule des deux. */
    public function testTwoProcessesCorrectAReceiptWithoutDoublingIt(): void
    {
        for ($trial = 1; $trial <= 3; ++$trial) {
            $receipt = $this->pending([['PAIN', 2.0, 'Alimentation', $this->article('PAIN ' . $trial, 'Alimentation')]]);
            $before = $this->operations();
            $url = '/courses/receipts/' . $receipt->getPublicId();
            $this->race([[$url . '/review', $this->body(2.0)]]);
            $answers = $this->race([[$url . '/edit', $this->body(3.0)], [$url . '/edit', $this->body(4.0)]]);
            self::assertSame([302, 302], array_column($answers, 'status'));
            $receipt = $this->reload($receipt);
            self::assertSame([1, 1, 1], [$receipt->getLines()->count(), $receipt->getPayments()->count(), $this->operations() - $before], 'Essai ' . $trial);
            self::assertSame($receipt->getTotalAmount(), $receipt->getPayments()->first()->getBankTransaction()?->getAbsoluteAmount());
            $this->refreshFixture();
        }
    }

    /** Deux tickets differents ne prennent pas chacun la totalite de la meme operation. */
    public function testTwoReceiptsNeverTakeTheSameOperationTwice(): void
    {
        for ($trial = 1; $trial <= 3; ++$trial) {
            $operation = (new BankTransaction())->setUser($this->user)->setAccount($this->account)->setDate(new \DateTime('2026-11-07'))->setEncryptedLabel($this->secret('MARCHE'))->setSignedAmount(2, BankTransaction::TYPE_EXPENSE);
            $this->manager->persist($operation);
            $bread = $this->article('PAIN ' . $trial, 'Alimentation');
            $tasks = [];
            foreach ([1, 2] as $rank) {
                $tasks[] = ['/courses/receipts/' . $this->pending([['PAIN', 2.0, 'Alimentation', $bread]])->getPublicId() . '/review', $this->body(2.0, $operation->getPublicId())];
            }
            $statuses = array_column($this->race($tasks), 'status');
            sort($statuses);
            self::assertSame([200, 302], $statuses, 'Le second envoi est refusé, sa saisie réaffichée.');
            self::assertCount(1, $this->manager->getRepository(CourseReceiptPayment::class)->findBy(['bankTransaction' => $operation->getId()]), 'Essai ' . $trial);
        }
    }

    /**
     * Un ticket pris ailleurs: la saisie est reaffichee, rien n'est ecrit; les autres actions renvoient a la page du
     * ticket.
     */
    public function testATakenReceiptIsNotWrittenAndTheFormIsKept(): void
    {
        $receipt = $this->pending([['PAIN', 2.0, 'Alimentation', $this->article('PAIN', 'Alimentation')]]);
        $url = '/courses/receipts/' . $receipt->getPublicId();
        $this->client->loginUser($this->user);
        $token = $this->client->request('GET', $url . '/review')->filter('form[data-controller~="course-receipt-review"] input[name="_token"]')->attr('value');
        $lock = static::getContainer()->get(CourseQueue::class)->receiptLock($receipt->getPublicId());
        self::assertTrue($lock->acquire());
        $page = $this->client->request('POST', $url . '/review', ['_token' => $token, 'purchaseDate' => '2026-11-05'] + $this->body(2.0));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Ce ticket est en cours de lecture ou d\'enregistrement ailleurs', $page->filter('main')->text());
        self::assertSame('2026-11-05', $page->filter('#review-purchase-date')->attr('value'));
        $this->client->request('POST', $url . '/archive', ['_token' => 'jeton']);
        self::assertResponseRedirects($url);

        $command = new CommandTester((new Application(self::$kernel))->find('app:courses:confirm-sure'));
        self::assertSame(1, $command->execute(['--archive' => [$receipt->getPublicId()]]));
        $lock->release();
        $receipt = $this->reload($receipt);
        self::assertSame([true, false], [$receipt->isPendingReview(), $receipt->isArchived()]);
        self::assertSame(0, $this->operations());
    }

    /** Une date qui n'existe pas, trop ancienne ou a venir est refusee, et la saisie reste dans la page. */
    public function testAnImpossiblePurchaseDateIsRefused(): void
    {
        $receipt = $this->pending([['PAIN', 2.0, 'Alimentation', $this->article('PAIN', 'Alimentation')]]);
        $url = '/courses/receipts/' . $receipt->getPublicId() . '/review';
        $this->client->loginUser($this->user);
        foreach (['0026-11-07', '2026-02-31', '2126-01-01', ''] as $date) {
            $token = $this->client->request('GET', $url)->filter('form[data-controller~="course-receipt-review"] input[name="_token"]')->attr('value');
            $page = $this->client->request('POST', $url, ['_token' => $token, 'purchaseDate' => $date] + $this->body(2.0));
            self::assertResponseIsSuccessful($date);
            self::assertStringContainsString($date === '' ? 'Indiquez la date d\'achat du ticket.' : 'La date d\'achat du ticket n\'est pas valable', $page->filter('main')->text());
            self::assertTrue($this->reload($receipt)->isPendingReview(), $date);
        }
    }

    /**
     * Envoie des formulaires depuis autant de processus, au meme instant.
     *
     * @param list<array{0: string, 1: array<string, mixed>}> $tasks
     *
     * @return list<array{status: int, location: ?string}>
     */
    private function race(array $tasks): array
    {
        $folder = sys_get_temp_dir() . '/course-receipt-' . bin2hex(random_bytes(6));
        (new Filesystem())->mkdir($folder);
        $root = dirname(__DIR__, 2);
        // Le cache de Symfony est ecrit par cette premiere page, et non par deux processus a la fois.
        $this->client->loginUser($this->user);
        $this->client->request('GET', $tasks[0][0]);
        self::assertResponseIsSuccessful();
        $this->refreshFixture();
        $processes = [];
        try {
            foreach ($tasks as $rank => [$url, $body]) {
                $process = new Process([PHP_BINARY, $root . '/tests/Fixtures/post_receipt_process.php', $folder, (string) $rank, (string) count($tasks)], $root, ['APP_ENV' => 'test'], json_encode(['user' => 'prudence', 'url' => $url, 'body' => $body], JSON_THROW_ON_ERROR), 120);
                $process->start();
                $processes[] = $process;
            }

            return array_map(static function (Process $process): array {
                $process->wait();
                self::assertTrue($process->isSuccessful(), $process->getOutput() . $process->getErrorOutput());

                return json_decode((string) strrchr(trim($process->getOutput()), '{'), true, 8, JSON_THROW_ON_ERROR);
            }, $processes);
        } finally {
            foreach ($processes as $process) {
                $process->stop();
            }
            (new Filesystem())->remove($folder);
        }
    }

    /** @return array<string, mixed> */
    private function body(float $total, string $operation = CourseReceiptReviewService::OPERATION_NEW): array
    {
        return [
            'store' => $this->store->getPublicId(), 'newStoreName' => '', 'purchaseDate' => '2026-11-07', 'totalToPay' => (string) $total,
            'lines' => [['rawLabel' => 'PAIN', 'kind' => 'product', 'product' => '', 'newProductName' => 'PAIN', 'category' => $this->families['Alimentation']->getPublicId(), 'quantity' => '1', 'unit' => 'piece', 'unitPrice' => '', 'lineTotal' => (string) $total, 'discount' => '']],
            'payments' => [['kind' => 'card', 'amount' => (string) $total, 'account' => $this->account->getPublicId(), 'operation' => $operation]],
        ];
    }

    private function operations(): int
    {
        return $this->manager->getRepository(BankTransaction::class)->count(['archivedAt' => null]);
    }

    /** Reprend les objets de setUp() apres un vidage du gestionnaire d'entites. */
    private function refreshFixture(): void
    {
        $again = fn (object $entity): object => $this->manager->find($entity::class, $entity->getId());
        $this->user = $again($this->user);
        $this->account = $again($this->account);
        $this->store = $again($this->store);
        $this->bank = array_map($again, $this->bank);
        $this->families = array_map($again, $this->families);
    }

    private function secret(string $text): string
    {
        return (string) static::getContainer()->get(BankEncryptionService::class)->encrypt($text);
    }

    private function article(string $name, string $family): CourseProduct
    {
        $product = (new CourseProduct())->setUser($this->user)->setEncryptedName($this->secret($name))->setCategory($this->families[$family])->setDefaultUnit(CourseProduct::UNIT_PIECE);
        $this->manager->persist($product);
        $this->manager->flush();

        return $product;
    }

    /** @param list<array{0: string, 1: float, 2: string, 3: ?CourseProduct}> $lines */
    private function pending(array $lines): CourseReceipt
    {
        $total = array_sum(array_column($lines, 1));
        $receipt = (new CourseReceipt())->setUser($this->user)->setStore($this->store)->setSourceFormat(CourseReceipt::SOURCE_MANUAL)->setStatus(CourseReceipt::STATUS_PENDING_REVIEW)
            ->setPurchaseDate(new \DateTime('2026-11-07'))->setTotalAmount($total)->setDetectedTotal($total);
        foreach ($lines as [$label, $price, $family, $product]) {
            $receipt->addLine((new CourseReceiptLine())->setUser($this->user)->setEncryptedRawLabel($this->secret($label))->setProduct($product)->setCategory($this->families[$family])
                ->setQuantity(1)->setUnit(CourseProduct::UNIT_PIECE)->setUnitPrice($price)->setLineTotal($price)->setConfidence(CourseReceiptLine::CONFIDENCE_HIGH));
        }
        $this->manager->persist($receipt);
        $this->manager->flush();

        return $receipt;
    }

    /**
     * @template T of object
     *
     * @param T $entity
     *
     * @return T
     */
    private function reload(object $entity): object
    {
        $this->manager->clear();
        $found = $this->manager->getRepository($entity::class)->find($entity->getId());
        self::assertNotNull($found);

        return $found;
    }
}
