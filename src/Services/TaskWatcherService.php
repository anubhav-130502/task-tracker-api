<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Repositories\ProjectMemberRepository;
use App\Repositories\ProjectRepository;
use App\Repositories\TaskRepository;
use App\Repositories\TaskWatcherRepository;
use App\Services\Concerns\ResolvesTasks;

/**
 * Watching an issue: anyone who can see it may watch it, for themselves.
 * Watchers hear about the same events as its reporter and assignee (see
 * TaskService::watcherRecipients and CommentService::notifyCommentAdded).
 */
final class TaskWatcherService extends AbstractService
{
    use ResolvesTasks;

    public function __construct(
        private readonly TaskWatcherRepository $watchers,
        private readonly TaskRepository $tasks,
        private readonly ProjectRepository $projects,
        private readonly ProjectMemberRepository $projectMembers,
        private readonly TaskPolicy $policy,
    ) {
    }

    /**
     * @return array{watchers: list<array{id: int, full_name: string}>, is_watching: bool}
     */
    public function list(User $actor, int $taskId): array
    {
        $this->authorize($actor, $taskId);

        return $this->state($actor, $taskId);
    }

    /**
     * @return array{watchers: list<array{id: int, full_name: string}>, is_watching: bool}
     */
    public function watch(User $actor, int $taskId): array
    {
        $this->authorize($actor, $taskId);
        $this->watchers->watch($taskId, $actor->id);

        return $this->state($actor, $taskId);
    }

    /**
     * @return array{watchers: list<array{id: int, full_name: string}>, is_watching: bool}
     */
    public function unwatch(User $actor, int $taskId): array
    {
        $this->authorize($actor, $taskId);
        $this->watchers->unwatch($taskId, $actor->id);

        return $this->state($actor, $taskId);
    }

    /**
     * @return array{watchers: list<array{id: int, full_name: string}>, is_watching: bool}
     */
    public function state(User $actor, int $taskId): array
    {
        return [
            'watchers'    => $this->watchers->forTask($taskId),
            'is_watching' => $this->watchers->isWatching($taskId, $actor->id),
        ];
    }

    private function authorize(User $actor, int $taskId): void
    {
        $task    = $this->requireTask($taskId);
        $project = $this->requireProject($task->projectId);

        $this->policy->assertCanView($actor, $project, $this->projectRoleOf($project, $actor));
    }
}
