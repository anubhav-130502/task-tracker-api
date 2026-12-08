<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Helpers\Uuid;
use App\Models\Notification;

/**
 * A user's notification inbox: mentions, task assigned/reassigned/completed,
 * comments, due date changes (see the notifications migration). Every read
 * method here is scoped by user_id - a notification is only ever visible to
 * the person it was addressed to, enforced by the query itself rather than a
 * separate policy check.
 */
final class NotificationRepository extends AbstractRepository
{
    private const SELECT = '
        SELECT n.id, n.uuid, n.user_id, n.actor_id, n.project_id, n.task_id, n.type,
               n.title, n.body, n.data, n.read_at, n.created_at,
               u.uuid AS actor_uuid, u.first_name AS actor_first_name, u.last_name AS actor_last_name,
               t.board_id AS task_board_id,
               (t.deleted_at IS NOT NULL OR b.deleted_at IS NOT NULL OR p.deleted_at IS NOT NULL) AS target_deleted
        FROM notifications n
        LEFT JOIN users u ON u.id = n.actor_id
        LEFT JOIN tasks t ON t.id = n.task_id
        LEFT JOIN boards b ON b.id = t.board_id
        LEFT JOIN projects p ON p.id = n.project_id
    ';

    /**
     * @return array{items: list<Notification>, total: int}
     */
    public function forUser(int $userId, bool $unreadOnly, int $page, int $perPage): array
    {
        $where    = 'WHERE n.user_id = :user' . ($unreadOnly ? ' AND n.read_at IS NULL' : '');
        $bindings = ['user' => $userId];

        $total = (int) $this->fetchColumn("SELECT COUNT(*) FROM notifications n {$where}", $bindings);

        $sql = sprintf(
            '%s %s ORDER BY n.created_at DESC, n.id DESC LIMIT %d OFFSET %d',
            self::SELECT,
            $where,
            $perPage,
            ($page - 1) * $perPage,
        );

        return [
            'items' => array_map(
                static fn (array $row): Notification => Notification::fromArray($row),
                $this->fetchAll($sql, $bindings),
            ),
            'total' => $total,
        ];
    }

    public function unreadCount(int $userId): int
    {
        return (int) $this->fetchColumn(
            'SELECT COUNT(*) FROM notifications WHERE user_id = :user AND read_at IS NULL',
            ['user' => $userId],
        );
    }

    /**
     * Scoped by user_id so a notification can never be marked read by anyone
     * but its recipient - this IS the authorization check, not just a filter.
     *
     * @return bool Whether a row was actually updated (false for "not yours"
     *              or "already read", which callers treat identically).
     */
    public function markRead(int $id, int $userId): bool
    {
        return $this->execute(
            'UPDATE notifications SET read_at = NOW() WHERE id = :id AND user_id = :user AND read_at IS NULL',
            ['id' => $id, 'user' => $userId],
        ) > 0;
    }

    public function markAllRead(int $userId): int
    {
        return $this->execute(
            'UPDATE notifications SET read_at = NOW() WHERE user_id = :user AND read_at IS NULL',
            ['user' => $userId],
        );
    }

    /**
     * @param array<string, mixed>|null $data Extra payload for deep linking.
     */
    public function create(
        int $userId,
        ?int $actorId,
        ?int $projectId,
        ?int $taskId,
        string $type,
        string $title,
        ?string $body,
        ?array $data = null,
    ): int {
        return $this->insert('notifications', [
            'uuid'       => Uuid::v4(),
            'user_id'    => $userId,
            'actor_id'   => $actorId,
            'project_id' => $projectId,
            'task_id'    => $taskId,
            'type'       => $type,
            'title'      => $title,
            'body'       => $body,
            'data'       => $data === null ? null : json_encode($data, JSON_THROW_ON_ERROR),
        ]);
    }
}
