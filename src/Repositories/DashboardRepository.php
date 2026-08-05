<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * Aggregate reporting queries for the personal dashboard.
 *
 * Unlike the other repositories, nothing here maps to a single-table model —
 * every method returns a plain shape tailored to one widget or chart, so
 * changing what a widget shows never risks the audited/domain models used
 * elsewhere (Task, Project, ActivityLog).
 */
final class DashboardRepository extends AbstractRepository
{
    /**
     * Counts for the three "my work" stat cards, in one pass over the caller's
     * assigned tasks rather than three separate queries.
     *
     * @return array{assigned: int, overdue: int, completed: int}
     */
    public function myTaskCounts(int $userId): array
    {
        $row = $this->fetchOne(
            "SELECT
                SUM(CASE WHEN bs.category <> 'done' THEN 1 ELSE 0 END) AS assigned,
                SUM(CASE WHEN bs.category <> 'done' AND t.due_date IS NOT NULL AND t.due_date < CURDATE() THEN 1 ELSE 0 END) AS overdue,
                SUM(CASE WHEN t.completed_at IS NOT NULL THEN 1 ELSE 0 END) AS completed
             FROM tasks t
             INNER JOIN board_statuses bs ON bs.id = t.board_status_id
             WHERE t.assignee_id = :user AND t.deleted_at IS NULL",
            ['user' => $userId],
        );

        return [
            'assigned'  => (int) ($row['assigned'] ?? 0),
            'overdue'   => (int) ($row['overdue'] ?? 0),
            'completed' => (int) ($row['completed'] ?? 0),
        ];
    }

    /**
     * Non-archived projects the caller owns or belongs to. $visibleToUserId
     * mirrors ProjectPolicy::visibilityScope() — null means "no scoping"
     * (an admin), matching how the project list itself is counted.
     */
    public function projectsCount(?int $visibleToUserId): int
    {
        $clauses  = ["p.deleted_at IS NULL", "p.status <> 'archived'"];
        $bindings = [];

        if ($visibleToUserId !== null) {
            $clauses[]          = '(p.owner_id = :owner OR EXISTS (
                SELECT 1 FROM project_members pm WHERE pm.project_id = p.id AND pm.user_id = :member
            ))';
            $bindings['owner']  = $visibleToUserId;
            $bindings['member'] = $visibleToUserId;
        }

        return (int) $this->fetchColumn(
            'SELECT COUNT(*) FROM projects p WHERE ' . implode(' AND ', $clauses),
            $bindings,
        );
    }

    /**
     * The caller's open (not-done) assigned tasks, grouped by board column —
     * feeds the "My tasks by status" pie chart.
     *
     * @return list<array{name: string, color: string, count: int}>
     */
    public function tasksByStatus(int $userId): array
    {
        $rows = $this->fetchAll(
            "SELECT bs.name, bs.color, COUNT(*) AS count
             FROM tasks t
             INNER JOIN board_statuses bs ON bs.id = t.board_status_id
             WHERE t.assignee_id = :user AND t.deleted_at IS NULL AND bs.category <> 'done'
             GROUP BY bs.id, bs.name, bs.color, bs.position
             ORDER BY bs.position ASC",
            ['user' => $userId],
        );

        return array_map(
            static fn (array $row): array => [
                'name'  => (string) $row['name'],
                'color' => (string) $row['color'],
                'count' => (int) $row['count'],
            ],
            $rows,
        );
    }

    /**
     * The caller's open assigned tasks, grouped by project — feeds the
     * "Tasks by project" bar chart. Capped at 8 bars; a personal workload
     * spread across more projects than that would make the chart unreadable.
     *
     * @return list<array{code: string, name: string, color: string, count: int}>
     */
    public function tasksByProject(int $userId): array
    {
        $rows = $this->fetchAll(
            "SELECT p.code, p.name, p.color, COUNT(*) AS count
             FROM tasks t
             INNER JOIN projects p ON p.id = t.project_id
             INNER JOIN board_statuses bs ON bs.id = t.board_status_id
             WHERE t.assignee_id = :user AND t.deleted_at IS NULL AND bs.category <> 'done'
             GROUP BY p.id, p.code, p.name, p.color
             ORDER BY count DESC, p.name ASC
             LIMIT 8",
            ['user' => $userId],
        );

        return array_map(
            static fn (array $row): array => [
                'code'  => (string) $row['code'],
                'name'  => (string) $row['name'],
                'color' => (string) $row['color'],
                'count' => (int) $row['count'],
            ],
            $rows,
        );
    }

    /**
     * One row per day (only days with at least one completion) over the last
     * $days days — the caller fills the gaps, since "no rows" and "zero" are
     * indistinguishable from SQL alone. Feeds the "Completed" line chart.
     *
     * @return list<array{date: string, count: int}>
     */
    public function completedByDay(int $userId, int $days): array
    {
        $rows = $this->fetchAll(
            sprintf(
                "SELECT DATE(t.completed_at) AS date, COUNT(*) AS count
                 FROM tasks t
                 WHERE t.assignee_id = :user AND t.completed_at IS NOT NULL
                   AND t.completed_at >= DATE_SUB(CURDATE(), INTERVAL %d DAY)
                 GROUP BY DATE(t.completed_at)
                 ORDER BY date ASC",
                $days,
            ),
            ['user' => $userId],
        );

        return array_map(
            static fn (array $row): array => ['date' => (string) $row['date'], 'count' => (int) $row['count']],
            $rows,
        );
    }

    /**
     * The most recent activity across projects visible to the caller (same
     * visibility rule as projectsCount()), independent of the ActivityLog
     * model/repository used for a single task's thread — this is a cross-
     * project feed with its own shape (actor name + project code inline).
     *
     * @return list<array{
     *     id: int, action: string, description: string|null, created_at: string|null,
     *     project: array{code: string, name: string}|null,
     *     actor: array{full_name: string}|null,
     * }>
     */
    public function recentActivity(?int $visibleToUserId, int $limit): array
    {
        $clauses  = [];
        $bindings = [];

        if ($visibleToUserId !== null) {
            $clauses[]          = '(al.project_id IS NULL OR al.project_id IN (
                SELECT p.id FROM projects p
                WHERE p.owner_id = :owner OR EXISTS (
                    SELECT 1 FROM project_members pm WHERE pm.project_id = p.id AND pm.user_id = :member
                )
            ))';
            $bindings['owner']  = $visibleToUserId;
            $bindings['member'] = $visibleToUserId;
        }

        $where = $clauses === [] ? '' : 'WHERE ' . implode(' AND ', $clauses);

        $rows = $this->fetchAll(
            sprintf(
                "SELECT al.id, al.action, al.description, al.created_at,
                        p.code AS project_code, p.name AS project_name,
                        u.uuid AS actor_uuid, u.first_name AS actor_first_name, u.last_name AS actor_last_name
                 FROM activity_logs al
                 LEFT JOIN users u ON u.id = al.user_id
                 LEFT JOIN projects p ON p.id = al.project_id
                 %s
                 ORDER BY al.created_at DESC, al.id DESC
                 LIMIT %d",
                $where,
                $limit,
            ),
            $bindings,
        );

        return array_map(static function (array $row): array {
            return [
                'id'          => (int) $row['id'],
                'action'      => (string) $row['action'],
                'description' => $row['description'],
                'created_at'  => $row['created_at'],
                'project'     => $row['project_code'] !== null
                    ? ['code' => (string) $row['project_code'], 'name' => (string) $row['project_name']]
                    : null,
                'actor'       => $row['actor_uuid'] !== null
                    ? ['full_name' => trim(($row['actor_first_name'] ?? '') . ' ' . ($row['actor_last_name'] ?? ''))]
                    : null,
            ];
        }, $rows);
    }
}
