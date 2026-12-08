<?php

declare(strict_types=1);

namespace Tests;

use App\Database\Database;
use App\Database\Migrator;
use App\Services\PasswordService;
use PDO;
use Throwable;

/**
 * Base for tests that need a real database.
 *
 * Provisions `task_tracker_test` (name forced in phpunit.xml.dist so a real
 * database can never be touched), migrates it once per run, and resets the
 * auth tables before each test. If no server is reachable the tests skip rather
 * than fail, so the suite still runs on a machine without MySQL.
 */
abstract class DatabaseTestCase extends TestCase
{
    protected const PASSWORD = 'Password123!';

    private static ?bool $ready      = null;
    private static string $skipReason = '';

    protected function setUp(): void
    {
        parent::setUp();

        if (!$this->schemaReady()) {
            self::markTestSkipped(self::$skipReason);
        }

        $this->resetAuthTables();
    }

    protected function pdo(): PDO
    {
        return $this->app()->getContainer()->get(Database::class)->connection();
    }

    /**
     * @return array<string, mixed> Settings array, as config/settings.php builds it.
     */
    private function settings(): array
    {
        return $this->app()->getContainer()->get('settings');
    }

    /**
     * Create the test database and migrate it. Runs at most once per process.
     */
    private function schemaReady(): bool
    {
        if (self::$ready !== null) {
            return self::$ready;
        }

        try {
            $config = $this->settings()['db'];

            if ($config['database'] !== 'task_tracker_test') {
                self::$skipReason = 'Refusing to run database tests against ' . $config['database'] . '.';

                return self::$ready = false;
            }

            // Connect without a schema selected so it can be created.
            $server = new PDO(
                sprintf('mysql:host=%s;port=%d', $config['host'], (int) $config['port']),
                (string) $config['username'],
                (string) $config['password'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3],
            );

            $server->exec(sprintf(
                'CREATE DATABASE IF NOT EXISTS `task_tracker_test` CHARACTER SET %s COLLATE %s',
                $config['charset'],
                $config['collation'],
            ));

            $root     = dirname(__DIR__);
            $migrator = new Migrator(
                $this->app()->getContainer()->get(Database::class),
                $root . '/database/migrations',
                $root . '/database/seeds',
            );

            // Migrator echoes progress under CLI; keep the test output clean.
            ob_start();

            try {
                $migrator->migrate();

                // Reference data only. The demo workspace creates users and
                // projects, which would collide with per-test fixtures.
                // 005_permissions is reference data too: without its default
                // Manager grants (projects.create, users.view, users.manage)
                // every manager-path test sees a 403 the real app never gives.
                foreach (['001_roles', '002_priorities', '003_board_status_templates', '005_permissions'] as $seed) {
                    $migrator->seed($seed);
                }
            } finally {
                ob_end_clean();
            }

            return self::$ready = true;
        } catch (Throwable $e) {
            self::$skipReason = 'Database unavailable: ' . $e->getMessage();

            return self::$ready = false;
        }
    }

    /**
     * Wipe everything the application writes, leaving reference data (roles,
     * priorities, board status templates) intact.
     *
     * Foreign key checks are disabled so the order does not matter; they are
     * restored immediately afterwards.
     */
    protected function resetAuthTables(): void
    {
        $pdo = $this->pdo();

        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

        foreach (
            [
                'refresh_tokens', 'password_resets', 'notifications', 'activity_logs', 'mail_queue', 'rate_limits',
                'attachments', 'comments', 'task_labels', 'task_links', 'task_watchers', 'tasks', 'sprints', 'labels',
                'board_members', 'board_status_transitions', 'board_statuses', 'boards', 'project_members', 'projects', 'users',
            ] as $table
        ) {
            $pdo->exec('DELETE FROM ' . $table);
        }

        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    /**
     * Create a project directly, bypassing the API, for arrange steps.
     */
    protected function createProject(
        int $ownerId,
        string $code = 'TT',
        string $name = 'Test Project',
        string $status = 'active',
    ): int {
        $statement = $this->pdo()->prepare(
            'INSERT INTO projects (uuid, owner_id, code, name, status)
             VALUES (UUID(), :owner, :code, :name, :status)'
        );

        $statement->execute(['owner' => $ownerId, 'code' => $code, 'name' => $name, 'status' => $status]);

        $projectId = (int) $this->pdo()->lastInsertId();

        // Mirror the service: the owner is always a project-level Manager.
        $this->addProjectMember($projectId, $ownerId, 'manager');

        return $projectId;
    }

    protected function addProjectMember(int $projectId, int $userId, string $roleSlug = 'employee'): void
    {
        $statement = $this->pdo()->prepare(
            'INSERT INTO project_members (project_id, user_id, role_id)
             VALUES (:project, :user, (SELECT id FROM roles WHERE slug = :role))'
        );

        $statement->execute(['project' => $projectId, 'user' => $userId, 'role' => $roleSlug]);
    }

    protected function projectStatus(int $projectId): string
    {
        $statement = $this->pdo()->prepare('SELECT status FROM projects WHERE id = :id');
        $statement->execute(['id' => $projectId]);

        return (string) $statement->fetchColumn();
    }

    /**
     * Create a board directly, bypassing the API, for arrange steps. Also
     * seeds its default columns, mirroring what BoardService::create does.
     */
    protected function createBoard(
        int $projectId,
        string $name = 'Test Board',
        string $type = 'kanban',
        bool $isDefault = true,
    ): int {
        $statement = $this->pdo()->prepare(
            'INSERT INTO boards (project_id, name, type, position, is_default)
             VALUES (:project, :name, :type, 1, :default)'
        );

        $statement->execute([
            'project' => $projectId,
            'name'    => $name,
            'type'    => $type,
            'default' => $isDefault ? 1 : 0,
        ]);

        $boardId = (int) $this->pdo()->lastInsertId();

        $seed = $this->pdo()->prepare(
            'INSERT INTO board_statuses (board_id, name, slug, category, color, position, is_default, is_final)
             SELECT :board, name, slug, category, color, position, is_default, is_final
             FROM board_status_templates WHERE board_type = :type ORDER BY position'
        );
        $seed->execute(['board' => $boardId, 'type' => $type]);

        return $boardId;
    }

    protected function addBoardMember(int $boardId, int $userId): void
    {
        $statement = $this->pdo()->prepare(
            'INSERT INTO board_members (board_id, user_id) VALUES (:board, :user)'
        );

        $statement->execute(['board' => $boardId, 'user' => $userId]);
    }

    protected function boardIsDefault(int $boardId): bool
    {
        $statement = $this->pdo()->prepare('SELECT is_default FROM boards WHERE id = :id');
        $statement->execute(['id' => $boardId]);

        return (bool) $statement->fetchColumn();
    }

    /**
     * @return int The new user's id.
     */
    protected function createUser(
        string $email = 'user@example.test',
        string $roleSlug = 'employee',
        string $status = 'active',
        ?string $password = null,
    ): int {
        $hash = $this->app()->getContainer()->get(PasswordService::class)->hash($password ?? self::PASSWORD);

        $statement = $this->pdo()->prepare(
            'INSERT INTO users (uuid, role_id, first_name, last_name, email, email_verified_at, password_hash, status)
             VALUES (UUID(), (SELECT id FROM roles WHERE slug = :role), :first, :last, :email, NOW(), :hash, :status)'
        );

        $statement->execute([
            'role'   => $roleSlug,
            'first'  => 'Test',
            'last'   => ucfirst($roleSlug),
            'email'  => $email,
            'hash'   => $hash,
            'status' => $status,
        ]);

        return (int) $this->pdo()->lastInsertId();
    }

    /**
     * Log in and return the `data` payload (tokens + user).
     *
     * @return array<string, mixed>
     */
    protected function login(string $email = 'user@example.test', ?string $password = null): array
    {
        $response = $this->request('POST', '/api/v1/auth/login', [
            'email'    => $email,
            'password' => $password ?? self::PASSWORD,
        ]);

        $payload = $this->decode($response);

        self::assertTrue(
            $payload['success'] ?? false,
            'Login failed during test setup: ' . json_encode($payload),
        );

        return $payload['data'];
    }

    /**
     * @return array<string, string>
     */
    protected function bearer(string $accessToken): array
    {
        return ['Authorization' => 'Bearer ' . $accessToken];
    }

    protected function userStatus(int $userId): string
    {
        $statement = $this->pdo()->prepare('SELECT status FROM users WHERE id = :id');
        $statement->execute(['id' => $userId]);

        return (string) $statement->fetchColumn();
    }

    protected function activeSessionCount(int $userId): int
    {
        $statement = $this->pdo()->prepare(
            'SELECT COUNT(*) FROM refresh_tokens WHERE user_id = :id AND revoked_at IS NULL'
        );
        $statement->execute(['id' => $userId]);

        return (int) $statement->fetchColumn();
    }
}
