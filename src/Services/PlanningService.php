<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationException;
use App\Models\Board;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Repositories\ActivityLogRepository;
use App\Repositories\BoardRepository;
use App\Repositories\ProjectMemberRepository;
use App\Repositories\ProjectRepository;
use App\Repositories\SprintRepository;
use App\Repositories\TaskRepository;
use DateTimeImmutable;
use Psr\Log\LoggerInterface;

/**
 * Sprints, the backlog, and the charts built from them (burndown, velocity),
 * plus the project's epics.
 *
 * Sprints belong to scrum boards. Running them (create, edit, start,
 * complete, delete) is board administration, so it needs the same rights as
 * editing the board; planning an issue into a sprint is an edit of that issue
 * (PATCH /tasks/{id} with sprint_id, see TaskService).
 */
final class PlanningService extends AbstractService
{
    /** How many closed sprints velocity looks back over. */
    public const VELOCITY_SPRINTS = 7;

    public function __construct(
        private readonly SprintRepository $sprints,
        private readonly TaskRepository $tasks,
        private readonly BoardRepository $boards,
        private readonly ProjectRepository $projects,
        private readonly ProjectMemberRepository $projectMembers,
        private readonly ActivityLogRepository $activityLogs,
        private readonly BoardPolicy $policy,
        private readonly LoggerInterface $logger,
    ) {
    }

    // ----------------------------------------------------------- reading

    /**
     * Everything the backlog screen shows: the board's unfinished sprints
     * with their issues, the unplanned issues, and the project's epics.
     *
     * @return array<string, mixed>
     */
    public function backlog(User $actor, int $boardId): array
    {
        [$board, $project] = $this->authorize($actor, $boardId, 'view');

        $sprints = $this->sprints->openForBoard($board->id);
        $totals  = $this->sprints->totals(array_map(static fn (array $s): int => (int) $s['id'], $sprints));

        return [
            'board_type' => $board->type,
            'sprints'    => array_map(
                fn (array $sprint): array => $this->present($sprint, $totals[(int) $sprint['id']] ?? null) + [
                    'issues' => self::issues($this->tasks->sprintIssues((int) $sprint['id'])),
                ],
                $sprints,
            ),
            'backlog'    => self::issues($this->tasks->backlogOf($board->id)),
            'epics'      => $this->presentEpics($project->id),
        ];
    }

    /**
     * The board's unfinished sprints (running first) with their totals,
     * without their issues - for sprint pickers.
     *
     * @return list<array<string, mixed>>
     */
    public function openSprints(User $actor, int $boardId): array
    {
        [$board] = $this->authorize($actor, $boardId, 'view');

        $sprints = $this->sprints->openForBoard($board->id);
        $totals  = $this->sprints->totals(array_map(static fn (array $s): int => (int) $s['id'], $sprints));

        return array_map(fn (array $s): array => $this->present($s, $totals[(int) $s['id']] ?? null), $sprints);
    }

    /**
     * The active sprint of a board with its totals, or null - for the
     * scrum board's header.
     *
     * @return array<string, mixed>|null
     */
    public function activeSprint(int $boardId): ?array
    {
        $sprint = $this->sprints->activeForBoard($boardId);

        if ($sprint === null) {
            return null;
        }

        return $this->present($sprint, $this->sprints->totals([(int) $sprint['id']])[(int) $sprint['id']] ?? null);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function epics(User $actor, int $projectId): array
    {
        $project = $this->requireProject($projectId);
        $this->policy->assertCanView($actor, $project, $this->roleOf($project, $actor));

        return $this->presentEpics($project->id);
    }

    /**
     * Burndown of one sprint: story points still to do at the end of each
     * day, next to the ideal straight line from what was committed to zero.
     *
     * Remaining = the sprint's scope (its points, less issues closed as
     * anything but done) minus what was resolved as done by that day. Days
     * still to come have no remaining value.
     *
     * @return array<string, mixed>
     */
    public function report(User $actor, int $sprintId): array
    {
        $sprint = $this->requireSprint($sprintId);
        $this->authorize($actor, (int) $sprint['board_id'], 'view');

        if ($sprint['state'] === 'planned' || $sprint['start_date'] === null || $sprint['end_date'] === null) {
            throw self::invalid('sprint', 'A sprint has a burndown once it has started.');
        }

        $totals = $this->sprints->totals([$sprintId])[$sprintId] ?? ['points' => 0.0, 'done_points' => 0.0, 'closed_points' => 0.0];

        if ($sprint['state'] === 'closed') {
            // Unfinished issues moved on when it closed; their points were recorded.
            $scope = (float) $sprint['completed_points'] + (float) $sprint['incomplete_points'];
        } else {
            $scope = $totals['points'] - ($totals['closed_points'] - $totals['done_points']);
        }

        $committed = $sprint['committed_points'] !== null ? (float) $sprint['committed_points'] : $scope;
        $timeline  = $this->sprints->doneTimeline($sprintId);

        $start = new DateTimeImmutable((string) $sprint['start_date']);
        $end   = new DateTimeImmutable((string) $sprint['end_date']);
        $today = new DateTimeImmutable(gmdate('Y-m-d'));
        $last  = $sprint['state'] === 'closed' ? new DateTimeImmutable(substr((string) $sprint['completed_at'], 0, 10)) : $today;
        $spanDays = max(1, (int) $start->diff($end)->days);

        $days = [];

        for ($day = $start, $i = 0; $day <= $end || $day <= $last; $day = $day->modify('+1 day'), $i++) {
            $key  = $day->format('Y-m-d');
            $done = 0.0;

            foreach ($timeline as $entry) {
                if (substr($entry['completed_at'], 0, 10) <= $key) {
                    $done += $entry['points'];
                }
            }

            $days[] = [
                'date'      => $key,
                'remaining' => $day > $last ? null : max(0.0, round($scope - $done, 1)),
                'ideal'     => $day > $end ? null : round(max(0.0, $committed * (1 - $i / $spanDays)), 1),
            ];

            if ($i > 370) {
                break; // a runaway range would be a data error, not a sprint
            }
        }

        return [
            'sprint'    => $this->present($sprint, $totals + ['issues' => 0, 'done_issues' => 0, 'unestimated' => 0]),
            'committed' => $committed,
            'scope'     => round($scope, 1),
            'days'      => $days,
        ];
    }

    /**
     * Committed vs completed points of the board's recent sprints.
     *
     * @return array{sprints: list<array<string, mixed>>, average: float|null}
     */
    public function velocity(User $actor, int $boardId): array
    {
        [$board] = $this->authorize($actor, $boardId, 'view');

        $rows = array_map(static fn (array $s): array => [
            'id'        => (int) $s['id'],
            'name'      => (string) $s['name'],
            'committed' => (float) ($s['committed_points'] ?? 0),
            'completed' => (float) ($s['completed_points'] ?? 0),
            'end_date'  => $s['end_date'],
        ], $this->sprints->recentlyClosed($board->id, self::VELOCITY_SPRINTS));

        return [
            'sprints' => $rows,
            'average' => $rows === [] ? null : round(array_sum(array_column($rows, 'completed')) / count($rows), 1),
        ];
    }

    // ----------------------------------------------------------- writing

    /**
     * @param array<string, mixed> $data Validated by SprintRequestValidator.
     *
     * @return array<string, mixed>
     */
    public function create(User $actor, int $boardId, array $data): array
    {
        [$board, $project] = $this->authorize($actor, $boardId, 'update');

        if ($board->type !== Board::TYPE_SCRUM) {
            throw self::invalid('board', 'Sprints are for scrum boards. Create a scrum board to plan in sprints.');
        }

        [$start, $end] = self::dates($data['start_date'] ?? null, $data['end_date'] ?? null);

        $name = trim((string) ($data['name'] ?? ''));

        $id = $this->sprints->create([
            'board_id'   => $board->id,
            'name'       => $name !== '' ? $name : sprintf('%s Sprint %d', $project->code, $this->sprints->countForBoard($board->id) + 1),
            'goal'       => self::nullable($data['goal'] ?? null),
            'start_date' => $start,
            'end_date'   => $end,
            'created_by' => $actor->id,
        ]);

        return $this->present($this->requireSprint($id), null);
    }

    /**
     * Rename, change the goal or the dates. A finished sprint keeps its dates.
     *
     * @param array<string, mixed> $data Validated by SprintRequestValidator.
     *
     * @return array<string, mixed>
     */
    public function update(User $actor, int $sprintId, array $data): array
    {
        $sprint = $this->requireSprint($sprintId);
        $this->authorize($actor, (int) $sprint['board_id'], 'update');

        $attributes = [];

        if (array_key_exists('name', $data)) {
            $name = trim((string) $data['name']);

            if ($name === '') {
                throw self::invalid('name', 'A sprint needs a name.');
            }

            $attributes['name'] = $name;
        }

        if (array_key_exists('goal', $data)) {
            $attributes['goal'] = self::nullable($data['goal']);
        }

        if (array_key_exists('start_date', $data) || array_key_exists('end_date', $data)) {
            if ($sprint['state'] === 'closed') {
                throw self::invalid('start_date', 'A completed sprint keeps its dates.');
            }

            [$start, $end] = self::dates(
                array_key_exists('start_date', $data) ? $data['start_date'] : $sprint['start_date'],
                array_key_exists('end_date', $data) ? $data['end_date'] : $sprint['end_date'],
                $sprint['state'] === 'active',
            );

            $attributes += ['start_date' => $start, 'end_date' => $end];
        }

        $this->sprints->update($sprintId, $attributes);

        return $this->present($this->requireSprint($sprintId), null);
    }

    /**
     * Start a planned sprint. One sprint per board runs at a time, and it
     * must have work in it; its points at this moment are what was committed.
     *
     * @param array<string, mixed> $data Validated by SprintRequestValidator.
     *
     * @return array<string, mixed>
     */
    public function start(User $actor, int $sprintId, array $data): array
    {
        $sprint = $this->requireSprint($sprintId);
        [$board, $project] = $this->authorize($actor, (int) $sprint['board_id'], 'update');

        if ($sprint['state'] !== 'planned') {
            throw self::invalid('sprint', sprintf('%s has already been started.', $sprint['name']));
        }

        $active = $this->sprints->activeForBoard($board->id);

        if ($active !== null) {
            throw self::invalid('sprint', sprintf('%s is still running. Complete it before starting another.', $active['name']));
        }

        $totals = $this->sprints->totals([$sprintId])[$sprintId] ?? null;

        if ($totals === null || $totals['issues'] === 0) {
            throw self::invalid('sprint', 'Plan at least one issue into the sprint before starting it.');
        }

        [$start, $end] = self::dates(
            $data['start_date'] ?? $sprint['start_date'] ?? gmdate('Y-m-d'),
            $data['end_date'] ?? $sprint['end_date'] ?? gmdate('Y-m-d', strtotime('+14 days')),
            true,
        );

        $attributes = [
            'state'            => 'active',
            'start_date'       => $start,
            'end_date'         => $end,
            'started_at'       => gmdate('Y-m-d H:i:s'),
            'committed_points' => $totals['points'],
        ];

        if (isset($data['name']) && trim((string) $data['name']) !== '') {
            $attributes['name'] = trim((string) $data['name']);
        }

        if (array_key_exists('goal', $data)) {
            $attributes['goal'] = self::nullable($data['goal']);
        }

        $this->sprints->update($sprintId, $attributes);
        $this->logActivity($actor, $project, $board, 'sprint_started', sprintf('%s started %s', self::name($actor), $attributes['name'] ?? $sprint['name']));

        return $this->present($this->requireSprint($sprintId), $totals);
    }

    /**
     * Complete the active sprint. Its unfinished issues (subtasks included)
     * move to `move_to` - a planned sprint of the board - or to the backlog.
     *
     * @param array<string, mixed> $data Validated by CompleteSprintRequestValidator.
     *
     * @return array<string, mixed>
     */
    public function complete(User $actor, int $sprintId, array $data): array
    {
        $sprint = $this->requireSprint($sprintId);
        [$board, $project] = $this->authorize($actor, (int) $sprint['board_id'], 'update');

        if ($sprint['state'] !== 'active') {
            throw self::invalid('sprint', 'Only the running sprint can be completed.');
        }

        $targetId = isset($data['move_to']) ? (int) $data['move_to'] : null;

        if ($targetId !== null) {
            $target = $this->sprints->find($targetId);

            if ($target === null || (int) $target['board_id'] !== $board->id || $target['state'] !== 'planned') {
                throw self::invalid('move_to', 'Move unfinished issues to a planned sprint of this board, or to the backlog.');
            }
        }

        $totals = $this->sprints->totals([$sprintId])[$sprintId] ?? ['points' => 0.0, 'done_points' => 0.0, 'closed_points' => 0.0];

        $moved = $this->tasks->atomically(function () use ($sprintId, $targetId, $totals): int {
            $moved = $this->sprints->moveOpenIssues($sprintId, $targetId);

            $this->sprints->update($sprintId, [
                'state'             => 'closed',
                'completed_at'      => gmdate('Y-m-d H:i:s'),
                'completed_points'  => $totals['done_points'],
                'incomplete_points' => round($totals['points'] - $totals['closed_points'], 1),
            ]);

            return $moved;
        });

        $this->logActivity($actor, $project, $board, 'sprint_completed', sprintf('%s completed %s', self::name($actor), $sprint['name']));
        $this->logger->info('Sprint completed', ['actor_id' => $actor->id, 'sprint_id' => $sprintId, 'moved' => $moved]);

        return $this->present($this->requireSprint($sprintId), null) + ['moved_issues' => $moved];
    }

    /**
     * Delete a sprint that never started; its issues return to the backlog.
     */
    public function delete(User $actor, int $sprintId): void
    {
        $sprint = $this->requireSprint($sprintId);
        $this->authorize($actor, (int) $sprint['board_id'], 'update');

        if ($sprint['state'] !== 'planned') {
            throw self::invalid('sprint', 'Only a sprint that has not started can be deleted.');
        }

        $this->tasks->atomically(function () use ($sprintId): void {
            $this->sprints->moveOpenIssues($sprintId, null);
            $this->sprints->delete($sprintId);
        });
    }

    // ----------------------------------------------------------- helpers

    /**
     * @return array{0: Board, 1: Project}
     */
    private function authorize(User $actor, int $boardId, string $ability): array
    {
        $board = $this->boards->findById($boardId);

        if ($board === null) {
            throw new NotFoundException('That board could not be found.');
        }

        $project = $this->requireProject($board->projectId);
        $role    = $this->roleOf($project, $actor);

        $ability === 'view'
            ? $this->policy->assertCanView($actor, $project, $role)
            : $this->policy->assertCanUpdate($actor, $project, $role);

        return [$board, $project];
    }

    private function requireProject(int $id): Project
    {
        $project = $this->projects->findById($id);

        if ($project === null) {
            throw new NotFoundException('That project could not be found.');
        }

        return $project;
    }

    /**
     * @return array<string, mixed>
     */
    private function requireSprint(int $id): array
    {
        $sprint = $this->sprints->find($id);

        if ($sprint === null) {
            throw new NotFoundException('That sprint could not be found.');
        }

        return $sprint;
    }

    private function roleOf(Project $project, User $actor): ?string
    {
        return $this->projectMembers->roleSlugFor($project->id, $actor->id);
    }

    /**
     * @param array<string, mixed>      $sprint
     * @param array<string, mixed>|null $totals
     *
     * @return array<string, mixed>
     */
    private function present(array $sprint, ?array $totals): array
    {
        $daysLeft = null;

        if ($sprint['state'] === 'active' && $sprint['end_date'] !== null) {
            $daysLeft = (int) (new DateTimeImmutable(gmdate('Y-m-d')))->diff(new DateTimeImmutable((string) $sprint['end_date']))->format('%r%a');
        }

        return [
            'id'                => (int) $sprint['id'],
            'board_id'          => (int) $sprint['board_id'],
            'name'              => (string) $sprint['name'],
            'goal'              => $sprint['goal'],
            'state'             => (string) $sprint['state'],
            'start_date'        => $sprint['start_date'],
            'end_date'          => $sprint['end_date'],
            'days_left'         => $daysLeft,
            'committed_points'  => $sprint['committed_points'] !== null ? (float) $sprint['committed_points'] : null,
            'completed_points'  => $sprint['completed_points'] !== null ? (float) $sprint['completed_points'] : null,
            'issue_count'       => $totals['issues'] ?? 0,
            'done_issue_count'  => $totals['done_issues'] ?? 0,
            'points'            => $totals['points'] ?? 0.0,
            'done_points'       => $totals['done_points'] ?? 0.0,
            'unestimated_count' => $totals['unestimated'] ?? 0,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function presentEpics(int $projectId): array
    {
        return array_map(static fn (array $e): array => [
            'id'          => (int) $e['id'],
            'task_key'    => $e['project_code'] . '-' . $e['task_number'],
            'title'       => (string) $e['title'],
            'is_closed'   => $e['resolution'] !== null,
            'issue_count' => (int) $e['issues'],
            'done_count'  => (int) $e['done_issues'],
            'points'      => (float) $e['points'],
            'done_points' => (float) $e['done_points'],
        ], $this->sprints->epicsOf($projectId));
    }

    /**
     * @param list<Task> $tasks
     *
     * @return list<array<string, mixed>>
     */
    private static function issues(array $tasks): array
    {
        return array_map(static fn (Task $task): array => $task->toArray(), $tasks);
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private static function dates(mixed $start, mixed $end, bool $required = false): array
    {
        $start = self::nullable($start);
        $end   = self::nullable($end);

        if ($required && ($start === null || $end === null)) {
            throw self::invalid($start === null ? 'start_date' : 'end_date', 'A running sprint needs a start and an end date.');
        }

        if ($start !== null && $end !== null && $end < $start) {
            throw self::invalid('end_date', 'The end date must be on or after the start date.');
        }

        return [$start, $end];
    }

    private function logActivity(User $actor, Project $project, Board $board, string $action, string $description): void
    {
        $this->activityLogs->log($actor->id, $project->id, 'board', $board->id, $action, $description);
    }

    private static function name(User $user): string
    {
        return trim($user->firstName . ' ' . $user->lastName) ?: $user->email;
    }

    private static function nullable(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private static function invalid(string $field, string $message): ValidationException
    {
        return new ValidationException([['field' => $field, 'message' => $message]], 'The given data was invalid.');
    }
}
