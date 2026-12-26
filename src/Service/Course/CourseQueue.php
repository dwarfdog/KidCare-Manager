<?php

namespace App\Service\Course;

use App\Entity\CourseReceipt;
use App\Entity\CourseShoppingList;
use App\Entity\User;
use App\Message\Course\AdvanceTidyBatch;
use App\Message\Course\FindDayPrices;
use App\Message\Course\PrepareReceiptView;
use App\Message\Course\ReadReceipt;
use App\Message\Course\ReadReceiptWithClaude;
use App\Message\Course\ResearchProducts;
use Doctrine\DBAL\Connection;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * La file des travaux de fond des Courses: lecture des tickets, recherche des produits, prix du jour,
 * preparation de l'image d'un ticket.
 *
 * Un travail est depose dans la file (Symfony Messenger, table messenger_messages), puis un ouvrier est
 * reveille s'il n'en tourne pas deja un: la commande app:courses:work, lancee a part, traite la file et
 * s'arrete quand elle est vide. Aucun processus permanent n'est donc necessaire sur le poste; sur un
 * serveur, la meme commande peut tourner en tache planifiee (docs/courses-module-setup.md).
 *
 * Quand l'ouvrier ne peut pas etre lance sur la machine (PHP en ligne de commande introuvable, tests),
 * rien n'est depose: l'appelant fait le travail lui-meme.
 */
final class CourseQueue
{
    /** Verrou tenu par l'ouvrier tant qu'il tourne. */
    private const WORKER_LOCK = 'course_queue_worker';
    private const TABLE = 'messenger_messages';
    private const QUEUE = 'default';
    private const FAILED = 'failed';

    /** @var array<string, LockInterface> verrous partages dans le processus, par nom */
    private array $shared = [];
    /** @var \ArrayObject<string, int> */
    private readonly \ArrayObject $sharedCounts;

    public function __construct(
        private readonly MessageBusInterface $bus,
        private readonly CourseBackgroundReader $background,
        private readonly LockFactory $lockFactory,
        private readonly Connection $connection,
    ) {
        $this->sharedCounts = new \ArrayObject();
    }

    /** Vrai quand la machine sait lancer un ouvrier. */
    public function available(): bool
    {
        return $this->background->canLaunch();
    }

    /** @return bool faux quand la lecture n'a pas pu etre confiee a la file: a l'appelant de lire */
    public function read(CourseReceipt $receipt): bool
    {
        if (!$this->available()) {
            return false;
        }
        $this->bus->dispatch(new ReadReceipt($receipt->getPublicId()));

        return $this->wake();
    }

    /**
     * Confie a l'ouvrier la relecture d'un long ticket par Claude.
     *
     * @return bool faux quand aucun ouvrier ne peut etre lance: a l'appelant de lire. Une demande deposee reste dans la
     *              file: l'appelant ne lit jamais en plus.
     */
    public function readWithClaude(CourseReceipt $receipt): bool
    {
        if (!$this->available()) {
            return false;
        }
        $this->bus->dispatch(new ReadReceiptWithClaude($receipt->getPublicId()));
        $this->wake();

        return true;
    }

    /** Vrai quand la relecture de ce ticket par Claude est dans la file, en cours ou en attente. */
    public function isReadingWithClaude(CourseReceipt $receipt): bool
    {
        try {
            return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ' . self::TABLE . ' WHERE queue_name = ? AND body LIKE ? AND body LIKE ?', [self::QUEUE, '%ReadReceiptWithClaude%', '%' . $receipt->getPublicId() . '%']) > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /** Retire de la file la lecture d'un ticket qui a arrete l'ouvrier net: elle l'arreterait de nouveau. */
    public function dropReading(string $receiptPublicId, bool $withClaude): void
    {
        try {
            $this->connection->executeStatement('DELETE FROM ' . self::TABLE . ' WHERE queue_name = ? AND body LIKE ? AND body LIKE ?', [self::QUEUE, $withClaude ? '%ReadReceiptWithClaude%' : '%ReadReceipt%', '%' . $receiptPublicId . '%']);
        } catch (\Throwable) {
            // Pas de file dans cette base: la lecture venait d'une page ou d'une commande.
        }
    }

    public function research(User $user, bool $auto): bool
    {
        if (!$this->available() || $user->getId() === null) {
            return false;
        }
        $this->bus->dispatch(new ResearchProducts((int) $user->getId(), $auto));

        return $this->wake();
    }

    /** @param list<string> $storePublicIds */
    public function dayPrices(CourseShoppingList $list, array $storePublicIds): bool
    {
        if (!$this->available()) {
            return false;
        }
        $this->bus->dispatch(new FindDayPrices($list->getPublicId(), array_values($storePublicIds)));

        return $this->wake();
    }

    /** Prepare a l'avance l'image d'un ticket pour la relecture. Sans ouvrier, l'ecran le fera a l'ouverture. */
    public function prepareView(CourseReceipt $receipt): void
    {
        if ($this->available()) {
            $this->bus->dispatch(new PrepareReceiptView($receipt->getPublicId()));
            $this->wake();
        }
    }

    /**
     * Demande de verifier si les rangements complets envoyes par lot sont termines. Sans ouvrier, la tache planifiee le
     * fera.
     */
    public function advanceTidy(): void
    {
        if ($this->available()) {
            $this->bus->dispatch(new AdvanceTidyBatch());
            $this->wake();
        }
    }

    /**
     * Reveille l'ouvrier.
     *
     * @return bool vrai quand un ouvrier tourne ou vient d'etre lance.
     */
    public function wake(): bool
    {
        return $this->workerRunning() || $this->background->launchCommand(['app:courses:work']);
    }

    public function workerRunning(): bool
    {
        $lock = $this->workerLock();
        if ($lock->acquire()) {
            $lock->release();

            return false;
        }

        return true;
    }

    public function workerLock(): LockInterface
    {
        return $this->lockFactory->createLock(self::lockName($this->connection, self::WORKER_LOCK));
    }

    /**
     * Nom d'un verrou, propre a la base de donnees: les comptes portent les memes numeros d'une base a l'autre, et deux
     * applications d'une meme machine (celle du poste, une copie de travail, des tests) partagent le dossier des
     * verrous.
     *
     * Sans cela, le compte 1 de l'une ferait refuser une demande au compte 1 de l'autre.
     */
    public static function lockName(Connection $connection, string $name): string
    {
        $params = $connection->getParams();
        $path = (string) ($params['path'] ?? '');
        $base = $path !== '' ? str_replace('\\', '/', realpath($path) ?: $path) : implode('|', [$params['host'] ?? '', $params['port'] ?? '', $params['dbname'] ?? '']);

        return $name . '_' . substr(hash('sha256', $base), 0, 16);
    }

    /** Verrou d'un ticket: il n'est lu que par un seul processus a la fois. */
    public function receiptLock(string $receiptPublicId): LockInterface
    {
        return $this->lockFactory->createLock(self::lockName($this->connection, 'course_receipt_' . $receiptPublicId), 900.0);
    }

    /**
     * Verrou des ecritures de tickets d'un compte (confirmation, correction, archivage, repartition dans la Banque) et
     * des operations de la Banque qui les paient: deux ecritures ne visent jamais la meme operation en meme temps.
     *
     * Il se prend apres celui du ticket. Dans un meme processus, plusieurs services peuvent le tenir a la fois: il est
     * rendu avec la derniere prise (CourseSharedLock).
     */
    public function receiptsWriteLock(User $user): LockInterface
    {
        $name = self::lockName($this->connection, 'course_receipts_write_' . (int) $user->getId());

        return new CourseSharedLock($this->shared[$name] ??= $this->lockFactory->createLock($name, 300.0), $this->sharedCounts, $name);
    }

    /**
     * Attend un verrou au plus ce nombre de secondes.
     *
     * @return bool faux s'il est reste pris.
     */
    public static function waitFor(LockInterface $lock, float $seconds): bool
    {
        $end = microtime(true) + $seconds;
        while (!$lock->acquire()) {
            if (microtime(true) >= $end) {
                return false;
            }
            usleep(50_000);
        }

        return true;
    }

    /** Verrou d'un travail payant (recherche d'un compte, prix du jour d'une liste). */
    public function taskLock(string $name): LockInterface
    {
        return $this->lockFactory->createLock(self::lockName($this->connection, 'course_task_' . $name), 3600.0);
    }

    /** Nombre de travaux dans la file, en cours et en attente de reprise compris. */
    public function pendingCount(): int
    {
        try {
            return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ' . self::TABLE . ' WHERE queue_name = ?', [self::QUEUE]);
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Ou en est la lecture de chaque ticket en attente.
     *
     * @param iterable<CourseReceipt> $receipts
     * @return array{worker: bool, waiting: int, states: array<string, string>} etat par identifiant public:
     *         « reading » (en cours), « retry » (un essai a echoue, reprise prevue), « waiting » (dans la file),
     *         « failed » (abandonne apres plusieurs essais), « idle » (pas dans la file: a lire a la demande)
     */
    public function receiptStates(iterable $receipts): array
    {
        $states = [];
        $now = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        foreach ($receipts as $receipt) {
            if ($receipt->getStatus() !== CourseReceipt::STATUS_PROCESSING) {
                continue;
            }
            $state = 'idle';
            try {
                // Le message ne porte que l'identifiant du ticket: il se retrouve tel quel dans le corps garde par la file.
                $rows = $this->connection->fetchAllAssociative('SELECT queue_name, delivered_at, available_at FROM ' . self::TABLE . ' WHERE body LIKE ? AND body LIKE ?', ['%ReadReceipt%', '%' . $receipt->getPublicId() . '%']);
            } catch (\Throwable) {
                $rows = [];
            }
            foreach ($rows as $row) {
                $one = match (true) {
                    $row['queue_name'] === self::FAILED => 'failed',
                    $row['delivered_at'] !== null => 'reading',
                    (string) $row['available_at'] > $now => 'retry',
                    default => 'waiting',
                };
                // Le plus avance l'emporte.
                $rank = ['idle' => 0, 'failed' => 1, 'waiting' => 2, 'retry' => 3, 'reading' => 4];
                $state = $rank[$one] > $rank[$state] ? $one : $state;
            }
            if ($state === 'idle') {
                $lock = $this->receiptLock($receipt->getPublicId());
                if ($lock->acquire()) {
                    $lock->release();
                } else {
                    // Lu en ce moment hors de la file (« Lire maintenant »).
                    $state = 'reading';
                }
            }
            $states[$receipt->getPublicId()] = $state;
        }

        return ['worker' => $states !== [] && $this->workerRunning(), 'waiting' => count(array_filter($states, static fn (string $state): bool => in_array($state, ['waiting', 'retry'], true))), 'states' => $states];
    }
}
