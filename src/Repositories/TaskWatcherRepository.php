<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * Who watches an issue (see migration 032).
 */
final class TaskWatcherRepository extends AbstractRepository
{
    /**
     * The watchers who should still hear about the issue: active accounts
     * that can still see it (an admin, the project's owner, or a member).
     * Someone who left the project keeps their row but gets nothing.
     *
     * @return list<array{id: int, email: string, full_name: string}>
     */
    public function recipientsFor(int $taskId): array
    {
        $rows = $this->fetchAll(
            "SELECT u.id, u.email, TRIM(CONCAT(u.first_name, ' ', u.last_name)) AS full_name
             FROM task_watchers w
             INNER JOIN tasks t ON t.id = w.task_id
             INNER JOIN projects p ON p.id = t.project_id
             INNER JOIN users u ON u.id = w.user_id
             INNER JOIN roles r ON r.id = u.role_id
             WHERE w.task_id = :task AND u.status = 'active' AND u.deleted_at IS NULL
               AND (r.slug = 'admin' OR p.owner_id = u.id
                    OR EXISTS (SELECT 1 FROM project_members pm WHERE pm.project_id = t.project_id AND pm.user_id = u.id))
             ORDER BY w.created_at ASC",
            ['task' => $taskId],
        );

        return array_map(static fn (array $row): array => [
            'id'        => (int) $row['id'],
            'email'     => (string) $row['email'],
            'full_name' => (string) $row['full_name'],
        ], $rows);
    }

    /**
     * Everyone watching, for display.
     *
     * @return list<array{id: int, full_name: string}>
     */
    public function forTask(int $taskId): array
    {
        $rows = $this->fetchAll(
            "SELECT u.id, TRIM(CONCAT(u.first_name, ' ', u.last_name)) AS full_name
             FROM task_watchers w
             INNER JOIN users u ON u.id = w.user_id AND u.deleted_at IS NULL
             WHERE w.task_id = :task
             ORDER BY u.first_name ASC, u.last_name ASC",
            ['task' => $taskId],
        );

        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'full_name' => (string) $row['full_name']], $rows);
    }

    public function isWatching(int $taskId, int $userId): bool
    {
        return $this->fetchOne(
            'SELECT 1 FROM task_watchers WHERE task_id = :task AND user_id = :user',
            ['task' => $taskId, 'user' => $userId],
        ) !== null;
    }

    public function watch(int $taskId, int $userId): void
    {
        $this->execute(
            'INSERT IGNORE INTO task_watchers (task_id, user_id) VALUES (:task, :user)',
            ['task' => $taskId, 'user' => $userId],
        );
    }

    public function unwatch(int $taskId, int $userId): void
    {
        $this->execute(
            'DELETE FROM task_watchers WHERE task_id = :task AND user_id = :user',
            ['task' => $taskId, 'user' => $userId],
        );
    }
}
