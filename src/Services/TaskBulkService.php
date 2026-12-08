<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Task;
use App\Models\User;
use App\Repositories\ProjectMemberRepository;
use App\Repositories\ProjectRepository;
use App\Repositories\TaskRepository;
use App\Services\Concerns\ResolvesTasks;

/**
 * One change applied to many issues of a project: edit fields, move to a
 * column, or delete.
 *
 * Each issue goes through the same TaskService method a single edit would
 * (same permissions, workflow rules, required fields, activity log and
 * notifications), one at a time. One that can't be changed is reported and
 * the rest still go through, so the answer says exactly which did and which
 * didn't, and why.
 */
final class TaskBulkService extends AbstractService
{
    use ResolvesTasks;

    /** The fields a bulk edit may set. */
    private const EDITABLE = ['assignee_id', 'priority_id', 'due_date', 'type', 'sprint_id', 'epic_id', 'story_points'];

    public function __construct(
        private readonly TaskService $taskService,
        private readonly TaskRepository $tasks,
        private readonly ProjectRepository $projects,
        private readonly ProjectMemberRepository $projectMembers,
        private readonly TaskPolicy $policy,
    ) {
    }

    /**
     * @param array<string, mixed> $data Already validated by BulkTaskRequestValidator.
     *
     * @return array{succeeded: list<int>, failed: list<array{id: int, task_key: string|null, message: string}>}
     */
    public function apply(User $actor, int $projectId, array $data, ?string $ip = null, ?string $userAgent = null): array
    {
        $project = $this->requireProject($projectId);
        $this->policy->assertCanView($actor, $project, $this->projectRoleOf($project, $actor));

        $action  = (string) $data['action'];
        $changes = is_array($data['changes'] ?? null) ? $data['changes'] : [];
        $ids     = array_values(array_unique(array_map('intval', (array) $data['task_ids'])));

        $fields = array_intersect_key($changes, array_flip(self::EDITABLE));

        if ($action === 'update' && $fields === []) {
            throw self::invalid('changes', 'Choose at least one field to change: assignee, priority, due date, type, sprint, epic or story points.');
        }

        if ($action === 'move' && !isset($changes['board_status_id'])) {
            throw self::invalid('changes', 'Choose the column to move the issues to.');
        }

        self::assertValues($changes);

        $succeeded = [];
        $failed    = [];

        // Read every issue first: deleting a parent also deletes its
        // subtasks, which may be further down the list.
        $selected = [];

        foreach ($ids as $id) {
            $selected[$id] = $this->tasks->findById($id);
        }

        foreach ($selected as $id => $task) {
            // Only this project's issues: ids from elsewhere are reported, never touched.
            if ($task === null || $task->projectId !== $project->id) {
                $failed[] = ['id' => $id, 'task_key' => null, 'message' => 'Not an issue of this project.'];

                continue;
            }

            if ($action === 'delete' && $this->tasks->findById($id) === null) {
                $succeeded[] = $id; // went with its parent, deleted just before

                continue;
            }

            try {
                match ($action) {
                    'update' => $this->taskService->update($actor, $id, $fields, $ip, $userAgent),
                    'move'   => $this->taskService->move(
                        $actor,
                        $id,
                        // To the bottom of the column, in the order they were sent.
                        ['position' => PHP_INT_MAX] + array_intersect_key(
                            $changes,
                            array_flip(['board_status_id', 'resolution', 'assignee_id', 'spent_minutes']),
                        ),
                        $ip,
                        $userAgent,
                    ),
                    'delete' => $this->taskService->delete($actor, $id, $ip, $userAgent),
                };

                $succeeded[] = $id;
            } catch (ApiException $e) {
                $failed[] = ['id' => $id, 'task_key' => $task->taskKey, 'message' => self::reason($e)];
            }
        }

        return ['succeeded' => $succeeded, 'failed' => $failed];
    }

    /**
     * The request validator checks the envelope; these are the values
     * inside `changes`, checked here as TaskService expects them validated.
     *
     * @param array<string, mixed> $changes
     */
    private static function assertValues(array $changes): void
    {
        foreach (['assignee_id', 'priority_id', 'board_status_id', 'spent_minutes', 'sprint_id', 'epic_id'] as $field) {
            if (isset($changes[$field]) && filter_var($changes[$field], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false) {
                throw self::invalid("changes.{$field}", 'Must be a whole number.');
            }
        }

        if (isset($changes['priority_id']) && (int) $changes['priority_id'] === 0) {
            throw self::invalid('changes.priority_id', 'Choose a priority.');
        }

        if (isset($changes['story_points']) && (!is_numeric($changes['story_points']) || $changes['story_points'] < 0 || $changes['story_points'] > 999)) {
            throw self::invalid('changes.story_points', 'Story points are a number from 0 to 999.');
        }

        if (isset($changes['type']) && !in_array($changes['type'], Task::TYPES, true)) {
            throw self::invalid('changes.type', 'Choose one of: ' . implode(', ', Task::TYPES) . '.');
        }

        if (isset($changes['resolution']) && !in_array($changes['resolution'], Task::RESOLUTIONS, true)) {
            throw self::invalid('changes.resolution', 'Choose one of: ' . implode(', ', Task::RESOLUTIONS) . '.');
        }

        if (isset($changes['due_date'])) {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $changes['due_date']);

            if ($date === false || $date->format('Y-m-d') !== $changes['due_date']) {
                throw self::invalid('changes.due_date', 'Use a date like 2026-12-31.');
            }
        }
    }

    private static function reason(ApiException $e): string
    {
        return (string) ($e->getErrors()[0]['message'] ?? $e->getMessage());
    }
}
