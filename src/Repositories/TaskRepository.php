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
               t.due_date, t.completed_at, t.resolution, t.created_at, t.updated_at,
               t.story_points, t.epic_id, t.sprint_id,
               ep.task_number AS epic_number, ep.title AS epic_title,
               p.code AS project_code,
               pr.name AS priority_name, pr.slug AS priority_slug, pr.color AS priority_color,
               pr.level AS priority_level, pr.icon AS priority_icon,
               bs.name AS status_name, bs.slug AS status_slug, bs.color AS status_color,
               bs.category AS status_category, bs.is_final AS status_is_final,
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
        LEFT JOIN tasks ep ON ep.id = t.epic_id AND ep.deleted_at IS NULL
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

    // ---------------------------------------------------------- planning
    //
    // Sprints and the backlog hold top-level issues: subtasks follow their
    // parent's sprint and epics are never planned into one.

    /**
     * Every card of a sprint (subtasks included), for a scrum board's Kanban.
     *
     * @return list<Task>
     */
    public function forSprint(int $sprintId): array
    {
        return $this->hydrate(
            ' WHERE t.sprint_id = :sprint AND t.deleted_at IS NULL ORDER BY t.board_status_id ASC, t.position ASC, t.id ASC',
            ['sprint' => $sprintId],
        );
    }

    /**
     * The issues planned into a sprint, done ones included.
     *
     * @return list<Task>
     */
    public function sprintIssues(int $sprintId): array
    {
        return $this->hydrate(
            ' WHERE t.sprint_id = :sprint AND t.parent_task_id IS NULL AND t.deleted_at IS NULL
              ORDER BY (t.resolution IS NOT NULL) ASC, pr.level DESC, t.id ASC',
            ['sprint' => $sprintId],
        );
    }

    /**
     * A board's open issues not planned into any sprint, most urgent first.
     *
     * @return list<Task>
     */
    public function backlogOf(int $boardId): array
    {
        return $this->hydrate(
            " WHERE t.board_id = :board AND t.sprint_id IS NULL AND t.parent_task_id IS NULL
                AND t.type <> 'epic' AND t.resolution IS NULL AND t.deleted_at IS NULL
              ORDER BY pr.level DESC, t.id ASC",
            ['board' => $boardId],
        );
    }

    /**
     * The issues of an epic, open ones first.
     *
     * @return list<Task>
     */
    public function epicIssues(int $epicId): array
    {
        return $this->hydrate(
            ' WHERE t.epic_id = :epic AND t.deleted_at IS NULL ORDER BY (t.resolution IS NOT NULL) ASC, t.id ASC',
            ['epic' => $epicId],
        );
    }

    /** Subtasks travel with their parent between sprints. */
    public function setSprintForSubtasks(int $parentId, ?int $sprintId): void
    {
        $this->execute(
            'UPDATE tasks SET sprint_id = :sprint WHERE parent_task_id = :parent AND deleted_at IS NULL',
            ['sprint' => $sprintId, 'parent' => $parentId],
        );
    }

    /** Detach an epic's issues (it was deleted or is no longer an epic). */
    public function clearEpic(int $epicId): void
    {
        $this->execute('UPDATE tasks SET epic_id = NULL WHERE epic_id = :epic', ['epic' => $epicId]);
    }

    /**
     * @param array<string, mixed> $bindings
     *
     * @return list<Task>
     */
    private function hydrate(string $whereAndOrder, array $bindings): array
    {
        return array_map(
            static fn (array $row): Task => Task::fromArray($row),
            $this->fetchAll(self::SELECT . $whereAndOrder, $bindings),
        );
    }

    /** A task by its key's parts: project code ("TT") and number (12). */
    public function findByKey(string $projectCode, int $taskNumber): ?Task
    {
        $row = $this->fetchOne(
            self::SELECT . ' WHERE p.code = :code AND t.task_number = :number AND t.deleted_at IS NULL AND p.deleted_at IS NULL LIMIT 1',
            ['code' => $projectCode, 'number' => $taskNumber],
        );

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

        return $this->fetchPage($where, $bindings, $page, $perPage, $sort, $direction);
    }

    /**
     * One person's tasks across every live project the viewer may see.
     *
     * @param int|null             $visibleToUserId ProjectPolicy::visibilityScope(); null = every project.
     * @param array<string, mixed> $filters         state (open|closed|all) plus those of paginate().
     *
     * @return array{items: list<Task>, total: int}
     */
    public function paginateAssigned(
        ?int $visibleToUserId,
        int $assigneeId,
        array $filters,
        int $page,
        int $perPage,
        string $sort,
        string $direction,
    ): array {
        [$where, $bindings]       = $this->buildFilters(null, ['assignee_id' => $assigneeId] + $filters);
        [$visible, $visBindings] = $this->visibleProjects($visibleToUserId);

        $where .= $visible . match ($filters['state'] ?? 'open') {
            'closed' => ' AND t.resolution IS NOT NULL',
            'all'    => '',
            default  => ' AND t.resolution IS NULL',
        };

        return $this->fetchPage($where, $bindings + $visBindings, $page, $perPage, $sort, $direction, undatedLast: true);
    }

    /**
     * Everyone with a task in a live project the viewer may see, with how
     * many of those are open.
     *
     * @return list<array{id: int, full_name: string, open_tasks: int}>
     */
    public function assignees(?int $visibleToUserId): array
    {
        [$visible, $bindings] = $this->visibleProjects($visibleToUserId);

        $rows = $this->fetchAll(
            "SELECT u.id, u.first_name, u.last_name,
                    SUM(CASE WHEN t.resolution IS NULL THEN 1 ELSE 0 END) AS open_tasks
             FROM tasks t
             INNER JOIN projects p ON p.id = t.project_id
             INNER JOIN users u ON u.id = t.assignee_id
             WHERE t.deleted_at IS NULL{$visible}
             GROUP BY u.id, u.first_name, u.last_name
             ORDER BY u.first_name ASC, u.last_name ASC, u.id ASC",
            $bindings,
        );

        return array_map(static fn (array $row): array => [
            'id'         => (int) $row['id'],
            'full_name'  => trim($row['first_name'] . ' ' . $row['last_name']),
            'open_tasks' => (int) $row['open_tasks'],
        ], $rows);
    }

    /**
     * Not deleted, not archived, and (unless null) owned by or shared with the
     * viewer. Expects the projects table joined as `p`.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function visibleProjects(?int $visibleToUserId): array
    {
        $sql = " AND p.deleted_at IS NULL AND p.status <> 'archived'";

        if ($visibleToUserId === null) {
            return [$sql, []];
        }

        return [
            $sql . ' AND (p.owner_id = :vis_owner OR EXISTS (
                SELECT 1 FROM project_members pm
                WHERE pm.project_id = p.id AND pm.user_id = :vis_member
            ))',
            ['vis_owner' => $visibleToUserId, 'vis_member' => $visibleToUserId],
        ];
    }

    /**
     * @param array<string, mixed> $bindings
     *
     * @return array{items: list<Task>, total: int}
     */
    private function fetchPage(
        string $where,
        array $bindings,
        int $page,
        int $perPage,
        string $sort,
        string $direction,
        bool $undatedLast = false,
    ): array {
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
            '%s %s ORDER BY %s%s %s, t.id %s LIMIT %d OFFSET %d',
            self::SELECT,
            $where,
            // MySQL sorts NULL first, which would bury the next deadline.
            $undatedLast && $sort === 'due_date' ? 't.due_date IS NULL, ' : '',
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
    private function buildFilters(?int $projectId, array $filters): array
    {
        $clauses  = ['t.deleted_at IS NULL'];
        $bindings = [];

        if ($projectId !== null) {
            $clauses[]           = 't.project_id = :project';
            $bindings['project'] = $projectId;
        }

        $search = trim((string) ($filters['search'] ?? ''));

        if ($search !== '') {
            // Same matching as Global Search: the FULLTEXT index for indexed
            // words, LIKE for short words/stopwords - instead of a LIKE
            // '%...%' over title + description for every task in the project.
            // A task key ("TT-12") still matches directly.
            $text = FullTextSearch::condition(
                $search,
                't.title, t.description',
                "CONCAT_WS(' ', t.title, COALESCE(t.description, ''))",
                'list',
            );

            $keyMatch  = "CONCAT(p.code, '-', t.task_number) LIKE :search_key";
            $clauses[] = $text['sql'] === null ? $keyMatch : "({$text['sql']} OR {$keyMatch})";
            $bindings  = $bindings + $text['bindings'] + ['search_key' => '%' . addcslashes($search, '%_\\') . '%'];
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

    public function softDelete(int $id, ?string $deletedAt = null): void
    {
        $this->execute(
            'UPDATE tasks SET deleted_at = COALESCE(:at, NOW()) WHERE id = :id AND deleted_at IS NULL',
            ['at' => $deletedAt, 'id' => $id],
        );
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

    /** Every live card in a column, including completed ones the board hides. */
    public function countInStatus(int $boardStatusId): int
    {
        return (int) $this->fetchColumn(
            'SELECT COUNT(*) FROM tasks WHERE board_status_id = :status AND deleted_at IS NULL',
            ['status' => $boardStatusId],
        );
    }

    /**
     * Bring completed_at in line with a column's "final" flag for every card
     * in it: stamped (if not yet) in a final column, cleared otherwise - for
     * when a column's flag changes, or cards are moved in bulk.
     */
    public function syncCompletionForStatus(int $boardStatusId, bool $final): int
    {
        // In a final column a card is closed: completed_at and a resolution
        // ('done' unless it already had one). Anywhere else it is open.
        return $this->execute(
            $final
                ? "UPDATE tasks SET completed_at = COALESCE(completed_at, NOW()), resolution = COALESCE(resolution, 'done')
                   WHERE board_status_id = :status AND deleted_at IS NULL AND (completed_at IS NULL OR resolution IS NULL)"
                : 'UPDATE tasks SET completed_at = NULL, resolution = NULL
                   WHERE board_status_id = :status AND deleted_at IS NULL AND (completed_at IS NOT NULL OR resolution IS NOT NULL)',
            ['status' => $boardStatusId],
        );
    }

    // ------------------------------------------------------------- subtasks

    /**
     * @return list<Task>
     */
    public function subtasksOf(int $parentId): array
    {
        $rows = $this->fetchAll(
            self::SELECT . ' WHERE t.parent_task_id = :parent AND t.deleted_at IS NULL ORDER BY t.task_number ASC',
            ['parent' => $parentId],
        );

        return array_map(static fn (array $row): Task => Task::fromArray($row), $rows);
    }

    public function hasSubtasks(int $parentId): bool
    {
        return $this->fetchOne(
            'SELECT 1 FROM tasks WHERE parent_task_id = :parent AND deleted_at IS NULL LIMIT 1',
            ['parent' => $parentId],
        ) !== null;
    }

    /**
     * Subtask progress for a set of cards: [parent id => [total, done]],
     * only for cards that have subtasks.
     *
     * @param list<int> $parentIds
     *
     * @return array<int, array{total: int, done: int}>
     */
    public function subtaskCounts(array $parentIds): array
    {
        if ($parentIds === []) {
            return [];
        }

        $placeholders = [];
        $bindings     = [];

        foreach (array_values($parentIds) as $i => $id) {
            $placeholders[]     = ':p' . $i;
            $bindings['p' . $i] = $id;
        }

        $rows = $this->fetchAll(
            'SELECT t.parent_task_id AS parent, COUNT(*) AS total, SUM(bs.is_final = 1) AS done
             FROM tasks t
             INNER JOIN board_statuses bs ON bs.id = t.board_status_id
             WHERE t.deleted_at IS NULL AND t.parent_task_id IN (' . implode(', ', $placeholders) . ')
             GROUP BY t.parent_task_id',
            $bindings,
        );

        $counts = [];

        foreach ($rows as $row) {
            $counts[(int) $row['parent']] = ['total' => (int) $row['total'], 'done' => (int) $row['done']];
        }

        return $counts;
    }

    /** Soft-delete a card's live subtasks, with the given time (see softDeleteForBoard). */
    public function softDeleteSubtasks(int $parentId, string $deletedAt): int
    {
        return $this->execute(
            'UPDATE tasks SET deleted_at = :at WHERE parent_task_id = :parent AND deleted_at IS NULL',
            ['at' => $deletedAt, 'parent' => $parentId],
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
