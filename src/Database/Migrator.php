<?php

declare(strict_types=1);

namespace App\Database;

use PDO;
use RuntimeException;

/**
 * Applies and reverts the .sql files in database/migrations.
 *
 * Migrations are tracked in a `migrations` table and grouped into batches so a
 * rollback undoes exactly the last set that was applied.
 *
 * A caveat inherent to MySQL: DDL statements cause an implicit commit, so a
 * migration that fails halfway CANNOT be rolled back automatically. Each file
 * therefore creates a single table, keeping the blast radius of a failure to
 * one object, and failures are reported with the exact statement that broke.
 */
final class Migrator
{
    /** @var list<string> */
    private array $output = [];

    public function __construct(
        private readonly Database $database,
        private readonly string $migrationsPath,
        private readonly string $seedsPath,
    ) {
    }

    private function pdo(): PDO
    {
        return $this->database->connection();
    }

    /**
     * @return list<string>
     */
    public function output(): array
    {
        return $this->output;
    }

    public function ensureRepository(): void
    {
        $this->pdo()->exec(
            'CREATE TABLE IF NOT EXISTS migrations (
                id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
                migration   VARCHAR(255) NOT NULL,
                batch       INT UNSIGNED NOT NULL,
                executed_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_migrations_name (migration),
                KEY idx_migrations_batch (batch)
            ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci'
        );
    }

    /**
     * Apply every migration that has not run yet.
     *
     * @return list<string> Names of the migrations applied.
     */
    public function migrate(): array
    {
        $this->ensureRepository();

        $pending = $this->pending();

        if ($pending === []) {
            $this->log('Nothing to migrate; the database is already up to date.');

            return [];
        }

        $batch   = $this->nextBatch();
        $applied = [];

        foreach ($pending as $name) {
            $script = SqlScript::parse($this->read($this->migrationsPath . '/' . $name));

            if ($script['up'] === []) {
                throw new RuntimeException(sprintf('Migration [%s] has no @UP section.', $name));
            }

            $this->runStatements($script['up'], $name);

            $insert = $this->pdo()->prepare('INSERT INTO migrations (migration, batch) VALUES (:migration, :batch)');
            $insert->execute(['migration' => $name, 'batch' => $batch]);

            $applied[] = $name;
            $this->log(sprintf('  migrated: %s', $name));
        }

        $this->log(sprintf('Applied %d migration(s) in batch %d.', count($applied), $batch));

        return $applied;
    }

    /**
     * Revert the last batch (or the last $steps batches).
     *
     * @return list<string>
     */
    public function rollback(int $steps = 1): array
    {
        $this->ensureRepository();

        $batches = $this->pdo()
            ->query('SELECT DISTINCT batch FROM migrations ORDER BY batch DESC')
            ->fetchAll(PDO::FETCH_COLUMN);

        if ($batches === []) {
            $this->log('Nothing to roll back.');

            return [];
        }

        $target   = array_slice($batches, 0, max(1, $steps));
        $reverted = [];

        foreach ($target as $batch) {
            $statement = $this->pdo()->prepare(
                'SELECT migration FROM migrations WHERE batch = :batch ORDER BY migration DESC'
            );
            $statement->execute(['batch' => $batch]);

            foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $name) {
                $script = SqlScript::parse($this->read($this->migrationsPath . '/' . $name));

                if ($script['down'] === []) {
                    throw new RuntimeException(sprintf('Migration [%s] has no @DOWN section; cannot roll back.', $name));
                }

                $this->runStatements($script['down'], $name);

                $delete = $this->pdo()->prepare('DELETE FROM migrations WHERE migration = :migration');
                $delete->execute(['migration' => $name]);

                $reverted[] = $name;
                $this->log(sprintf('  rolled back: %s', $name));
            }
        }

        $this->log(sprintf('Reverted %d migration(s).', count($reverted)));

        return $reverted;
    }

    /**
     * Drop every table in the schema and migrate from scratch.
     */
    public function fresh(): array
    {
        $this->dropAllTables();
        $this->log('Dropped all tables.');

        return $this->migrate();
    }

    /**
     * @return list<array{migration: string, batch: int|null, applied: bool}>
     */
    public function status(): array
    {
        $this->ensureRepository();

        $applied = [];

        foreach ($this->pdo()->query('SELECT migration, batch FROM migrations')->fetchAll() as $row) {
            $applied[$row['migration']] = (int) $row['batch'];
        }

        $rows = [];

        foreach ($this->files($this->migrationsPath) as $name) {
            $rows[] = [
                'migration' => $name,
                'batch'     => $applied[$name] ?? null,
                'applied'   => isset($applied[$name]),
            ];
        }

        return $rows;
    }

    /**
     * Run seed files. Reference seeds are idempotent and safe to re-run.
     *
     * @return list<string>
     */
    public function seed(?string $only = null): array
    {
        $files = $this->files($this->seedsPath);

        if ($only !== null) {
            $files = array_values(array_filter(
                $files,
                static fn (string $file): bool => str_contains($file, $only),
            ));

            if ($files === []) {
                throw new RuntimeException(sprintf('No seed file matching [%s].', $only));
            }
        }

        $run = [];

        foreach ($files as $name) {
            $statements = SqlScript::statements($this->read($this->seedsPath . '/' . $name));

            $this->runStatements($statements, $name);

            $run[] = $name;
            $this->log(sprintf('  seeded: %s', $name));
        }

        $this->log(sprintf('Ran %d seed file(s).', count($run)));

        return $run;
    }

    /**
     * @return list<string>
     */
    public function pending(): array
    {
        $applied = $this->pdo()
            ->query('SELECT migration FROM migrations')
            ->fetchAll(PDO::FETCH_COLUMN);

        return array_values(array_diff($this->files($this->migrationsPath), $applied));
    }

    /**
     * @param list<string> $statements
     */
    private function runStatements(array $statements, string $context): void
    {
        foreach ($statements as $statement) {
            try {
                $this->pdo()->exec($statement);
            } catch (\PDOException $e) {
                throw new RuntimeException(
                    sprintf(
                        "Failed in [%s]:\n%s\n\nSQL: %s",
                        $context,
                        $e->getMessage(),
                        $this->preview($statement),
                    ),
                    0,
                    $e,
                );
            }
        }
    }

    private function dropAllTables(): void
    {
        $pdo    = $this->pdo();
        $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);

        if ($tables === []) {
            return;
        }

        // Disabled so tables can be dropped without resolving FK order first.
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

        foreach ($tables as $table) {
            $pdo->exec(sprintf('DROP TABLE IF EXISTS `%s`', $table));
        }

        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    private function nextBatch(): int
    {
        return (int) $this->pdo()->query('SELECT COALESCE(MAX(batch), 0) FROM migrations')->fetchColumn() + 1;
    }

    /**
     * @return list<string>
     */
    private function files(string $path): array
    {
        if (!is_dir($path)) {
            throw new RuntimeException(sprintf('Directory not found: %s', $path));
        }

        $files = glob($path . '/*.sql') ?: [];
        $names = array_map('basename', $files);

        sort($names, SORT_NATURAL);

        return array_values($names);
    }

    private function read(string $file): string
    {
        $contents = @file_get_contents($file);

        if ($contents === false) {
            throw new RuntimeException(sprintf('Unable to read %s', $file));
        }

        return $contents;
    }

    private function preview(string $statement): string
    {
        $flat = preg_replace('/\s+/', ' ', $statement) ?? $statement;

        return strlen($flat) > 200 ? substr($flat, 0, 200) . ' ...' : $flat;
    }

    private function log(string $message): void
    {
        $this->output[] = $message;

        if (PHP_SAPI === 'cli') {
            echo $message . PHP_EOL;
        }
    }
}
