<?php

namespace App\Tests\Functional;

use App\Doctrine\SqliteConnectionMiddleware;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** Reglages SQLite de chaque connexion: delai d'attente de 60 s partout, WAL seulement si on le demande. */
final class SqliteConnectionMiddlewareTest extends KernelTestCase
{
    private ?string $file = null;

    protected function tearDown(): void
    {
        foreach (['', '-wal', '-shm'] as $suffix) {
            if ($this->file !== null && is_file($this->file . $suffix)) {
                unlink($this->file . $suffix);
            }
        }
        parent::tearDown();
    }

    public function testTheApplicationConnectionWaitsSixtySecondsWithoutWal(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);

        $middlewares = array_map(static fn (object $middleware): string => $middleware::class, $connection->getConfiguration()->getMiddlewares());
        self::assertContains(SqliteConnectionMiddleware::class, $middlewares, 'Le reglage est pose sur la connexion de l\'application.');
        self::assertSame(60000, (int) $connection->fetchOne('PRAGMA busy_timeout'));
        self::assertNotSame('wal', strtolower((string) $connection->fetchOne('PRAGMA journal_mode')), 'Sans DATABASE_SQLITE_WAL, la base garde son mode.');
    }

    public function testWalIsSetWhenAsked(): void
    {
        $this->file = sys_get_temp_dir() . '/sqlite-wal-' . bin2hex(random_bytes(4)) . '.db';
        $connection = $this->connection(true, ['path' => $this->file]);

        self::assertSame('wal', strtolower((string) $connection->fetchOne('PRAGMA journal_mode')));
        self::assertSame(60000, (int) $connection->fetchOne('PRAGMA busy_timeout'));
        $connection->close();

        // Le mode est garde dans le fichier: une connexion sans le reglage le trouve encore.
        $plain = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->file]);
        self::assertSame('wal', strtolower((string) $plain->fetchOne('PRAGMA journal_mode')));
        $plain->close();
    }

    public function testWalIsLeftAsIsWhenNotAsked(): void
    {
        $this->file = sys_get_temp_dir() . '/sqlite-wal-' . bin2hex(random_bytes(4)) . '.db';
        $connection = $this->connection(false, ['path' => $this->file]);

        self::assertSame('delete', strtolower((string) $connection->fetchOne('PRAGMA journal_mode')));
        $connection->close();
    }

    public function testAnInMemoryBaseIsAccepted(): void
    {
        $connection = $this->connection(true, ['memory' => true]);

        self::assertSame('memory', strtolower((string) $connection->fetchOne('PRAGMA journal_mode')));
        self::assertSame(60000, (int) $connection->fetchOne('PRAGMA busy_timeout'));
    }

    /** @param array<string, mixed> $params */
    private function connection(bool $wal, array $params): Connection
    {
        $configuration = (new Configuration())->setMiddlewares([new SqliteConnectionMiddleware($wal)]);

        return DriverManager::getConnection(['driver' => 'pdo_sqlite'] + $params, $configuration);
    }
}
