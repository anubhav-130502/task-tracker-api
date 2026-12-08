<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Attachment;

final class AttachmentRepository extends AbstractRepository
{
    private const SELECT = "
        SELECT a.id, a.uuid, a.task_id, a.original_name, a.stored_name, a.storage_path,
               a.mime_type, a.extension, a.size_bytes, a.uploaded_by, a.created_at,
               u.uuid AS uploader_uuid, u.first_name AS uploader_first_name, u.last_name AS uploader_last_name
        FROM attachments a
        INNER JOIN users u ON u.id = a.uploaded_by
    ";

    /**
     * @return list<Attachment>
     */
    public function forTask(int $taskId): array
    {
        $rows = $this->fetchAll(
            self::SELECT . ' WHERE a.task_id = :task AND a.deleted_at IS NULL ORDER BY a.created_at ASC, a.id ASC',
            ['task' => $taskId],
        );

        return array_map(static fn (array $row): Attachment => Attachment::fromArray($row), $rows);
    }

    /**
     * Batch counts keyed by task_id - the board and list views show a paperclip
     * badge without a query per card.
     *
     * @param list<int> $taskIds
     *
     * @return array<int, int>
     */
    public function countForTasks(array $taskIds): array
    {
        if ($taskIds === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($taskIds), '?'));

        $rows = $this->run(
            "SELECT task_id, COUNT(*) AS total FROM attachments
             WHERE deleted_at IS NULL AND task_id IN ($placeholders)
             GROUP BY task_id",
            array_values($taskIds),
        )->fetchAll();

        $byTask = [];

        foreach ($rows as $row) {
            $byTask[(int) $row['task_id']] = (int) $row['total'];
        }

        return $byTask;
    }

    public function findById(int $id): ?Attachment
    {
        $row = $this->fetchOne(self::SELECT . ' WHERE a.id = :id AND a.deleted_at IS NULL LIMIT 1', ['id' => $id]);

        return $row === null ? null : Attachment::fromArray($row);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public function create(array $attributes): int
    {
        return $this->insert('attachments', $attributes);
    }

    /**
     * Stored files whose TASK has been deleted for more than $days days -
     * what bin/purge-attachments.php removes from disk. (An attachment
     * deleted on its own is unlinked immediately by TaskService.) Rows are
     * kept as a record; only the bytes go.
     *
     * @return list<array{id:int, storage_path:string}>
     */
    public function filesOfTasksDeletedBefore(int $days): array
    {
        $rows = $this->fetchAll(
            'SELECT a.id, a.storage_path
             FROM attachments a
             INNER JOIN tasks t ON t.id = a.task_id
             WHERE t.deleted_at IS NOT NULL AND t.deleted_at < NOW() - INTERVAL :days DAY
             ORDER BY a.id',
            ['days' => $days],
        );

        return array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'storage_path' => (string) $row['storage_path']],
            $rows,
        );
    }

    public function softDelete(int $id): void
    {
        $this->execute('UPDATE attachments SET deleted_at = NOW() WHERE id = :id AND deleted_at IS NULL', ['id' => $id]);
    }
}
