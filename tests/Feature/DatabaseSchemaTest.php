<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\SqlScript;
use Tests\TestCase;

/**
 * Guards the migration files and the SQL parser that runs them. These tests
 * need no database connection - they verify the scripts themselves.
 */
final class DatabaseSchemaTest extends TestCase
{
    private const EXPECTED_TABLES = [
        'roles', 'users', 'password_resets', 'refresh_tokens', 'projects',
        'project_members', 'boards', 'board_statuses', 'board_status_templates',
        'priorities', 'tasks', 'labels', 'task_labels', 'comments',
        'attachments', 'activity_logs', 'notifications',
    ];

    /**
     * @return list<string>
     */
    private function migrationFiles(): array
    {
        $files = glob(dirname(__DIR__, 2) . '/database/migrations/*.sql') ?: [];
        sort($files, SORT_NATURAL);

        return $files;
    }

    public function testEveryExpectedTableHasAMigration(): void
    {
        $names = implode(' ', array_map('basename', $this->migrationFiles()));

        foreach (self::EXPECTED_TABLES as $table) {
            self::assertStringContainsString(
                'create_' . $table . '_table.sql',
                $names,
                sprintf('No migration found for table [%s].', $table),
            );
        }
    }

    public function testEveryMigrationHasReversibleUpAndDownSections(): void
    {
        foreach ($this->migrationFiles() as $file) {
            $script = SqlScript::parse((string) file_get_contents($file));
            $name   = basename($file);

            self::assertNotEmpty($script['up'], sprintf('[%s] has no @UP statements.', $name));
            self::assertNotEmpty($script['down'], sprintf('[%s] has no @DOWN statements.', $name));

            // ALTER / data migrations (e.g. 019 adding an index, 025 cleaning
            // up rows) legitimately create no table of their own.
            if (!$this->isCreateTableMigration($name)) {
                continue;
            }

            self::assertStringContainsStringIgnoringCase('CREATE TABLE', implode(' ', $script['up']), $name);
            self::assertStringContainsStringIgnoringCase('DROP TABLE', implode(' ', $script['down']), $name);
        }
    }

    public function testEveryMigrationUsesInnoDbAndUtf8mb4(): void
    {
        foreach ($this->migrationFiles() as $file) {
            $sql  = (string) file_get_contents($file);
            $name = basename($file);

            if (!$this->isCreateTableMigration($name)) {
                continue;
            }

            self::assertMatchesRegularExpression('/ENGINE\s*=\s*InnoDB/i', $sql, sprintf('[%s] is not InnoDB.', $name));
            self::assertMatchesRegularExpression('/CHARSET\s*=\s*utf8mb4/i', $sql, sprintf('[%s] is not utf8mb4.', $name));
        }
    }

    public function testSoftDeleteTablesPairDeletedAtWithAnActiveFlag(): void
    {
        // Tables whose uniqueness must survive a soft delete use the generated
        // active_flag column; tasks deliberately does not (numbers never repeat).
        foreach (['users', 'projects', 'boards', 'board_statuses', 'labels'] as $table) {
            $sql = (string) file_get_contents($this->migrationFor($table));

            self::assertStringContainsString('deleted_at', $sql, $table);
            self::assertStringContainsString('active_flag', $sql, $table);
            self::assertStringContainsString('active_flag)', $sql, sprintf('[%s] active_flag is not part of a unique key.', $table));
        }
    }

    public function testTaskNumbersAreUniquePerProjectWithoutTheActiveFlag(): void
    {
        // Parsed, not raw: the file's header comment explains why active_flag is
        // absent, and prose must not influence the assertion.
        $ddl = implode(' ', SqlScript::parse((string) file_get_contents($this->migrationFor('tasks')))['up']);

        self::assertStringContainsString('uq_tasks_project_number (project_id, task_number)', $ddl);
        self::assertStringNotContainsString('active_flag', $ddl, 'Task numbers must never be reused after a soft delete.');
    }

    public function testEveryForeignKeyDeclaresAnExplicitDeleteRule(): void
    {
        foreach ($this->migrationFiles() as $file) {
            $sql  = (string) file_get_contents($file);
            $name = basename($file);

            preg_match_all('/CONSTRAINT\s+\w+\s+FOREIGN KEY.*?(?=,\s*CONSTRAINT|\n\)\s*ENGINE)/si', $sql, $matches);

            foreach ($matches[0] as $constraint) {
                self::assertMatchesRegularExpression(
                    '/ON DELETE (CASCADE|RESTRICT|SET NULL|NO ACTION)/i',
                    $constraint,
                    sprintf('[%s] has a foreign key with no explicit ON DELETE rule.', $name),
                );
            }
        }
    }

    public function testSeedFilesParseIntoStatements(): void
    {
        $seeds = glob(dirname(__DIR__, 2) . '/database/seeds/*.sql') ?: [];

        self::assertNotEmpty($seeds, 'No seed files found.');

        foreach ($seeds as $file) {
            self::assertNotEmpty(
                SqlScript::statements((string) file_get_contents($file)),
                sprintf('[%s] produced no statements.', basename($file)),
            );
        }
    }

    public function testDefaultReferenceDataIsSeeded(): void
    {
        $roles      = (string) file_get_contents(dirname(__DIR__, 2) . '/database/seeds/001_roles.sql');
        $priorities = (string) file_get_contents(dirname(__DIR__, 2) . '/database/seeds/002_priorities.sql');
        $statuses   = (string) file_get_contents(dirname(__DIR__, 2) . '/database/seeds/003_board_status_templates.sql');

        foreach (['Admin', 'Manager', 'Employee'] as $role) {
            self::assertStringContainsString("'" . $role . "'", $roles);
        }

        foreach (['Lowest', 'Low', 'Medium', 'High', 'Highest'] as $priority) {
            self::assertStringContainsString("'" . $priority . "'", $priorities);
        }

        foreach (['Backlog', 'Todo', 'In Progress', 'Review', 'Testing', 'Done'] as $status) {
            self::assertStringContainsString("'" . $status . "'", $statuses);
        }
    }

    public function testParserKeepsSemicolonsInsideStringLiterals(): void
    {
        $statements = SqlScript::statements("INSERT INTO t (a) VALUES ('one; two'); SELECT 1;");

        self::assertCount(2, $statements);
        self::assertStringContainsString("'one; two'", $statements[0]);
    }

    public function testParserHandlesEscapedAndDoubledQuotes(): void
    {
        $statements = SqlScript::statements("INSERT INTO t (a) VALUES ('team''s work; here'); SELECT 2;");

        self::assertCount(2, $statements);
        self::assertStringContainsString("team''s work; here", $statements[0]);
    }

    public function testParserStripsCommentsIncludingOnesContainingSemicolons(): void
    {
        $sql = "-- a comment; with a semicolon\nSELECT 1;\n/* block; comment */\nSELECT 2;";

        $statements = SqlScript::statements($sql);

        self::assertCount(2, $statements);
        self::assertStringNotContainsString('comment', implode(' ', $statements));
    }

    public function testParserSplitsUpAndDownSections(): void
    {
        $script = SqlScript::parse("-- @UP\nCREATE TABLE a (id INT);\n-- @DOWN\nDROP TABLE a;");

        self::assertSame(['CREATE TABLE a (id INT)'], $script['up']);
        self::assertSame(['DROP TABLE a'], $script['down']);
    }

    /** NNN_create_<table>_table.sql - the only migrations that define a table. */
    private function isCreateTableMigration(string $name): bool
    {
        return preg_match('/^\d+_create_/', $name) === 1;
    }

    private function migrationFor(string $table): string
    {
        foreach ($this->migrationFiles() as $file) {
            if (str_contains(basename($file), 'create_' . $table . '_table.sql')) {
                return $file;
            }
        }

        self::fail(sprintf('No migration for table [%s].', $table));
    }
}
