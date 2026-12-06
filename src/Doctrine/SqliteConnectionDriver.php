<?php

namespace App\Doctrine;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;

/** Voir SqliteConnectionMiddleware. Sans effet sur une autre base que SQLite. */
final class SqliteConnectionDriver extends AbstractDriverMiddleware
{
    public function __construct(Driver $driver, private readonly bool $wal)
    {
        parent::__construct($driver);
    }

    public function connect(array $params): Driver\Connection
    {
        $connection = parent::connect($params);
        if (!str_contains((string) ($params['driver'] ?? ''), 'sqlite')) {
            return $connection;
        }

        $connection->exec('PRAGMA busy_timeout = ' . SqliteConnectionMiddleware::BUSY_TIMEOUT_MS);
        $inMemory = (bool) ($params['memory'] ?? false) || in_array($params['path'] ?? null, [null, '', ':memory:'], true);
        if ($this->wal && !$inMemory) {
            $connection->exec('PRAGMA journal_mode = WAL');
        }

        return $connection;
    }
}
