<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ForbiddenException;
use App\Exceptions\NotFoundException;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Repositories\ActivityLogRepository;
use App\Repositories\ProjectMemberRepository;
use App\Repositories\ProjectRepository;
use App\Repositories\TaskLinkRepository;
use App\Repositories\TaskRepository;
use App\Services\Concerns\ResolvesTasks;
use Psr\Log\LoggerInterface;

/**
 * Links between issues: "blocks", "relates to", "duplicates".
 *
 * Adding or removing a link counts as editing the issue it is added from.
 * Links may cross projects, but each person only sees the links whose other
 * end they could open themselves.
 */
final class TaskLinkService extends AbstractService
{
    use ResolvesTasks;

    /**
     * What a client may ask for => [stored type, whether the asking task is the source].
     */
    public const RELATIONS = [
        'blocks'           => ['blocks', true],
        'is_blocked_by'    => ['blocks', false],
        'relates'          => ['relates', true],
        'duplicates'       => ['duplicates', true],
        'is_duplicated_by' => ['duplicates', false],
    ];

    /** How a link reads from each end. */
    private const LABELS = [
        'blocks'     => ['blocks', 'is blocked by'],
        'relates'    => ['relates to', 'relates to'],
        'duplicates' => ['duplicates', 'is duplicated by'],
    ];

    public function __construct(
        private readonly TaskLinkRepository $links,
        private readonly TaskRepository $tasks,
        private readonly ProjectRepository $projects,
        private readonly ProjectMemberRepository $projectMembers,
        private readonly ActivityLogRepository $activityLogs,
        private readonly TaskPolicy $policy,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(User $actor, int $taskId): array
    {
        $task    = $this->requireTask($taskId);
        $project = $this->requireProject($task->projectId);

        $this->policy->assertCanView($actor, $project, $this->projectRoleOf($project, $actor));

        return $this->visibleLinks($actor, $task);
    }

    /**
     * The visible links of a task, for TaskService::show() too.
     *
     * @return list<array<string, mixed>>
     */
    public function visibleLinks(User $actor, Task $task): array
    {
        $visible = [$task->projectId => true];
        $result  = [];

        foreach ($this->links->linksOf($task->id) as $row) {
            $otherProject = (int) $row['other_project_id'];

            if (!isset($visible[$otherProject])) {
                $project = $this->projects->findById($otherProject);
                $visible[$otherProject] = $project !== null && $this->canView($actor, $project);
            }

            if ($visible[$otherProject]) {
                $result[] = self::present($row, $task->id);
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $data Already validated by CreateTaskLinkRequestValidator.
     *
     * @return list<array<string, mixed>> The task's links afterwards.
     */
    public function create(User $actor, int $taskId, array $data, ?string $ip = null, ?string $userAgent = null): array
    {
        $task    = $this->requireTask($taskId);
        $project = $this->requireProject($task->projectId);

        $this->policy->assertCanUpdate($actor, $project, $this->projectRoleOf($project, $actor));

        [$type, $isSource] = self::RELATIONS[(string) $data['relation']];

        $other = isset($data['target_task_id'])
            ? $this->tasks->findById((int) $data['target_task_id'])
            : $this->findByKey((string) ($data['target_key'] ?? ''));

        if ($other === null || !$this->canView($actor, $this->requireProject($other->projectId))) {
            throw self::invalid('target_key', 'No issue with that key, or not one you can see.');
        }

        if ($other->id === $task->id) {
            throw self::invalid('target_key', 'An issue cannot be linked to itself.');
        }

        [$source, $target] = $isSource ? [$task, $other] : [$other, $task];

        if ($this->links->exists($source->id, $target->id, $type)) {
            throw self::invalid('target_key', sprintf('%s is already linked that way.', $other->taskKey));
        }

        $this->links->create($source->id, $target->id, $type, $actor->id);

        $relationLabel = self::LABELS[$type][$isSource ? 0 : 1];

        $this->activityLogs->log(
            $actor->id,
            $project->id,
            'task',
            $task->id,
            'link_added',
            sprintf('%s linked %s: %s %s', $this->displayName($actor), $task->taskKey, $relationLabel, $other->taskKey),
            ['after' => ['link' => sprintf('%s %s', $relationLabel, $other->taskKey)]],
            $ip,
            $userAgent,
        );

        $this->logger->info('Task link added', ['actor_id' => $actor->id, 'task_id' => $task->id, 'other_id' => $other->id, 'type' => $type]);

        return $this->visibleLinks($actor, $task);
    }

    /**
     * Remove a link. Allowed to anyone who may edit either of the two issues.
     */
    public function delete(User $actor, int $linkId, ?string $ip = null, ?string $userAgent = null): void
    {
        $link = $this->links->find($linkId);

        if ($link === null) {
            throw new NotFoundException('That link could not be found.');
        }

        $source = $this->tasks->findById((int) $link['source_task_id']);
        $target = $this->tasks->findById((int) $link['target_task_id']);

        $editable = null;

        foreach ([$source, $target] as $end) {
            if ($end !== null && $editable === null) {
                $project = $this->requireProject($end->projectId);

                try {
                    $this->policy->assertCanUpdate($actor, $project, $this->projectRoleOf($project, $actor));
                    $editable = [$end, $project];
                } catch (ForbiddenException) {
                    // try the other end
                }
            }
        }

        if ($editable === null) {
            throw new ForbiddenException('You cannot change the links of these issues.');
        }

        /** @var Task $task */
        /** @var Project $project */
        [$task, $project] = $editable;
        $other = $task->id === $source?->id ? $target : $source;

        $this->links->delete($linkId);

        $this->activityLogs->log(
            $actor->id,
            $project->id,
            'task',
            $task->id,
            'link_removed',
            sprintf('%s removed the link between %s and %s', $this->displayName($actor), $task->taskKey, $other?->taskKey ?? 'a deleted issue'),
            null,
            $ip,
            $userAgent,
        );
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function present(array $row, int $taskId): array
    {
        $type     = (string) $row['type'];
        $outward  = (int) $row['source_task_id'] === $taskId;
        $relation = match ($type) {
            'blocks'     => $outward ? 'blocks' : 'is_blocked_by',
            'duplicates' => $outward ? 'duplicates' : 'is_duplicated_by',
            default      => 'relates',
        };

        return [
            'id'       => (int) $row['id'],
            'type'     => $type,
            'relation' => $relation,
            'label'    => self::LABELS[$type][$outward ? 0 : 1],
            'task'     => [
                'id'         => (int) $row['other_id'],
                'project_id' => (int) $row['other_project_id'],
                'board_id'   => (int) $row['other_board_id'],
                'task_key'   => $row['other_project_code'] . '-' . $row['other_number'],
                'title'      => (string) $row['other_title'],
                'resolution' => $row['other_resolution'],
                'status'     => [
                    'name'     => (string) $row['other_status_name'],
                    'color'    => (string) $row['other_status_color'],
                    'category' => (string) $row['other_status_category'],
                    'is_final' => (bool) $row['other_status_is_final'],
                ],
            ],
        ];
    }

    private function displayName(User $user): string
    {
        return trim($user->firstName . ' ' . $user->lastName) ?: $user->email;
    }
}
