<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Repositories\DashboardRepository;

/**
 * Assembles the personal dashboard: the caller's own workload (assigned,
 * overdue, completed, projects) plus a recent-activity feed scoped to
 * whatever they can see. There is no dashboard "policy" of its own — every
 * number here is either already scoped to the caller (assignee_id) or reuses
 * ProjectPolicy's existing visibility rule, so nothing new needs guarding.
 */
final class DashboardService extends AbstractService
{
    private const TREND_DAYS = 14;
    private const ACTIVITY_LIMIT = 10;

    public function __construct(
        private readonly DashboardRepository $dashboard,
        private readonly ProjectPolicy $projectPolicy,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(User $actor): array
    {
        $scope  = $this->projectPolicy->visibilityScope($actor);
        $counts = $this->dashboard->myTaskCounts($actor->id);

        return [
            'counts' => $counts + ['projects' => $this->dashboard->projectsCount($scope)],
            'charts' => [
                'tasks_by_status'  => $this->dashboard->tasksByStatus($actor->id),
                'tasks_by_project' => $this->dashboard->tasksByProject($actor->id),
                'completed_trend'  => $this->fillTrend(
                    $this->dashboard->completedByDay($actor->id, self::TREND_DAYS - 1),
                    self::TREND_DAYS,
                ),
            ],
            'recent_activity' => $this->dashboard->recentActivity($scope, self::ACTIVITY_LIMIT),
        ];
    }

    /**
     * Turns "only the days that had a completion" into one entry per day
     * (oldest first) so the line chart never has to special-case gaps.
     *
     * @param list<array{date: string, count: int}> $rows
     *
     * @return list<array{date: string, count: int}>
     */
    private function fillTrend(array $rows, int $days): array
    {
        $byDate = [];

        foreach ($rows as $row) {
            $byDate[$row['date']] = $row['count'];
        }

        $result = [];

        for ($i = $days - 1; $i >= 0; $i--) {
            $date     = date('Y-m-d', strtotime("-{$i} days"));
            $result[] = ['date' => $date, 'count' => $byDate[$date] ?? 0];
        }

        return $result;
    }
}
