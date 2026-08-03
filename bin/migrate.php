<?php

declare(strict_types=1);

/**
 * Database CLI.
 *
 *   php bin/migrate.php migrate            Apply pending migrations
 *   php bin/migrate.php rollback [--step=N] Revert the last N batches (default 1)
 *   php bin/migrate.php status             Show applied / pending migrations
 *   php bin/migrate.php fresh              Drop every table, then migrate
 *   php bin/migrate.php seed [--file=name] Run seed files (all, or one match)
 *   php bin/migrate.php refresh            fresh + seed
 *   php bin/migrate.php create-database    CREATE DATABASE IF NOT EXISTS
 */

use App\Database\Database;
use App\Database\Migrator;
use Dotenv\Dotenv;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/vendor/autoload.php';

$rootPath = dirname(__DIR__);

if (file_exists($rootPath . '/.env')) {
    Dotenv::createImmutable($rootPath)->safeLoad();
}

$settings = require $rootPath . '/config/settings.php';

$command = $argv[1] ?? 'status';
$options = [];

foreach (array_slice($argv, 2) as $argument) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $argument, $matches) === 1) {
        $options[$matches[1]] = $matches[2] ?? true;
    }
}

$database = new Database($settings['db']);
$migrator = new Migrator($database, $rootPath . '/database/migrations', $rootPath . '/database/seeds');

$dbConfig = $settings['db'];

echo sprintf(
    "Task Tracker database CLI\n  driver:   %s\n  server:   %s:%s\n  database: %s\n\n",
    $dbConfig['driver'],
    $dbConfig['host'],
    $dbConfig['port'],
    $dbConfig['database'],
);

try {
    switch ($command) {
        case 'migrate':
            $migrator->migrate();
            break;

        case 'rollback':
            $migrator->rollback((int) ($options['step'] ?? 1));
            break;

        case 'fresh':
            $migrator->fresh();
            break;

        case 'refresh':
            $migrator->fresh();
            echo PHP_EOL;
            $migrator->seed();
            break;

        case 'seed':
            $migrator->seed(is_string($options['file'] ?? null) ? $options['file'] : null);
            break;

        case 'create-database':
            createDatabase($dbConfig);
            break;

        case 'status':
            printStatus($migrator->status());
            break;

        default:
            echo "Unknown command [{$command}].\n";
            echo "Available: migrate, rollback, status, fresh, refresh, seed, create-database\n";
            exit(1);
    }
} catch (Throwable $e) {
    fwrite(STDERR, PHP_EOL . 'ERROR: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

echo PHP_EOL . 'Done.' . PHP_EOL;
exit(0);

/**
 * Connects without a database selected so the schema itself can be created.
 *
 * @param array<string, mixed> $config
 */
function createDatabase(array $config): void
{
    if ($config['driver'] !== 'mysql') {
        echo "create-database only supports the mysql driver.\n";

        return;
    }

    $dsn = sprintf('mysql:host=%s;port=%d;charset=%s', $config['host'], (int) $config['port'], $config['charset']);
    $pdo = new PDO($dsn, (string) $config['username'], (string) $config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);

    // Identifier cannot be a bound parameter, so it is quoted and validated instead.
    $name = (string) $config['database'];

    if (preg_match('/^[A-Za-z0-9_]+$/', $name) !== 1) {
        throw new RuntimeException(sprintf('Refusing to create database with unsafe name [%s].', $name));
    }

    $pdo->exec(sprintf(
        'CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET %s COLLATE %s',
        $name,
        $config['charset'],
        $config['collation'],
    ));

    echo sprintf("Database `%s` is ready.\n", $name);
}

/**
 * @param list<array{migration: string, batch: int|null, applied: bool}> $rows
 */
function printStatus(array $rows): void
{
    if ($rows === []) {
        echo "No migration files found.\n";

        return;
    }

    printf("%-6s %-52s %s\n", 'BATCH', 'MIGRATION', 'STATUS');
    echo str_repeat('-', 76) . PHP_EOL;

    foreach ($rows as $row) {
        printf(
            "%-6s %-52s %s\n",
            $row['batch'] ?? '-',
            $row['migration'],
            $row['applied'] ? 'applied' : 'PENDING',
        );
    }

    $pending = count(array_filter($rows, static fn (array $row): bool => !$row['applied']));

    echo str_repeat('-', 76) . PHP_EOL;
    printf("%d migration(s), %d pending.\n", count($rows), $pending);
}
