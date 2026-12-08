<?php

declare(strict_types=1);

namespace App\Database;

use PDO;
use PDOException;
use RuntimeException;

/**
 * Lazy PDO connection factory.
 *
 * The connection is only opened on first use, so the application (and the
 * health endpoint) can boot even when the database is unreachable.
 */
final class Database
{
    private ?PDO $connection = null;

    private int $transactionDepth = 0;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(private readonly array $config)
    {
    }

    /**
     * Run $callback inside a transaction, committing on success and rolling
     * back on any throwable.
     *
     * Nestable: every repository shares this one connection, so a service can
     * wrap several repository calls in one transaction even when some of those
     * calls open their own (TaskRepository::createNext, TaskLabelRepository::
     * sync, ...). Only the outermost level really BEGINs/COMMITs; inner levels
     * become SAVEPOINTs, so an inner failure that the caller catches rolls back
     * just that inner piece, and an uncaught one unwinds the whole thing.
     * Calling PDO::beginTransaction() twice instead throws "There is already
     * an active transaction".
     *
     * @template T
     *
     * @param callable(PDO): T $callback
     *
     * @return T
     */
    public function transaction(callable $callback): mixed
    {
        $pdo   = $this->connection();
        $depth = $this->transactionDepth;

        if ($depth === 0) {
            $pdo->beginTransaction();
        } else {
            $pdo->exec("SAVEPOINT tt_sp{$depth}");
        }

        $this->transactionDepth++;

        try {
            $result = $callback($pdo);
        } catch (\Throwable $e) {
            $this->transactionDepth = $depth;

            if ($depth === 0) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            } elseif ($pdo->inTransaction()) {
                $pdo->exec("ROLLBACK TO SAVEPOINT tt_sp{$depth}");
            }

            throw $e;
        }

        $this->transactionDepth = $depth;

        if ($depth === 0) {
            $pdo->commit();
        } else {
            $pdo->exec("RELEASE SAVEPOINT tt_sp{$depth}");
        }

        return $result;
    }

    /** How many transaction() calls are currently open on this connection. */
    public function transactionLevel(): int
    {
        return $this->transactionDepth;
    }

    public function connection(): PDO
    {
        if ($this->connection instanceof PDO) {
            return $this->connection;
        }

        try {
            $this->connection = new PDO(
                $this->dsn(),
                (string) ($this->config['username'] ?? ''),
                (string) ($this->config['password'] ?? ''),
                $this->options(),
            );
        } catch (PDOException $e) {
            // Re-thrown without credentials so connection strings never reach a log or client.
            throw new RuntimeException(
                sprintf('Database connection failed [%s]: %s', $this->config['driver'] ?? 'unknown', $e->getMessage()),
                (int) $e->getCode(),
                $e,
            );
        }

        return $this->connection;
    }

    /**
     * Cheap liveness probe used by the health endpoint.
     */
    public function isConnected(): bool
    {
        try {
            $this->connection()->query('SELECT 1');

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public function dsn(): string
    {
        $driver = (string) ($this->config['driver'] ?? 'mysql');

        return match ($driver) {
            'mysql' => sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                $this->config['host'],
                (int) $this->config['port'],
                $this->config['database'],
                $this->config['charset'],
            ),
            'pgsql' => sprintf(
                'pgsql:host=%s;port=%d;dbname=%s',
                $this->config['host'],
                (int) $this->config['port'],
                $this->config['database'],
            ),
            'sqlite' => 'sqlite:' . $this->sqlitePath(),
            default  => throw new RuntimeException(sprintf('Unsupported database driver [%s].', $driver)),
        };
    }

    private function sqlitePath(): string
    {
        $path = (string) ($this->config['sqlite_path'] ?? 'database/database.sqlite');

        return $path === ':memory:' ? $path : base_path($path);
    }

    /**
     * @return array<int, mixed>
     */
    private function options(): array
    {
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_STRINGIFY_FETCHES  => false,
        ];

        if (($this->config['driver'] ?? null) === 'mysql') {
            $collation = (string) ($this->config['collation'] ?? 'utf8mb4_unicode_ci');
            $charset   = (string) ($this->config['charset'] ?? 'utf8mb4');

            // MySQL's own time_zone defaults to "SYSTEM" - the OS clock of
            // whatever machine runs mysqld, which is NOT necessarily UTC even
            // when APP_TIMEZONE=UTC (that setting only affects PHP's own
            // date functions). Every NOW()/CURRENT_TIMESTAMP value the schema
            // and repositories rely on is otherwise silently written in the
            // server's local time while the app labels it as UTC when
            // formatting for the API (see AbstractModel::toIso8601) -
            // pinning the session to UTC here keeps the two in agreement.
            $options[PDO::MYSQL_ATTR_INIT_COMMAND] = sprintf(
                "SET NAMES %s COLLATE %s, sql_mode='STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION', time_zone='+00:00'",
                $charset,
                $collation,
            );
        }

        return $options;
    }
}
