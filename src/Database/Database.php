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

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(private readonly array $config)
    {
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

            $options[PDO::MYSQL_ATTR_INIT_COMMAND] = sprintf(
                "SET NAMES %s COLLATE %s, sql_mode='STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'",
                $charset,
                $collation,
            );
        }

        return $options;
    }
}
