<?php

namespace App\Tests\Functional;

use App\Entity\CourseReceipt;
use App\Entity\User;
use App\EventSubscriber\CourseQueueSubscriber;
use App\Message\Course\ReadReceipt;
use App\MessageHandler\Course\ReadReceiptHandler;
use App\Service\Course\CourseQueue;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * File de lecture des tickets: etat de chaque ticket lu dans la table de la file, ticket jamais lu deux
 * fois en meme temps, lecture abandonnee apres ses essais marquee « echec », et repli quand aucun ouvrier
 * ne peut etre lance (cas des tests). Tout est invente.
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

    private function fresh(string $publicId): CourseReceipt
    {
        $this->entityManager->clear();
        $receipt = $this->entityManager->getRepository(CourseReceipt::class)->findOneBy(['publicId' => $publicId]);
        self::assertInstanceOf(CourseReceipt::class, $receipt);

        return $receipt;
    }

    private function queued(CourseReceipt $receipt, string $queue, string $availableAt, ?string $deliveredAt): void
    {
        $this->entityManager->getConnection()->insert('messenger_messages', [
            'body' => 'O:36:"Symfony\\Component\\Messenger\\Envelope" App\\Message\\Course\\ReadReceipt "' . $receipt->getPublicId() . '"',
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
