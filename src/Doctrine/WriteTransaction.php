<?php

namespace App\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;

/**
 * Transaction qui prend tout de suite la place unique d'ecriture de SQLite: ce qui y est lu ne change plus avant d'etre
 * ecrit.
 *
 * Une transaction ordinaire ne la prend qu'a sa premiere ecriture. Deux requetes lisent alors la meme quantite, et la
 * seconde a ecrire efface la premiere, ou echoue aussitot (« database is locked »), sans attendre.
 */
final class WriteTransaction
{
    /** Attente la plus longue: la reponse part avant que l'appareil cesse de l'attendre (20 s, assets/alpine/shop/server.js). */
    public const WAIT_MS = 15000;

    /**
     * A terminer par commit() ou rollBack(), comme beginTransaction(). Ce qui a ete charge avant est a relire.
     *
     * @throws LockWaitTimeoutException une autre ecriture dure plus longtemps que l'attente; aucune transaction n'est ouverte
     */
    public static function begin(Connection $connection): void
    {
        $connection->executeStatement('PRAGMA busy_timeout = ' . self::WAIT_MS);
        try {
            $connection->beginTransaction();
            try {
                // Une ecriture, meme sans ligne concernee, prend la place.
                $connection->executeStatement('UPDATE course_shopping_list SET version = version WHERE 1 = 0');
            } catch (\Throwable $error) {
                $connection->rollBack();

                throw $error;
            }
        } finally {
            $connection->executeStatement('PRAGMA busy_timeout = ' . SqliteConnectionMiddleware::BUSY_TIMEOUT_MS);
        }
    }
}
