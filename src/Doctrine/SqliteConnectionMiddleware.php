<?php

namespace App\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Reglages SQLite poses a chaque connexion.
 *
 * - Delai d'attente quand la base est occupee par une ecriture: 60 s, la valeur que PHP (PDO) applique deja par
 *   defaut, ecrite ici pour ne pas en dependre.
 * - Mode WAL, seulement si DATABASE_SQLITE_WAL=1 (serveur, par exemple le Raspberry Pi): les lectures ne sont pas bloquees par une ecriture. Le
 *   reglage est garde dans le fichier de la base; le reposer a chaque connexion remet aussi en WAL une sauvegarde
 *   restauree. Sans la variable (poste de developpement), la base garde son mode actuel et une copie du seul fichier data.db reste sure.
 */
#[AsMiddleware]
final class SqliteConnectionMiddleware implements Middleware
{
    public const BUSY_TIMEOUT_MS = 60000;

    public function __construct(
        #[Autowire(param: 'app.database_sqlite_wal')]
        private readonly bool $wal,
    ) {
    }

    public function wrap(Driver $driver): Driver
    {
        return new SqliteConnectionDriver($driver, $this->wal);
    }
}
