<?php

declare(strict_types=1);

namespace App\Services\Concerns;

use App\Exceptions\ForbiddenException;
use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationException;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Repositories\ProjectMemberRepository;
use App\Repositories\ProjectRepository;
use App\Repositories\TaskRepository;
use App\Services\TaskPolicy;

/**
 * Task lookups and the viewing check shared by the services that work on
 * one issue at a time (links, watchers, bulk changes). The using class
 * provides $tasks, $projects, $projectMembers and $policy.
 *
 * @property-read TaskRepository          $tasks
 * @property-read ProjectRepository       $projects
 * @property-read ProjectMemberRepository $projectMembers
 * @property-read TaskPolicy              $policy
 */
trait ResolvesTasks
{
    private function requireTask(int $id): Task
    {
        $task = $this->tasks->findById($id);

        if ($task === null) {
            throw new NotFoundException('That task could not be found.');
        }

        return $task;
    }

    private function requireProject(int $id): Project
    {
        $project = $this->projects->findById($id);

        if ($project === null) {
            throw new NotFoundException('That project could not be found.');
        }

        return $project;
    }

    private function projectRoleOf(Project $project, User $actor): ?string
    {
        return $this->projectMembers->roleSlugFor($project->id, $actor->id);
    }

    /**
     * A task by key ("TT-12"), case-insensitive; null for anything else.
     */
    private function findByKey(string $key): ?Task
    {
        if (preg_match('/^\s*([A-Za-z][A-Za-z0-9]*)-(\d+)\s*$/', $key, $m) !== 1) {
            return null;
        }

        return $this->tasks->findByKey(strtoupper($m[1]), (int) $m[2]);
    }

    /** Whether the actor may see this project's issues, without throwing. */
    private function canView(User $actor, Project $project): bool
    {
        try {
            $this->policy->assertCanView($actor, $project, $this->projectRoleOf($project, $actor));

            return true;
        } catch (ForbiddenException) {
            return false;
        }
    }

    private static function invalid(string $field, string $message): ValidationException
    {
        return new ValidationException([['field' => $field, 'message' => $message]], 'The given data was invalid.');
    }
}
