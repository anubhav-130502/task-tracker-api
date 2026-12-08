<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ForbiddenException;
use App\Exceptions\ValidationException;
use App\Helpers\Paginator;
use App\Helpers\UserClock;
use App\Models\Role;
use App\Models\User;
use App\Repositories\ReportRepository;

/**
 * The five reports on the Reports page. No dedicated policy class: Project
 * Progress/Completed/Pending/Overdue all reuse ProjectPolicy's existing
 * visibility rule (a report row can only ever come from a project the
 * caller may already see), and Employee Workload is gated the same way the
 * /users route itself is — see isWorkloadAllowed().
 */
final class ReportService extends AbstractService
{
    /** @var list<string> */
    public const TASK_REPORTS = ['completed-tasks', 'pending-tasks', 'overdue-tasks'];

    public function __construct(
        private readonly ReportRepository $reports,
        private readonly ProjectPolicy $projectPolicy,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function projectProgress(User $actor): array
    {
        return $this->reports->projectProgress($this->projectPolicy->visibilityScope($actor), UserClock::today($actor));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function employeeWorkload(User $actor): array
    {
        $this->assertWorkloadAllowed($actor);

        return $this->reports->employeeWorkload(UserClock::today($actor));
    }

    /**
     * The three task-list reports (Completed/Pending/Overdue) share one
     * entry point — $type picks the status condition (see
     * ReportRepository::tasksReport), everything else about paginating and
     * scoping the result is identical.
     *
     * @return array{items: list<array<string, mixed>>, pagination: array<string, int|null>}
     */
    public function taskReport(
        User $actor,
        string $type,
        ?int $projectId,
        int $page,
        int $perPage,
        ?string $sort = null,
        string $direction = 'asc',
    ): array {
        if (!in_array($type, self::TASK_REPORTS, true)) {
            throw new ValidationException(
                [['field' => 'type', 'message' => 'Unknown report type.']],
                'The given data was invalid.',
            );
        }

        $scope  = $this->projectPolicy->visibilityScope($actor);
        $result = $this->taskRows($type, $scope, UserClock::today($actor), $projectId, $page, $perPage, $sort, $direction);

        return Paginator::result($result['items'], $result['total'], $page, $perPage);
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    private function taskRows(
        string $type,
        ?int $scope,
        string $today,
        ?int $projectId,
        int $page,
        int $perPage,
        ?string $sort,
        string $direction,
    ): array {
        return match ($type) {
            'completed-tasks' => $this->reports->completedTasks($scope, $projectId, $page, $perPage, $sort, $direction),
            'pending-tasks'   => $this->reports->pendingTasks($scope, $projectId, $page, $perPage, $sort, $direction),
            'overdue-tasks'   => $this->reports->overdueTasks($scope, $today, $projectId, $page, $perPage, $sort, $direction),
            default           => throw new ValidationException(
                [['field' => 'type', 'message' => 'Unknown report type.']],
                'The given data was invalid.',
            ),
        };
    }

    /**
     * Flattens any of the five reports into a generic (title, headers, rows)
     * table — what ExportService turns into a CSV/XLSX/PDF. Always the FULL
     * result set (perPage: 0 — see ReportRepository), since an export must
     * cover everything the report matched, not just the page on screen.
     *
     * @return array{title: string, headers: list<string>, rows: list<list<string|int|null>>}
     */
    public function table(User $actor, string $type, ?int $projectId): array
    {
        if ($type === 'project-progress') {
            $rows = $this->projectProgress($actor);

            return [
                'title'   => 'Project Progress',
                'headers' => ['Code', 'Project', 'Status', 'Total', 'Completed', 'In Progress', 'To Do', 'Overdue', '% Complete'],
                'rows'    => array_map(static fn (array $r): array => [
                    $r['code'], $r['name'], $r['status'], $r['total_tasks'], $r['completed_tasks'],
                    $r['in_progress_tasks'], $r['todo_tasks'], $r['overdue_tasks'], $r['percent_complete'] . '%',
                ], $rows),
            ];
        }

        if ($type === 'employee-workload') {
            $rows = $this->employeeWorkload($actor);

            return [
                'title'   => 'Employee Workload',
                'headers' => ['Name', 'Email', 'Role', 'Assigned (open)', 'In Progress', 'Completed', 'Overdue'],
                'rows'    => array_map(static fn (array $r): array => [
                    $r['full_name'], $r['email'], $r['role_name'],
                    $r['assigned_count'], $r['in_progress_count'], $r['completed_count'], $r['overdue_count'],
                ], $rows),
            ];
        }

        if (in_array($type, self::TASK_REPORTS, true)) {
            $scope = $this->projectPolicy->visibilityScope($actor);
            $rows  = $this->taskRows($type, $scope, UserClock::today($actor), $projectId, 1, 0, null, 'asc')['items'];

            return [
                'title'   => self::taskReportTitle($type),
                'headers' => ['Key', 'Title', 'Project', 'Status', 'Priority', 'Assignee', 'Due Date', 'Completed At'],
                'rows'    => array_map(static fn (array $r): array => [
                    $r['task_key'], $r['title'], $r['project_name'], $r['status_name'], $r['priority_name'],
                    $r['assignee_name'] ?? 'Unassigned', $r['due_date'] ?? '—', $r['completed_at'] ?? '—',
                ], $rows),
            ];
        }

        throw new ValidationException(
            [['field' => 'type', 'message' => 'Unknown report type.']],
            'The given data was invalid.',
        );
    }

    private static function taskReportTitle(string $type): string
    {
        return match ($type) {
            'completed-tasks' => 'Completed Tasks',
            'pending-tasks'   => 'Pending Tasks',
            'overdue-tasks'   => 'Overdue Tasks',
            default           => 'Tasks',
        };
    }

    /**
     * Mirrors the RoleMiddleware::allow('admin', 'manager') gate on GET
     * /api/v1/users — workload is per-employee data, so it needs the same
     * permission as browsing the user list itself.
     */
    private function assertWorkloadAllowed(User $actor): void
    {
        if (!$this->isWorkloadAllowed($actor)) {
            throw new ForbiddenException('You do not have permission to view employee workload.');
        }
    }

    private function isWorkloadAllowed(User $actor): bool
    {
        return $actor->hasRole(Role::ADMIN) || $this->projectPolicy->hasGlobal($actor, 'reports.workload');
    }
}
