<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * Links between issues (see migration 031). Each row is stored once; a
 * task's links are read from both ends.
 */
final class TaskLinkRepository extends AbstractRepository
{
    /**
     * Every link touching a task, with a summary of the issue at the other end.
     *
     * @return list<array<string, mixed>>
     */
    public function linksOf(int $taskId): array
    {
        return $this->fetchAll(
            "SELECT l.id, l.type, l.source_task_id, l.target_task_id, l.created_at,
                    o.id AS other_id, o.project_id AS other_project_id, o.board_id AS other_board_id,
                    o.task_number AS other_number, o.title AS other_title, o.resolution AS other_resolution,
                    p.code AS other_project_code,
                    bs.name AS other_status_name, bs.color AS other_status_color,
                    bs.category AS other_status_category, bs.is_final AS other_status_is_final
             FROM task_links l
             INNER JOIN tasks o ON o.id = IF(l.source_task_id = :pick, l.target_task_id, l.source_task_id)
             INNER JOIN projects p ON p.id = o.project_id AND p.deleted_at IS NULL
             INNER JOIN board_statuses bs ON bs.id = o.board_status_id
             WHERE (l.source_task_id = :as_source OR l.target_task_id = :as_target) AND o.deleted_at IS NULL
             ORDER BY l.type ASC, l.id ASC",
            ['pick' => $taskId, 'as_source' => $taskId, 'as_target' => $taskId],
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        return $this->fetchOne('SELECT id, type, source_task_id, target_task_id FROM task_links WHERE id = :id', ['id' => $id]);
    }

    /** Whether these two issues are already linked this way (either direction for "relates"). */
    public function exists(int $sourceId, int $targetId, string $type): bool
    {
        $sql = 'SELECT 1 FROM task_links WHERE type = :type AND ((source_task_id = :s1 AND target_task_id = :t1)';
        $bindings = ['type' => $type, 's1' => $sourceId, 't1' => $targetId];

        if ($type === 'relates') {
            $sql .= ' OR (source_task_id = :s2 AND target_task_id = :t2)';
            $bindings += ['s2' => $targetId, 't2' => $sourceId];
        }

        return $this->fetchOne($sql . ') LIMIT 1', $bindings) !== null;
    }

    public function create(int $sourceId, int $targetId, string $type, int $createdBy): int
    {
        return $this->insert('task_links', [
            'source_task_id' => $sourceId,
            'target_task_id' => $targetId,
            'type'           => $type,
            'created_by'     => $createdBy,
        ]);
    }

    public function delete(int $id): void
    {
        $this->execute('DELETE FROM task_links WHERE id = :id', ['id' => $id]);
    }
}
