<?php

declare(strict_types=1);

/**
 * Generates database/install.sql -- a single file that can be imported through
 * the phpMyAdmin "Import" tab, or piped into the mysql client.
 *
 * The migrations remain the single source of truth; this file is GENERATED from
 * them, so it cannot drift. Re-run after changing any migration or seed.
 *
 *   php bin/build-install-sql.php                    schema + reference + demo data
 *   php bin/build-install-sql.php --no-demo          schema + reference data only
 *   php bin/build-install-sql.php --database=my_db   target a different schema name
 *   php bin/build-install-sql.php --no-create-database   omit CREATE DATABASE/USE
 */

use App\Database\SqlScript;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/vendor/autoload.php';

$root = dirname(__DIR__);

$options = [];
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $argument, $m) === 1) {
        $options[$m[1]] = $m[2] ?? true;
    }
}

$databaseName   = is_string($options['database'] ?? null) ? $options['database'] : 'task_tracker';
$includeDemo    = !isset($options['no-demo']);
$createDatabase = !isset($options['no-create-database']);

if (preg_match('/^[A-Za-z0-9_]+$/', $databaseName) !== 1) {
    fwrite(STDERR, "Unsafe database name [{$databaseName}].\n");
    exit(1);
}

/**
 * @return list<string>
 */
$filesIn = static function (string $directory): array {
    $files = glob($directory . '/*.sql') ?: [];
    sort($files, SORT_NATURAL);

    return $files;
};

$tableCount = 0;

foreach ($filesIn($root . '/database/migrations') as $file) {
    $tableCount += preg_match_all('/^CREATE TABLE/mi', (string) file_get_contents($file));
}

$out   = [];
$out[] = '-- =========================================================================';
$out[] = '--  Task Tracker - complete database installer';
$out[] = '--';
$out[] = '--  GENERATED FILE - do not edit by hand.';
$out[] = '--  Rebuild with: php bin/build-install-sql.php';
$out[] = '--';
$out[] = '--  Generated: ' . gmdate('Y-m-d H:i:s') . ' UTC';
$out[] = "--  Contents:  {$tableCount} tables, reference data" . ($includeDemo ? ', demo workspace' : '');
$out[] = '--';
$out[] = '--  Import via phpMyAdmin: Import tab -> choose this file -> Go';
$out[] = '--  Import via CLI:        mysql -u root -p < database/install.sql';
$out[] = '-- =========================================================================';
$out[] = '';
$out[] = 'SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;';
$out[] = 'SET FOREIGN_KEY_CHECKS = 0;';
$out[] = "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';";
$out[] = '';

if ($createDatabase) {
    $out[] = sprintf(
        'CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;',
        $databaseName,
    );
    $out[] = sprintf('USE `%s`;', $databaseName);
    $out[] = '';
}

// ---------------------------------------------------------------- schema
$out[] = '-- -------------------------------------------------------------------------';
$out[] = '--  SCHEMA';
$out[] = '-- -------------------------------------------------------------------------';
$out[] = '';

$migrationNames = [];

foreach ($filesIn($root . '/database/migrations') as $file) {
    $name             = basename($file);
    $migrationNames[] = $name;
    $script           = SqlScript::parse((string) file_get_contents($file));

    $out[] = '-- ' . $name;

    foreach ($script['up'] as $statement) {
        $out[] = $statement . ';';
    }

    $out[] = '';
}

// ------------------------------------------------------------------ data
$out[] = '-- -------------------------------------------------------------------------';
$out[] = '--  REFERENCE DATA (roles, priorities, default board statuses)';
$out[] = '-- -------------------------------------------------------------------------';
$out[] = '';

foreach ($filesIn($root . '/database/seeds') as $file) {
    $name     = basename($file);
    $isDemo   = str_contains($name, 'demo');

    if ($isDemo && !$includeDemo) {
        continue;
    }

    if ($isDemo) {
        $out[] = '-- -------------------------------------------------------------------------';
        $out[] = '--  DEMO WORKSPACE - optional. Delete from here to the end of the file to';
        $out[] = '--  install a clean database. Demo accounts share the password Password123!';
        $out[] = '-- -------------------------------------------------------------------------';
        $out[] = '';
    }

    $out[] = '-- ' . $name;

    foreach (SqlScript::statements((string) file_get_contents($file)) as $statement) {
        $out[] = $statement . ';';
    }

    $out[] = '';
}

// ---------------------------------------------------- migration bookkeeping
// Without this, `php bin/migrate.php migrate` would try to re-create tables
// that this file already built. Recording them keeps the CLI usable afterwards.
$out[] = '-- -------------------------------------------------------------------------';
$out[] = '--  MIGRATION BOOKKEEPING';
$out[] = '--  Marks every migration as applied so the CLI stays in sync with a';
$out[] = '--  database that was installed from this file.';
$out[] = '-- -------------------------------------------------------------------------';
$out[] = '';
$out[] = 'CREATE TABLE IF NOT EXISTS migrations (';
$out[] = '    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,';
$out[] = '    migration   VARCHAR(255) NOT NULL,';
$out[] = '    batch       INT UNSIGNED NOT NULL,';
$out[] = '    executed_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,';
$out[] = '    PRIMARY KEY (id),';
$out[] = '    UNIQUE KEY uq_migrations_name (migration),';
$out[] = '    KEY idx_migrations_batch (batch)';
$out[] = ') ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;';
$out[] = '';

$values = array_map(
    static fn (string $name): string => sprintf("    ('%s', 1)", $name),
    $migrationNames,
);

$out[] = 'INSERT INTO migrations (migration, batch) VALUES';
$out[] = implode(",\n", $values);
$out[] = 'ON DUPLICATE KEY UPDATE batch = VALUES(batch);';
$out[] = '';
$out[] = 'SET FOREIGN_KEY_CHECKS = 1;';
$out[] = '';

$target = $root . '/database/install.sql';
file_put_contents($target, implode("\n", $out));

printf(
    "Wrote %s\n  %d migrations, %s demo data, target schema `%s`\n  %.1f KB\n",
    'database/install.sql',
    count($migrationNames),
    $includeDemo ? 'with' : 'without',
    $databaseName,
    filesize($target) / 1024,
);
