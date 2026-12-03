<?php

namespace App\Service\Course;

use App\Entity\CourseReceipt;
use App\Entity\CourseShoppingList;
use App\Entity\User;
use App\Message\Course\FindDayPrices;
use App\Message\Course\PrepareReceiptView;
use App\Message\Course\ReadReceipt;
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
 * rien n'est depose: l'appelant fait le travail lui-meme, comme avant.
 */
final class CourseQueue
{
    /** Verrou tenu par l'ouvrier tant qu'il tourne. */
    public const WORKER_LOCK = 'course_queue_worker';
    private const TABLE = 'messenger_messages';
    private const QUEUE = 'default';
    private const FAILED = 'failed';

    public function __construct(
        private readonly MessageBusInterface $bus,
        private readonly CourseBackgroundReader $background,
        private readonly LockFactory $lockFactory,
        private readonly Connection $connection,
    ) {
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

    /** Reveille l'ouvrier. @return bool vrai quand un ouvrier tourne ou vient d'etre lance */
    public function wake(): bool
    {
        return $this->workerRunning() || $this->background->launchCommand(['app:courses:work']);
    }

    public function workerRunning(): bool
    {
        $lock = $this->lockFactory->createLock(self::WORKER_LOCK);
        if ($lock->acquire()) {
            $lock->release();

            return false;
        }

        return true;
    }

    /** Verrou d'un ticket: il n'est lu que par un seul processus a la fois. */
    public function receiptLock(string $receiptPublicId): LockInterface
    {
        return $this->lockFactory->createLock('course_receipt_' . $receiptPublicId, 900.0);
    }

    /** Verrou d'un travail payant (recherche d'un compte, prix du jour d'une liste). */
    public function taskLock(string $name): LockInterface
    {
        return $this->lockFactory->createLock('course_task_' . $name, 3600.0);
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
