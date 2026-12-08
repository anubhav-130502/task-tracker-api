<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Comment;

final class CommentRepository extends AbstractRepository
{
    private const SELECT = '
        SELECT c.id, c.task_id, c.user_id, c.parent_comment_id, c.body, c.is_edited,
               c.edited_at, c.created_at, c.updated_at,
               u.uuid AS author_uuid, u.first_name AS author_first_name,
               u.last_name AS author_last_name, u.email AS author_email
        FROM comments c
        INNER JOIN users u ON u.id = c.user_id
    ';

    /**
     * Every open comment of a task, oldest first - CommentService assembles
     * the flat list into one level of replies under their parent.
     *
     * @return list<Comment>
     */
    public function forTask(int $taskId): array
    {
        $rows = $this->fetchAll(
            self::SELECT . ' WHERE c.task_id = :task AND c.deleted_at IS NULL ORDER BY c.created_at ASC, c.id ASC',
            ['task' => $taskId],
        );

        return array_map(static fn (array $row): Comment => Comment::fromArray($row), $rows);
    }

    public function findById(int $id): ?Comment
    {
        $row = $this->fetchOne(self::SELECT . ' WHERE c.id = :id AND c.deleted_at IS NULL LIMIT 1', ['id' => $id]);

        return $row === null ? null : Comment::fromArray($row);
    }

    public function countRepliesTo(int $commentId): int
    {
        return (int) $this->fetchColumn(
            'SELECT COUNT(*) FROM comments WHERE parent_comment_id = :parent AND deleted_at IS NULL',
            ['parent' => $commentId],
        );
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public function create(array $attributes): int
    {
        return $this->insert('comments', $attributes);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public function update(int $id, array $attributes): void
    {
        if ($attributes === []) {
            return;
        }

        $assignments = implode(
            ', ',
            array_map(static fn (string $c): string => sprintf('%s = :%s', $c, $c), array_keys($attributes)),
        );

        $this->execute(
            sprintf('UPDATE comments SET %s WHERE id = :id', $assignments),
            $attributes + ['id' => $id],
        );
    }

    public function softDelete(int $id): void
    {
        $this->execute('UPDATE comments SET deleted_at = NOW() WHERE id = :id AND deleted_at IS NULL', ['id' => $id]);
    }
}
