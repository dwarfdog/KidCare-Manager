<?php

namespace App\Tests\Functional;

use App\Entity\CourseReceipt;
use App\Entity\User;
use App\EventSubscriber\CourseQueueSubscriber;
use App\Message\Course\ReadReceipt;
use App\Message\Course\ReadReceiptWithClaude;
use App\MessageHandler\Course\ReadReceiptHandler;
use App\MessageHandler\Course\ReadReceiptWithClaudeHandler;
use App\Repository\CourseSettingsRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\Ai\CourseAiException;
use App\Service\Course\CourseBackgroundReader;
use App\Service\Course\CourseQueue;
use App\Tests\Support\FakeReceiptAiClient;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * File de lecture des tickets: etat de chaque ticket lu dans la table de la file, ticket jamais lu deux fois en meme
 * temps, lecture abandonnee apres ses essais marquee « echec », et repli quand aucun ouvrier ne peut etre lance (cas
 * des tests).
 *
 * Tout est invente.
 */
final class CourseQueueTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement('DROP TABLE IF EXISTS messenger_messages');
        $connection->executeStatement('CREATE TABLE messenger_messages (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, body CLOB NOT NULL, headers CLOB NOT NULL, queue_name VARCHAR(190) NOT NULL, created_at DATETIME NOT NULL, available_at DATETIME NOT NULL, delivered_at DATETIME DEFAULT NULL)');
    }

    protected function tearDown(): void
    {
        $this->entityManager->getConnection()->executeStatement('DROP TABLE IF EXISTS messenger_messages');
        parent::tearDown();
    }

    public function testTheTicketsScreenTellsWhereEachReadingStands(): void
    {
        $user = $this->user('file');
        $waiting = $this->processing($user);
        $retry = $this->processing($user);
        $reading = $this->processing($user);
        $failed = $this->processing($user);
        $idle = $this->processing($user);
        $read = $this->processing($user)->setStatus(CourseReceipt::STATUS_PENDING_REVIEW);
        $this->entityManager->flush();

        $past = gmdate('Y-m-d H:i:s', time() - 60);
        $future = gmdate('Y-m-d H:i:s', time() + 600);
        $this->queued($waiting, 'default', $past, null);
        $this->queued($retry, 'default', $future, null);
        $this->queued($reading, 'default', $past, $past);
        $this->queued($failed, 'failed', $past, null);
        // Un ticket deja lu dont le travail traine dans la file n'est pas compte.
        $this->queued($read, 'default', $past, null);

        $queue = static::getContainer()->get(CourseQueue::class);
        self::assertSame(4, $queue->pendingCount());
        $states = $queue->receiptStates([$waiting, $retry, $reading, $failed, $idle, $read]);
        self::assertSame([
            $waiting->getPublicId() => 'waiting',
            $retry->getPublicId() => 'retry',
            $reading->getPublicId() => 'reading',
            $failed->getPublicId() => 'failed',
            $idle->getPublicId() => 'idle',
        ], $states['states']);
        self::assertSame(2, $states['waiting']);
        self::assertFalse($states['worker']);

        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/courses/receipts');
        self::assertResponseIsSuccessful();
        foreach (['waiting', 'retry', 'reading', 'failed', 'idle'] as $state) {
            self::assertCount(1, $crawler->filter('[data-reading-state="' . $state . '"]'), $state);
        }
        $line = preg_replace('/\s+/u', ' ', $crawler->filter('#file-de-lecture')->text());
        self::assertStringContainsString('5 tickets à lire, dont 2 en attente', $line);
        // Aucun ouvrier ne peut etre lance pendant les tests: l'ecran le dit et renvoie vers « Lire maintenant ».
        self::assertStringContainsString('Lire maintenant', $line);
    }

    /** Deux applications sur la meme machine (deux bases) ne se genent pas: le verrou d'un ticket porte la base. */
    public function testTheLockOfAReceiptBelongsToOneDatabase(): void
    {
        $id = $this->processing($this->user('deux-bases'))->getPublicId();
        // Le verrou tel qu'une copie de la base, sur cette machine, le tiendrait pour le meme ticket.
        $foreign = static::getContainer()->get(\Symfony\Component\Lock\LockFactory::class)->createLock('course_receipt_' . $id);
        self::assertTrue($foreign->acquire());
        $queue = static::getContainer()->get(CourseQueue::class);
        $lock = $queue->receiptLock($id);
        try {
            self::assertTrue($lock->acquire());
            self::assertFalse($queue->receiptLock($id)->acquire());
        } finally {
            $lock->release();
            $foreign->release();
        }
    }

    public function testATicketIsNeverReadTwiceAtOnceAndAnAbandonedReadingIsMarkedFailed(): void
    {
        $user = $this->user('verrou');
        $receipt = $this->processing($user);
        $done = $this->processing($user)->setStatus(CourseReceipt::STATUS_PENDING_REVIEW);
        $this->entityManager->flush();
        $id = $receipt->getPublicId();
        $queue = static::getContainer()->get(CourseQueue::class);
        $handler = static::getContainer()->get(ReadReceiptHandler::class);

        // Sans ouvrier a lancer, rien n'est depose dans la file: l'appelant lit lui-meme.
        self::assertFalse($queue->available());
        self::assertFalse($queue->read($receipt));
        $transport = static::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        self::assertSame([], $transport->getSent());

        // Le ticket est en cours de lecture ailleurs: la file le laisse, et l'ecran le dit « en cours ».
        $lock = $queue->receiptLock($id);
        self::assertTrue($lock->acquire());
        try {
            $handler(new ReadReceipt($id));
            self::assertSame(CourseReceipt::STATUS_PROCESSING, $this->fresh($id)->getStatus());
            self::assertSame('reading', $queue->receiptStates([$this->fresh($id)])['states'][$id]);
        } finally {
            $lock->release();
        }
        self::assertSame('idle', $queue->receiptStates([$this->fresh($id)])['states'][$id]);

        // Un ticket deja lu, ou inconnu, n'est pas touche.
        $handler(new ReadReceipt($done->getPublicId()));
        $handler(new ReadReceipt('INCONNU'));
        self::assertSame(CourseReceipt::STATUS_PENDING_REVIEW, $this->fresh($done->getPublicId())->getStatus());

        // Un essai qui echoue et sera repris ne change rien; le dernier marque le ticket.
        $subscriber = static::getContainer()->get(CourseQueueSubscriber::class);
        $retried = new WorkerMessageFailedEvent(new Envelope(new ReadReceipt($id)), 'async', new \RuntimeException('panne'));
        $retried->setForRetry();
        $subscriber->onFailed($retried);
        self::assertSame(CourseReceipt::STATUS_PROCESSING, $this->fresh($id)->getStatus());

        $subscriber->onFailed(new WorkerMessageFailedEvent(new Envelope(new ReadReceipt($id)), 'async', new \RuntimeException('panne')));
        $after = $this->fresh($id);
        self::assertSame(CourseReceipt::STATUS_FAILED, $after->getStatus());
        self::assertNotSame([], $after->getProcessingErrors());
        self::assertSame(CourseReceipt::STATUS_PENDING_REVIEW, $this->fresh($done->getPublicId())->getStatus());
    }

    /**
     * Relecture d'un long ticket demandee depuis l'ecran: confiee a la file, jamais deux fois, puis lue en plusieurs
     * demandes; un echec laisse les lignes et une remarque.
     */
    public function testALongReceiptIsReadAgainByClaudeInTheBackground(): void
    {
        // Une machine qui sait lancer un ouvrier; il tourne deja: rien n'est lance pendant le test.
        $container = static::getContainer();
        $container->set(CourseBackgroundReader::class, new CourseBackgroundReader($container->getParameter('kernel.project_dir'), 'dev', $container->getParameter('kernel.logs_dir')));
        $this->client->disableReboot();
        $worker = $container->get(CourseQueue::class)->workerLock();
        self::assertTrue($worker->acquire());
        FakeReceiptAiClient::$response = [];
        FakeReceiptAiClient::$calls = [];
        FakeReceiptAiClient::$reply = static function (string $instruction): array {
            preg_match_all('/^(ARTICLE \d+) (\d),00$/m', $instruction, $found);
            $last = str_contains($instruction, 'TOTAL A PAYER');

            return ['store_name' => null, 'chain' => null, 'country' => null, 'purchase_date' => '2026-08-01', 'total_to_pay' => $last ? 300 : null, 'payments' => [], 'notes' => '',
                'lines' => array_map(static fn (string $label, string $price): array => ['label' => $label, 'kind' => 'product', 'quantity' => 1, 'unit' => 'piece', 'unit_price' => (int) $price, 'line_total' => (int) $price, 'discount' => 0, 'barcode' => null], $found[1], $found[2])];
        };
        try {
            $user = $this->user('long');
            $container->get(CourseSettingsRepository::class)->forUser($user)->setAiPlanChosen(15)->setAiPlanPaid(15);
            $text = implode("\n", [...array_map(static fn (int $rank): string => sprintf('ARTICLE %03d %s', $rank, $rank % 2 === 0 ? '1,00' : '3,00'), range(1, 150)), 'TOTAL A PAYER 300,00 EUR']);
            $receipt = $this->processing($user)->setStatus(CourseReceipt::STATUS_PENDING_REVIEW)->setEncryptedOcrRawText($container->get(BankEncryptionService::class)->encrypt($text));
            $this->entityManager->flush();
            $id = $receipt->getPublicId();
            $url = '/courses/receipts/' . $id;
            $this->client->loginUser($user);
            $form = $this->client->request('GET', $url . '/review')->filter('form[action="' . $url . '/ai-read"]');
            self::assertStringContainsString('Claude le lit en 2 demandes', (string) $form->attr('data-confirm-text-value'));
            $token = ['_token' => (string) $form->filter('input[name="_token"]')->attr('value')];
            $transport = $container->get('messenger.transport.async');
            self::assertInstanceOf(InMemoryTransport::class, $transport);

            $this->client->request('POST', $url . '/ai-read', $token);
            self::assertResponseRedirects($url . '/review');
            $asked = array_values(array_filter(array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $transport->getSent()), static fn (object $message): bool => $message instanceof ReadReceiptWithClaude));
            self::assertCount(1, $asked);
            self::assertSame([$id, []], [$asked[0]->receiptPublicId, FakeReceiptAiClient::$calls]);

            // Dans la file: l'ecran le dit, sans bouton, et une seconde demande ne depose rien.
            $this->queued($receipt, 'default', '2026-08-01 10:00:00', null, 'ReadReceiptWithClaude');
            $page = $this->client->request('GET', $url . '/review');
            self::assertStringContainsString('Claude lit ce ticket en arrière-plan, en 2 demandes.', $page->filter('[data-claude-reading]')->text());
            self::assertCount(0, $page->filter('form[action="' . $url . '/ai-read"]'));
            $sent = count($transport->getSent());
            $this->client->request('POST', $url . '/ai-read', $token);
            self::assertCount($sent, $transport->getSent());

            $container->get(ReadReceiptWithClaudeHandler::class)($asked[0]);
            $after = $this->fresh($id);
            self::assertSame([2, 150, 300.0, []], [count(FakeReceiptAiClient::$calls), $after->getLines()->count(), $after->getTotalAmount(), $after->getReadingNotes()]);

            // Un echec: les lignes restent, une seule remarque, et rien ne remonte a la file (elle rejouerait la demande).
            FakeReceiptAiClient::$failure = new CourseAiException('Service injoignable.');
            $container->get(ReadReceiptWithClaudeHandler::class)($asked[0]);
            $container->get(ReadReceiptWithClaudeHandler::class)($asked[0]);
            $after = $this->fresh($id);
            self::assertSame([150, ['La relecture par Claude demandée pour ce ticket n\'a pas abouti (Service injoignable) : les lignes affichées n\'ont pas changé.']], [$after->getLines()->count(), $after->getReadingNotes()]);
            $container->get(CourseQueueSubscriber::class)->onFailed(new WorkerMessageFailedEvent(new Envelope($asked[0]), 'async', new \RuntimeException('panne')));
            $after = $this->fresh($id);
            self::assertSame([CourseReceipt::STATUS_PENDING_REVIEW, ['La relecture par Claude demandée pour ce ticket n\'a pas abouti (erreur inattendue) : les lignes affichées n\'ont pas changé.']], [$after->getStatus(), $after->getReadingNotes()]);
        } finally {
            $worker->release();
            FakeReceiptAiClient::$response = FakeReceiptAiClient::$reply = FakeReceiptAiClient::$failure = null;
            FakeReceiptAiClient::$calls = [];
        }
    }

    private function fresh(string $publicId): CourseReceipt
    {
        $this->entityManager->clear();
        $receipt = $this->entityManager->getRepository(CourseReceipt::class)->findOneBy(['publicId' => $publicId]);
        self::assertInstanceOf(CourseReceipt::class, $receipt);

        return $receipt;
    }

    private function queued(CourseReceipt $receipt, string $queue, string $availableAt, ?string $deliveredAt, string $message = 'ReadReceipt'): void
    {
        $this->entityManager->getConnection()->insert('messenger_messages', [
            'body' => 'O:36:"Symfony\\Component\\Messenger\\Envelope" App\\Message\\Course\\' . $message . ' "' . $receipt->getPublicId() . '"',
            'headers' => '[]',
            'queue_name' => $queue,
            'created_at' => $availableAt,
            'available_at' => $availableAt,
            'delivered_at' => $deliveredAt,
        ]);
    }

    private function processing(User $user): CourseReceipt
    {
        $receipt = (new CourseReceipt())
            ->setUser($user)
            ->setSourceFormat(CourseReceipt::SOURCE_PHOTO)
            ->setStatus(CourseReceipt::STATUS_PROCESSING)
            ->setPurchaseDate(new \DateTime('2026-08-01'))
            ->setTotalAmount(0);
        $this->entityManager->persist($receipt);

        return $receipt;
    }

    private function user(string $username): User
    {
        $user = (new User())->setUsername($username)->setPassword('test-password')->setEmail($username . '@example.test')->setEmailVerified(true);
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }
}
