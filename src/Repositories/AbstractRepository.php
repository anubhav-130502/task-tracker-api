<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database\Database;
use PDO;
use PDOStatement;
use Throwable;

/**
 * Shared persistence plumbing.
 *
 * Repositories are the only layer allowed to touch PDO. They speak arrays and
 * models - never HTTP. Every query here uses prepared statements; never
 * interpolate user input into SQL in a subclass.
 */
abstract class AbstractRepository
{
    public function __construct(protected readonly Database $database)
    {
    }

    protected function pdo(): PDO
    {
        return $this->database->connection();
    }

    /**
     * @param array<string, mixed> $bindings
     */
    protected function run(string $sql, array $bindings = []): PDOStatement
    {
        $statement = $this->pdo()->prepare($sql);
        $statement->execute($bindings);

        return $statement;
    }

    /**
     * @param array<string, mixed> $bindings
     *
     * @return array<string, mixed>|null
     */
    protected function fetchOne(string $sql, array $bindings = []): ?array
    {
        $row = $this->run($sql, $bindings)->fetch();

        return $row === false ? null : $row;
    }

    /**
     * @param array<string, mixed> $bindings
     *
     * @return list<array<string, mixed>>
     */
    protected function fetchAll(string $sql, array $bindings = []): array
    {
        return $this->run($sql, $bindings)->fetchAll();
    }

    /**
     * @param array<string, mixed> $bindings
     */
    protected function fetchColumn(string $sql, array $bindings = []): mixed
    {
        return $this->run($sql, $bindings)->fetchColumn();
    }

    /**
     * @param array<string, mixed> $bindings
     */
    protected function execute(string $sql, array $bindings = []): int
    {
        return $this->run($sql, $bindings)->rowCount();
    }

    /**
     * Insert a row and return the new primary key.
     *
     * @param array<string, mixed> $attributes
     */
    protected function insert(string $table, array $attributes): int
    {
        $columns      = array_keys($attributes);
        $placeholders = array_map(static fn (string $column): string => ':' . $column, $columns);

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $table,
            implode(', ', $columns),
            implode(', ', $placeholders),
        );

        $this->run($sql, $attributes);

        return (int) $this->pdo()->lastInsertId();
    }

    /**
     * Run a unit of work inside a transaction, rolling back on any throwable.
     *
     * @template T
     *
     * @param callable(PDO): T $callback
     *
     * @return T
     */
    protected function transaction(callable $callback): mixed
    {
        $pdo = $this->pdo();
        $pdo->beginTransaction();

        try {
            $result = $callback($pdo);
            $pdo->commit();

            return $result;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $e;
        }
    }
}
