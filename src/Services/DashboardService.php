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
 * The optional project/priority/days filters (see DashboardController) are
 * additive on top of those existing scopes, never a substitute for them —
 * see DashboardRepository's class docblock.
 */
final class DashboardService extends AbstractService
{
    private const DEFAULT_TREND_DAYS = 14;
    /** @var list<int> The only values the trend-window picker offers. */
    private const ALLOWED_TREND_DAYS = [7, 14, 30, 90];
    private const ACTIVITY_LIMIT = 10;

    public function __construct(
        private readonly DashboardRepository $dashboard,
        private readonly ProjectPolicy $projectPolicy,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(User $actor, ?int $projectId = null, ?int $days = null, ?int $priorityId = null): array
    {
        $scope = $this->projectPolicy->visibilityScope($actor);
        $days  = in_array($days, self::ALLOWED_TREND_DAYS, true) ? $days : self::DEFAULT_TREND_DAYS;

        $counts = $this->dashboard->myTaskCounts($actor->id, $projectId, $priorityId);

        return [
            'counts' => $counts + ['projects' => $this->dashboard->projectsCount($scope)],
            'charts' => [
                'tasks_by_status'  => $this->dashboard->tasksByStatus($actor->id, $projectId, $priorityId),
                'tasks_by_project' => $this->dashboard->tasksByProject($actor->id, $projectId, $priorityId),
                'completed_trend'  => $this->fillTrend(
                    $this->dashboard->completedByDay($actor->id, $days - 1, $projectId, $priorityId),
                    $days,
                ),
            ],
            'recent_activity' => $this->dashboard->recentActivity($scope, self::ACTIVITY_LIMIT, $projectId),
            'filters'         => ['days' => $days],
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
