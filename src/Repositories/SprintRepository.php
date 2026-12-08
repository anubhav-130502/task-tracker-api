<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * Sprints of scrum boards (see migration 033) and the point totals the
 * backlog, burndown and velocity are built from. Points only count on
 * top-level issues: a subtask's work is part of its parent's estimate.
 */
final class SprintRepository extends AbstractRepository
{
    private const COLUMNS = 'id, board_id, name, goal, state, start_date, end_date, started_at, completed_at,
                             committed_points, completed_points, incomplete_points, created_at';

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        return $this->fetchOne('SELECT ' . self::COLUMNS . ' FROM sprints WHERE id = :id', ['id' => $id]);
    }

    /**
     * Planned and active sprints of a board, active first, then in creation order.
     *
     * @return list<array<string, mixed>>
     */
    public function openForBoard(int $boardId): array
    {
        return $this->fetchAll(
            'SELECT ' . self::COLUMNS . " FROM sprints WHERE board_id = :board AND state <> 'closed'
             ORDER BY (state = 'active') DESC, id ASC",
            ['board' => $boardId],
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function activeForBoard(int $boardId): ?array
    {
        return $this->fetchOne(
            'SELECT ' . self::COLUMNS . " FROM sprints WHERE board_id = :board AND state = 'active' LIMIT 1",
            ['board' => $boardId],
        );
    }

    /**
     * The most recently completed sprints, oldest first (for velocity).
     *
     * @return list<array<string, mixed>>
     */
    public function recentlyClosed(int $boardId, int $limit): array
    {
        $rows = $this->fetchAll(
            'SELECT ' . self::COLUMNS . " FROM sprints WHERE board_id = :board AND state = 'closed'
             ORDER BY completed_at DESC, id DESC LIMIT " . max(1, $limit),
            ['board' => $boardId],
        );

        return array_reverse($rows);
    }

    public function countForBoard(int $boardId): int
    {
        return (int) $this->fetchColumn('SELECT COUNT(*) FROM sprints WHERE board_id = :board', ['board' => $boardId]);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public function create(array $attributes): int
    {
        return $this->insert('sprints', $attributes);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public function update(int $id, array $attributes): void
    {
        if ($attributes === []) {
            return;
        }

        $set = implode(', ', array_map(static fn (string $c): string => "{$c} = :{$c}", array_keys($attributes)));
        $this->execute("UPDATE sprints SET {$set} WHERE id = :id", $attributes + ['id' => $id]);
    }

    public function delete(int $id): void
    {
        // The issues go back to the backlog (fk_tasks_sprint is SET NULL).
        $this->execute('DELETE FROM sprints WHERE id = :id', ['id' => $id]);
    }

    /**
     * Issue and point totals per sprint.
     *
     * @param list<int> $sprintIds
     *
     * closed_points covers every resolution; done_points only "done".
     *
     * @return array<int, array{issues: int, done_issues: int, points: float, done_points: float, closed_points: float, unestimated: int}>
     */
    public function totals(array $sprintIds): array
    {
        if ($sprintIds === []) {
            return [];
        }

        $in = implode(', ', array_map('intval', $sprintIds));
        $rows = $this->fetchAll(
            "SELECT sprint_id,
                    COUNT(*) AS issues,
                    SUM(resolution IS NOT NULL) AS done_issues,
                    COALESCE(SUM(story_points), 0) AS points,
                    COALESCE(SUM(CASE WHEN resolution = 'done' THEN story_points END), 0) AS done_points,
                    COALESCE(SUM(CASE WHEN resolution IS NOT NULL THEN story_points END), 0) AS closed_points,
                    SUM(story_points IS NULL) AS unestimated
             FROM tasks
             WHERE sprint_id IN ({$in}) AND parent_task_id IS NULL AND deleted_at IS NULL
             GROUP BY sprint_id",
        );

        $totals = [];

        foreach ($rows as $row) {
            $totals[(int) $row['sprint_id']] = [
                'issues'      => (int) $row['issues'],
                'done_issues' => (int) $row['done_issues'],
                'points'      => (float) $row['points'],
                'done_points' => (float) $row['done_points'],
                'closed_points' => (float) $row['closed_points'],
                'unestimated' => (int) $row['unestimated'],
            ];
        }

        return $totals;
    }

    /**
     * When each estimated issue of the sprint was resolved as done (for burndown).
     *
     * @return list<array{points: float, completed_at: string}>
     */
    public function doneTimeline(int $sprintId): array
    {
        $rows = $this->fetchAll(
            "SELECT story_points, completed_at FROM tasks
             WHERE sprint_id = :sprint AND parent_task_id IS NULL AND deleted_at IS NULL
               AND resolution = 'done' AND story_points IS NOT NULL AND completed_at IS NOT NULL
             ORDER BY completed_at ASC",
            ['sprint' => $sprintId],
        );

        return array_map(static fn (array $r): array => ['points' => (float) $r['story_points'], 'completed_at' => (string) $r['completed_at']], $rows);
    }

    /**
     * Move a sprint's unfinished work (subtasks included) elsewhere.
     *
     * @return int How many tasks moved.
     */
    public function moveOpenIssues(int $sprintId, ?int $targetSprintId): int
    {
        return $this->execute(
            'UPDATE tasks SET sprint_id = :target WHERE sprint_id = :sprint AND resolution IS NULL AND deleted_at IS NULL',
            ['target' => $targetSprintId, 'sprint' => $sprintId],
        );
    }

    /**
     * Epics of a project with how far along their issues are.
     *
     * @return list<array<string, mixed>>
     */
    public function epicsOf(int $projectId): array
    {
        return $this->fetchAll(
            "SELECT e.id, e.task_number, e.title, e.resolution, p.code AS project_code,
                    COUNT(c.id) AS issues,
                    COALESCE(SUM(c.resolution IS NOT NULL), 0) AS done_issues,
                    COALESCE(SUM(c.story_points), 0) AS points,
                    COALESCE(SUM(CASE WHEN c.resolution = 'done' THEN c.story_points END), 0) AS done_points
             FROM tasks e
             INNER JOIN projects p ON p.id = e.project_id
             LEFT JOIN tasks c ON c.epic_id = e.id AND c.deleted_at IS NULL
             WHERE e.project_id = :project AND e.type = 'epic' AND e.deleted_at IS NULL
             GROUP BY e.id, e.task_number, e.title, e.resolution, p.code
             ORDER BY (e.resolution IS NOT NULL) ASC, e.id ASC",
            ['project' => $projectId],
        );
    }
}
