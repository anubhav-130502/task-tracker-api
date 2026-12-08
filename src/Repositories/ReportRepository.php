<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * Read path for every report on the Reports page. Like SearchRepository and
 * DashboardRepository, every method returns a plain array shape tailored to
 * one report rather than a domain model — a report row is a projection for
 * display/export, not a thing the app mutates.
 *
 * $perPage = 0 means "no LIMIT" — ReportService uses this for an export,
 * which must cover every matching row, not just the page currently on screen.
 */
final class ReportRepository extends AbstractRepository
{
    /**
     * One row per project visible to the caller: task counts by column
     * state (completed = resolution 'done'; open cards by column category) plus how many are overdue. LEFT JOINs (not INNER) so a
     * brand-new project with zero tasks still gets a 0%-progress row rather
     * than being silently absent from the report.
     *
     * @return list<array<string, mixed>>
     */
    public function projectProgress(?int $visibleToUserId, string $today): array
    {
        [$visWhere, $bindings] = $this->visibilityClause('p', $visibleToUserId);
        $bindings['today']     = $today;

        $rows = $this->fetchAll(
            "SELECT p.id, p.code, p.name, p.color, p.status,
                    COUNT(t.id) AS total_tasks,
                    SUM(CASE WHEN t.resolution = 'done' THEN 1 ELSE 0 END) AS completed_tasks,
                    SUM(CASE WHEN t.resolution IS NOT NULL AND t.resolution <> 'done' THEN 1 ELSE 0 END) AS dropped_tasks,
                    SUM(CASE WHEN t.id IS NOT NULL AND t.resolution IS NULL AND bs.category = 'in_progress' THEN 1 ELSE 0 END) AS in_progress_tasks,
                    SUM(CASE WHEN t.id IS NOT NULL AND t.resolution IS NULL AND bs.category <> 'in_progress' THEN 1 ELSE 0 END) AS todo_tasks,
                    SUM(CASE WHEN t.resolution IS NULL AND t.due_date IS NOT NULL AND t.due_date < :today
                              THEN 1 ELSE 0 END) AS overdue_tasks
             FROM projects p
             LEFT JOIN tasks t ON t.project_id = p.id AND t.deleted_at IS NULL
             LEFT JOIN board_statuses bs ON bs.id = t.board_status_id
             WHERE p.deleted_at IS NULL {$visWhere}
             GROUP BY p.id, p.code, p.name, p.color, p.status
             ORDER BY p.name ASC",
            $bindings,
        );

        return array_map(static function (array $row): array {
            $total     = (int) $row['total_tasks'];
            $completed = (int) $row['completed_tasks'];
            // Closed as won't do / duplicate / cannot reproduce: not work
            // that was delivered, and not work that is still to do either -
            // left out of the percentage both ways.
            $dropped   = (int) $row['dropped_tasks'];
            $countable = $total - $dropped;

            return [
                'id'                => (int) $row['id'],
                'code'              => (string) $row['code'],
                'name'              => (string) $row['name'],
                'color'             => (string) $row['color'],
                'status'            => (string) $row['status'],
                'total_tasks'       => $total,
                'completed_tasks'   => $completed,
                'in_progress_tasks' => (int) $row['in_progress_tasks'],
                'todo_tasks'        => (int) $row['todo_tasks'],
                'overdue_tasks'     => (int) $row['overdue_tasks'],
                'closed_other_tasks' => $dropped,
                'percent_complete'  => $countable <= 0 ? 0 : (int) round(($completed / $countable) * 100),
            ];
        }, $rows);
    }

    /**
     * One row per active user: how much is on their plate right now, broken
     * down the same way as the Dashboard's "my tasks" widgets, just for
     * every teammate at once instead of only the caller.
     *
     * @return list<array<string, mixed>>
     */
    public function employeeWorkload(string $today): array
    {
        $rows = $this->fetchAll(
            "SELECT u.id, u.uuid, u.first_name, u.last_name, u.email,
                    r.name AS role_name, r.slug AS role_slug,
                    SUM(CASE WHEN t.id IS NOT NULL AND t.resolution IS NULL THEN 1 ELSE 0 END) AS assigned_count,
                    SUM(CASE WHEN t.resolution IS NULL AND bs.category = 'in_progress' THEN 1 ELSE 0 END) AS in_progress_count,
                    SUM(CASE WHEN t.resolution = 'done' THEN 1 ELSE 0 END) AS completed_count,
                    SUM(CASE WHEN t.resolution IS NULL AND t.due_date IS NOT NULL AND t.due_date < :today
                              THEN 1 ELSE 0 END) AS overdue_count
             FROM users u
             INNER JOIN roles r ON r.id = u.role_id
             LEFT JOIN tasks t ON t.assignee_id = u.id AND t.deleted_at IS NULL
             LEFT JOIN board_statuses bs ON bs.id = t.board_status_id
             WHERE u.deleted_at IS NULL
             GROUP BY u.id, u.uuid, u.first_name, u.last_name, u.email, r.name, r.slug
             ORDER BY assigned_count DESC, u.first_name ASC",
            ['today' => $today],
        );

        return array_map(static fn (array $row): array => [
            'id'                => (int) $row['id'],
            'uuid'              => (string) $row['uuid'],
            'full_name'         => trim($row['first_name'] . ' ' . $row['last_name']),
            'email'             => (string) $row['email'],
            'role_name'         => (string) $row['role_name'],
            'role_slug'         => (string) $row['role_slug'],
            'assigned_count'    => (int) $row['assigned_count'],
            'in_progress_count' => (int) $row['in_progress_count'],
            'completed_count'   => (int) $row['completed_count'],
            'overdue_count'     => (int) $row['overdue_count'],
        ], $rows);
    }

    /**
     * Maps the client's `sort` value (see ReportRequestValidator) to a real
     * SQL expression - never interpolate the client's own string, whitelist
     * through this instead.
     *
     * @var array<string, string>
     */
    private const SORTABLE = [
        'key'       => 't.task_number',
        'title'     => 't.title',
        'project'   => 'p.name',
        'status'    => 'bs.name',
        'priority'  => 'pr.level',
        'assignee'  => 'au.first_name, au.last_name',
        'due'       => 't.due_date',
        'completed' => 't.completed_at',
    ];

    /**
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function completedTasks(
        ?int $visibleToUserId,
        ?int $projectId,
        int $page,
        int $perPage,
        ?string $sort = null,
        string $direction = 'asc',
    ): array {
        return $this->tasksReport(
            statusCondition: "t.resolution = 'done'",
            defaultOrderBy: 't.completed_at DESC, t.id DESC',
            visibleToUserId: $visibleToUserId,
            projectId: $projectId,
            page: $page,
            perPage: $perPage,
            sort: $sort,
            direction: $direction,
        );
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function pendingTasks(
        ?int $visibleToUserId,
        ?int $projectId,
        int $page,
        int $perPage,
        ?string $sort = null,
        string $direction = 'asc',
    ): array {
        return $this->tasksReport(
            statusCondition: 't.resolution IS NULL',
            defaultOrderBy: 't.due_date IS NULL, t.due_date ASC, t.id DESC',
            visibleToUserId: $visibleToUserId,
            projectId: $projectId,
            page: $page,
            perPage: $perPage,
            sort: $sort,
            direction: $direction,
        );
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function overdueTasks(
        ?int $visibleToUserId,
        string $today,
        ?int $projectId,
        int $page,
        int $perPage,
        ?string $sort = null,
        string $direction = 'asc',
    ): array {
        return $this->tasksReport(
            statusCondition: 't.resolution IS NULL AND t.due_date IS NOT NULL AND t.due_date < :today',
            defaultOrderBy: 't.due_date ASC, t.id DESC',
            visibleToUserId: $visibleToUserId,
            projectId: $projectId,
            page: $page,
            perPage: $perPage,
            sort: $sort,
            direction: $direction,
            extraBindings: ['today' => $today],
        );
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    private function tasksReport(
        string $statusCondition,
        string $defaultOrderBy,
        ?int $visibleToUserId,
        ?int $projectId,
        int $page,
        int $perPage,
        ?string $sort,
        string $direction,
        array $extraBindings = [],
    ): array {
        // No client sort chosen: keep each report's own natural order (most
        // recently completed first, soonest-due first, ...) exactly as
        // before this was ever sortable. Chosen: order strictly by that one
        // column, "t.id DESC" as a stable tie-breaker so equal values don't
        // visibly reshuffle between pages.
        $orderBy = $defaultOrderBy;

        if ($sort !== null && isset(self::SORTABLE[$sort])) {
            $direction = strtolower($direction) === 'desc' ? 'DESC' : 'ASC';
            $orderBy   = self::SORTABLE[$sort] . " {$direction}, t.id DESC";
        }

        [$visWhere, $bindings] = $this->visibilityClause('p', $visibleToUserId);
        $bindings += $extraBindings;

        $where = "t.deleted_at IS NULL {$visWhere} AND ({$statusCondition})";

        if ($projectId !== null) {
            $where .= ' AND t.project_id = :project_id';
            $bindings['project_id'] = $projectId;
        }

        $total = (int) $this->fetchColumn(
            "SELECT COUNT(*)
             FROM tasks t
             INNER JOIN projects p ON p.id = t.project_id
             INNER JOIN board_statuses bs ON bs.id = t.board_status_id
             WHERE {$where}",
            $bindings,
        );

        $limitClause = $perPage > 0 ? sprintf('LIMIT %d OFFSET %d', $perPage, ($page - 1) * $perPage) : '';

        $rows = $this->fetchAll(
            sprintf(
                "SELECT t.id, t.task_number, t.title, t.type, t.due_date, t.completed_at,
                        p.code AS project_code, p.name AS project_name,
                        pr.name AS priority_name, pr.color AS priority_color,
                        bs.name AS status_name, bs.color AS status_color,
                        au.first_name AS assignee_first_name, au.last_name AS assignee_last_name
                 FROM tasks t
                 INNER JOIN projects p ON p.id = t.project_id
                 INNER JOIN priorities pr ON pr.id = t.priority_id
                 INNER JOIN board_statuses bs ON bs.id = t.board_status_id
                 LEFT JOIN users au ON au.id = t.assignee_id
                 WHERE %s
                 ORDER BY %s
                 %s",
                $where,
                $orderBy,
                $limitClause,
            ),
            $bindings,
        );

        return [
            'items' => array_map(static function (array $row): array {
                $assignee = $row['assignee_first_name'] !== null
                    ? trim($row['assignee_first_name'] . ' ' . $row['assignee_last_name'])
                    : null;

                return [
                    'id'             => (int) $row['id'],
                    'task_key'       => $row['project_code'] . '-' . $row['task_number'],
                    'title'          => (string) $row['title'],
                    'type'           => (string) $row['type'],
                    'project_code'   => (string) $row['project_code'],
                    'project_name'   => (string) $row['project_name'],
                    'priority_name'  => (string) $row['priority_name'],
                    'priority_color' => (string) $row['priority_color'],
                    'status_name'    => (string) $row['status_name'],
                    'status_color'   => (string) $row['status_color'],
                    'assignee_name'  => $assignee,
                    'due_date'       => $row['due_date'],
                    'completed_at'   => $row['completed_at'],
                ];
            }, $rows),
            'total' => $total,
        ];
    }

    // ------------------------------------------------------------- helpers

    /**
     * Same shape as DashboardRepository/SearchRepository's visibility clause:
     * null means "no scoping" (an admin), otherwise the row must belong to a
     * project the caller owns or is a member of.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function visibilityClause(string $projectAlias, ?int $visibleToUserId): array
    {
        if ($visibleToUserId === null) {
            return ['', []];
        }

        return [
            " AND ({$projectAlias}.owner_id = :vis_owner OR EXISTS (
                SELECT 1 FROM project_members pm
                WHERE pm.project_id = {$projectAlias}.id AND pm.user_id = :vis_member
            ))",
            ['vis_owner' => $visibleToUserId, 'vis_member' => $visibleToUserId],
        ];
    }
}
