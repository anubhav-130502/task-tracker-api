<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Task;

/**
 * Cards on a Kanban board.
 *
 * Column ordering (`reorder`) rewrites position for every task in one column
 * on every move - the table is small enough per column (a handful to a few
 * dozen cards) that this is simpler and less bug-prone than shifting a range.
 */
final class TaskRepository extends AbstractRepository
{
    /** How long a completed card stays visible on its board (see forBoard). */
    public const BOARD_DONE_VISIBLE_DAYS = 14;

    private const SELECT = "
        SELECT t.id, t.uuid, t.project_id, t.board_id, t.board_status_id, t.priority_id,
               t.parent_task_id, t.reporter_id, t.assignee_id, t.task_number, t.title,
               t.description, t.type, t.position, t.estimate_minutes, t.spent_minutes,
               t.due_date, t.completed_at, t.created_at, t.updated_at,
               p.code AS project_code,
               pr.name AS priority_name, pr.slug AS priority_slug, pr.color AS priority_color,
               pr.level AS priority_level, pr.icon AS priority_icon,
               bs.name AS status_name, bs.slug AS status_slug, bs.color AS status_color,
               bs.category AS status_category,
               ru.uuid AS reporter_uuid, ru.first_name AS reporter_first_name,
               ru.last_name AS reporter_last_name, ru.email AS reporter_email,
               au.uuid AS assignee_uuid, au.first_name AS assignee_first_name,
               au.last_name AS assignee_last_name, au.email AS assignee_email
        FROM tasks t
        INNER JOIN projects p ON p.id = t.project_id
        INNER JOIN priorities pr ON pr.id = t.priority_id
        INNER JOIN board_statuses bs ON bs.id = t.board_status_id
        INNER JOIN users ru ON ru.id = t.reporter_id
        LEFT JOIN users au ON au.id = t.assignee_id
    ";

    /**
     * Every open task of a board, in column then manual order. A board's
     * card count is small enough that - like BoardRepository::forProject -
     * this returns the full list rather than a paginated page.
     *
     * @return list<Task>
     */
    public function forBoard(int $boardId, bool $includeOldDone = false): array
    {
        // Cards finished more than BOARD_DONE_VISIBLE_DAYS ago drop off the
        // board (they stay in the task list, search and reports), so a
        // long-lived board's Done column doesn't grow forever and every
        // board load doesn't ship the project's entire history.
        $hideOldDone = $includeOldDone ? '' : sprintf(
            ' AND NOT (bs.is_final = 1 AND t.completed_at IS NOT NULL AND t.completed_at < NOW() - INTERVAL %d DAY)',
            self::BOARD_DONE_VISIBLE_DAYS,
        );

        $rows = $this->fetchAll(
            self::SELECT . ' WHERE t.board_id = :board AND t.deleted_at IS NULL' . $hideOldDone . '
                             ORDER BY t.board_status_id ASC, t.position ASC, t.id ASC',
            ['board' => $boardId],
        );

        return array_map(static fn (array $row): Task => Task::fromArray($row), $rows);
    }

    public function findById(int $id): ?Task
    {
        $row = $this->fetchOne(self::SELECT . ' WHERE t.id = :id AND t.deleted_at IS NULL LIMIT 1', ['id' => $id]);

        return $row === null ? null : Task::fromArray($row);
    }

    /** ORDER BY is never built from raw input - only through this map. */
    private const SORTABLE = [
        'title'       => 't.title',
        'priority'    => 'pr.level',
        'due_date'    => 't.due_date',
        'status'      => 'bs.position',
        'task_number' => 't.task_number',
        'created_at'  => 't.created_at',
        'updated_at'  => 't.updated_at',
    ];

    /**
     * A project's tasks, searchable and filterable, for the "all issues" list
     * view - the Kanban board itself uses forBoard() instead, since dragging
     * a card needs the whole (unpaginated) column, not a page of it.
     *
     * @param array<string, mixed> $filters search, board_id, board_status_id,
     *                                      priority_id, assignee_id, type, label_id
     *
     * @return array{items: list<Task>, total: int}
     */
    public function paginate(
        int $projectId,
        array $filters,
        int $page,
        int $perPage,
        string $sort,
        string $direction,
    ): array {
        [$where, $bindings] = $this->buildFilters($projectId, $filters);

        $total = (int) $this->fetchColumn(
            "SELECT COUNT(*) FROM tasks t
             INNER JOIN projects p ON p.id = t.project_id
             INNER JOIN priorities pr ON pr.id = t.priority_id
             INNER JOIN board_statuses bs ON bs.id = t.board_status_id
             {$where}",
            $bindings,
        );

        $column    = self::SORTABLE[$sort] ?? 't.created_at';
        $ascending = strtolower($direction) === 'asc';

        $sql = sprintf(
            '%s %s ORDER BY %s %s, t.id %s LIMIT %d OFFSET %d',
            self::SELECT,
            $where,
            $column,
            $ascending ? 'ASC' : 'DESC',
            $ascending ? 'ASC' : 'DESC',
            $perPage,
            ($page - 1) * $perPage,
        );

        return [
            'items' => array_map(
                static fn (array $row): Task => Task::fromArray($row),
                $this->fetchAll($sql, $bindings),
            ),
            'total' => $total,
        ];
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function buildFilters(int $projectId, array $filters): array
    {
        $clauses  = ['t.project_id = :project', 't.deleted_at IS NULL'];
        $bindings = ['project' => $projectId];

        $search = trim((string) ($filters['search'] ?? ''));

        if ($search !== '') {
            // One placeholder: native prepares reject a repeated named
            // parameter (see ProjectRepository::buildFilters).
            $clauses[]          = "CONCAT_WS(' ', t.title, COALESCE(t.description, ''), CONCAT(p.code, '-', t.task_number)) LIKE :search";
            $bindings['search'] = '%' . addcslashes($search, '%_\\') . '%';
        }

        if (!empty($filters['board_id'])) {
            $clauses[]           = 't.board_id = :board_id';
            $bindings['board_id'] = (int) $filters['board_id'];
        }

        if (!empty($filters['board_status_id'])) {
            $clauses[]                    = 't.board_status_id = :status_id';
            $bindings['status_id']        = (int) $filters['board_status_id'];
        }

        if (!empty($filters['priority_id'])) {
            $clauses[]              = 't.priority_id = :priority_id';
            $bindings['priority_id'] = (int) $filters['priority_id'];
        }

        if (array_key_exists('assignee_id', $filters) && $filters['assignee_id'] !== null && $filters['assignee_id'] !== '') {
            // 0 is the "Unassigned" sentinel from the client - assignee_id is
            // either a real user id or NULL, never literally 0, so it can't
            // be expressed as a bound equality the way every other id filter
            // here is.
            if ((int) $filters['assignee_id'] === 0) {
                $clauses[] = 't.assignee_id IS NULL';
            } else {
                $clauses[]               = 't.assignee_id = :assignee_id';
                $bindings['assignee_id'] = (int) $filters['assignee_id'];
            }
        }

        if (!empty($filters['type'])) {
            $clauses[]        = 't.type = :type';
            $bindings['type'] = (string) $filters['type'];
        }

        if (!empty($filters['label_id'])) {
            $clauses[] = 'EXISTS (SELECT 1 FROM task_labels tl WHERE tl.task_id = t.id AND tl.label_id = :label_id)';
            $bindings['label_id'] = (int) $filters['label_id'];
        }

        // p.code is joined in self::SELECT/the COUNT query above, so it is
        // always available here even though it is not in $clauses' own join list.
        return ['WHERE ' . implode(' AND ', $clauses), $bindings];
    }

    public function nextPositionInStatus(int $boardStatusId): int
    {
        return 1 + (int) $this->fetchColumn(
            'SELECT COALESCE(MAX(position), 0) FROM tasks WHERE board_status_id = :status AND deleted_at IS NULL',
            ['status' => $boardStatusId],
        );
    }

    /**
     * Insert a task, atomically reserving the next task_number for its
     * project - the counter and the row must never drift apart, so both
     * writes share one transaction.
     *
     * @param array<string, mixed> $attributes Every tasks column except task_number.
     */
    public function createNext(int $projectId, array $attributes): int
    {
        return $this->transaction(function () use ($projectId, $attributes): int {
            $this->execute(
                'UPDATE projects SET task_sequence = task_sequence + 1 WHERE id = :id',
                ['id' => $projectId],
            );

            $number = (int) $this->fetchColumn(
                'SELECT task_sequence FROM projects WHERE id = :id',
                ['id' => $projectId],
            );

            return $this->insert('tasks', $attributes + ['task_number' => $number]);
        });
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
            sprintf('UPDATE tasks SET %s WHERE id = :id', $assignments),
            $attributes + ['id' => $id],
        );
    }

    public function softDelete(int $id): void
    {
        $this->execute('UPDATE tasks SET deleted_at = NOW() WHERE id = :id AND deleted_at IS NULL', ['id' => $id]);
    }

    /**
     * Ids of every open task in one column, in display order - the working
     * set that a move operation splices the dragged card into.
     *
     * @return list<int>
     */
    public function idsInStatus(int $boardStatusId, ?int $excludingTaskId = null): array
    {
        $sql      = 'SELECT id FROM tasks WHERE board_status_id = :status AND deleted_at IS NULL';
        $bindings = ['status' => $boardStatusId];

        if ($excludingTaskId !== null) {
            $sql .= ' AND id <> :excluding';
            $bindings['excluding'] = $excludingTaskId;
        }

        // Cards hidden from the board (completed long ago - see forBoard) sort
        // LAST. The client's drop index counts only the cards it can see, so
        // keeping the hidden ones after them makes "index N" mean the same
        // thing on both sides.
        $rows = $this->fetchAll(
            $sql . sprintf(
                ' ORDER BY (completed_at IS NOT NULL AND completed_at < NOW() - INTERVAL %d DAY) ASC, position ASC, id ASC',
                self::BOARD_DONE_VISIBLE_DAYS,
            ),
            $bindings,
        );

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    /**
     * Rewrite board_status_id and position for every task in $orderedIds to
     * match its index in the array - the whole column in one pass.
     *
     * @param list<int> $orderedIds
     */
    public function reorder(int $boardStatusId, array $orderedIds): void
    {
        if ($orderedIds === []) {
            return;
        }

        // One UPDATE for the whole column via a CASE WHEN, instead of one
        // round-trip per card - a column with 100+ tasks previously meant 100+
        // queries on every single drag-and-drop move.
        $cases    = [];
        $idPlaceholders = [];
        $bindings = ['status' => $boardStatusId];

        foreach ($orderedIds as $index => $id) {
            $cases[]            = "WHEN :case_id_{$index} THEN :case_position_{$index}";
            $idPlaceholders[]   = ":in_id_{$index}";
            $bindings["case_id_{$index}"]       = $id;
            $bindings["case_position_{$index}"] = $index;
            $bindings["in_id_{$index}"]          = $id;
        }

        $this->execute(
            'UPDATE tasks
             SET board_status_id = :status,
                 position = CASE id ' . implode(' ', $cases) . ' END
             WHERE id IN (' . implode(', ', $idPlaceholders) . ')',
            $bindings,
        );
    }

    /**
     * Clear a user's assignment on every still-open task of a project - run
     * when they leave the project, so no open card is left assigned to
     * someone who can no longer see it. Completed tasks keep their assignee
     * as a historical record (reports count "completed by").
     *
     * @return int Number of tasks unassigned.
     */
    public function unassignOpenTasksInProject(int $projectId, int $userId): int
    {
        return $this->execute(
            'UPDATE tasks SET assignee_id = NULL
             WHERE project_id = :project AND assignee_id = :user
               AND completed_at IS NULL AND deleted_at IS NULL',
            ['project' => $projectId, 'user' => $userId],
        );
    }

    /**
     * Soft-delete every live task of a board, stamped with the given time so
     * the board and its tasks share one deleted_at (a future restore can
     * match on it to bring back exactly what went with the board).
     */
    public function softDeleteForBoard(int $boardId, string $deletedAt): int
    {
        return $this->execute(
            'UPDATE tasks SET deleted_at = :at WHERE board_id = :board AND deleted_at IS NULL',
            ['at' => $deletedAt, 'board' => $boardId],
        );
    }

    /** As softDeleteForBoard(), for every live task of a whole project. */
    public function softDeleteForProject(int $projectId, string $deletedAt): int
    {
        return $this->execute(
            'UPDATE tasks SET deleted_at = :at WHERE project_id = :project AND deleted_at IS NULL',
            ['at' => $deletedAt, 'project' => $projectId],
        );
    }

    public function stampCompletion(int $id, bool $completed): void
    {
        $this->execute(
            'UPDATE tasks SET completed_at = ' . ($completed ? 'NOW()' : 'NULL') . ' WHERE id = :id',
            ['id' => $id],
        );
    }

    /**
     * Expose the shared transaction helper to TaskService, which needs to
     * guarantee that reordering two columns during a move commits or rolls
     * back as one atomic step. AbstractRepository::transaction() is protected
     * (repositories are the only layer that may touch PDO), so this is the
     * one sanctioned door through it for a caller outside this class.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public function atomically(callable $callback): mixed
    {
        return $this->transaction($callback);
    }
}
