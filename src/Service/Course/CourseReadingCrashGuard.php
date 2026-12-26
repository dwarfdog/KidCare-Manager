<?php

namespace App\Service\Course;

use App\Entity\CourseReceipt;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Rend son etat a un ticket dont la lecture arrete PHP net (memoire epuisee, duree depassee).
 *
 * Aucune exception n'est alors lancee: ni la lecture ni l'ouvrier ne peuvent ecrire l'echec, le ticket resterait
 * « Lecture en cours » et la file relancerait la meme lecture sans fin. L'ecriture se fait a l'arret de PHP, par une
 * requete directe.
 */
final class CourseReadingCrashGuard
{
    private const STOPPED = 'La lecture de ce ticket a arrêté le serveur net (mémoire ou durée permise dépassée). Le fichier est gardé. Vous pouvez saisir les lignes à la main, ou renvoyer une photo plus petite.';
    private const MEMORY = 64 * 1024 * 1024;

    /** @var array{id: string, claude: bool}|null lecture en cours */
    private ?array $watched = null;
    private bool $registered = false;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Connection $connection,
        private readonly CourseQueue $queue,
    ) {
    }

    /** @param bool $claude vrai pour une relecture par Claude: le ticket garde ses lignes, une remarque dit l'arret */
    public function watch(CourseReceipt $receipt, bool $claude = false): void
    {
        $this->watched = ['id' => $receipt->getPublicId(), 'claude' => $claude];
        if (!$this->registered) {
            $this->registered = true;
            register_shutdown_function($this->onShutdown(...));
        }
    }

    /** A appeler dans un « finally »: une exception rend la main, un arret net non. */
    public function done(): void
    {
        $this->watched = null;
    }

    private function onShutdown(): void
    {
        if ($this->watched === null) {
            return;
        }
        ['id' => $publicId, 'claude' => $claude] = $this->watched;
        $this->watched = null;
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($limit > 0) {
            @ini_set('memory_limit', (string) (max($limit, memory_get_usage(true)) + self::MEMORY));
        }
        @set_time_limit(30);
        try {
            while ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            $this->record($publicId, $claude);
        } catch (\Throwable) {
            // Base indisponible: le ticket reste en attente de lecture.
        }
    }

    /** Ecrit l'arret sur le ticket, et retire de la file la demande qui le relancerait. */
    public function record(string $publicId, bool $claude): void
    {
        $metadata = $this->entityManager->getClassMetadata(CourseReceipt::class);
        $column = $metadata->getColumnName(...);
        $platform = $this->connection->getDatabasePlatform();
        $id = [$column('publicId') => $publicId];
        if (!$claude) {
            $this->connection->update($metadata->getTableName(), [
                $column('status') => CourseReceipt::STATUS_FAILED,
                $column('processingErrors') => Type::getType((string) $metadata->getTypeOfField('processingErrors'))->convertToDatabaseValue([self::STOPPED], $platform),
            ], $id + [$column('status') => CourseReceipt::STATUS_PROCESSING]);
        } else {
            $type = Type::getType((string) $metadata->getTypeOfField('readingNotes'));
            $receipt = (new CourseReceipt())->setReadingNotes((array) $type->convertToPHPValue($this->connection->fetchOne(sprintf('SELECT %s FROM %s WHERE %s = ?', $column('readingNotes'), $metadata->getTableName(), $column('publicId')), [$publicId]) ?: null, $platform));
            CourseReceiptImportService::noteFailedReading($receipt, 'le serveur s\'est arrêté net, mémoire ou durée permise dépassée');
            $this->connection->update($metadata->getTableName(), [$column('readingNotes') => $type->convertToDatabaseValue($receipt->getReadingNotes(), $platform)], $id);
        }
        $this->queue->dropReading($publicId, $claude);
    }
}
