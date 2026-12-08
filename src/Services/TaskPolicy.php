<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ForbiddenException;
use App\Models\Project;
use App\Models\User;

/**
 * Who may do what to a task.
 *
 * A task belongs to a board, which belongs to a project, so seeing a task is
 * exactly seeing its project (ProjectPolicy::canView). Unlike BoardPolicy -
 * which restricts board create/edit/delete to a project manager, owner or
 * admin - everyday card work (creating, editing, dragging a card between
 * columns) is deliberately open to ANY project member: that is the normal,
 * routine act of doing the work tracked on the board, not an administrative
 * action. Deleting a task is the one exception, kept at the same bar as
 * BoardPolicy so an accidental drag cannot be undone by just anyone.
 *
 *   Admin              everything, on every task
 *   Owner              of the parent project: full control of its tasks
 *   Project Manager     create, edit, move, delete
 *   Member              create, edit, move; may not delete
 *   Everyone else        no visibility at all
 */
final class TaskPolicy extends AbstractService
{
    public function __construct(private readonly ProjectPolicy $projectPolicy)
    {
    }

    /**
     * @param string|null $projectRole The actor's role slug inside the parent project.
     */
    public function assertCanView(User $actor, Project $project, ?string $projectRole): void
    {
        $this->projectPolicy->assertCanView($actor, $project, $projectRole);
    }

    public function assertCanCreate(User $actor, Project $project, ?string $projectRole): void
    {
        $this->assertIsMember($actor, $project, $projectRole, 'create tasks on');
    }

    public function assertCanUpdate(User $actor, Project $project, ?string $projectRole): void
    {
        $this->assertIsMember($actor, $project, $projectRole, 'edit tasks on');
    }

    public function assertCanMove(User $actor, Project $project, ?string $projectRole): void
    {
        $this->assertIsMember($actor, $project, $projectRole, 'move tasks on');
    }

    public function assertCanDelete(User $actor, Project $project, ?string $projectRole): void
    {
        $this->projectPolicy->assertNotArchived($project);

        if ($this->projectPolicy->canManage($actor, $project, $projectRole)
            || $this->projectPolicy->hasGlobal($actor, 'tasks.delete')) {
            return;
        }

        throw new ForbiddenException('You do not have permission to delete this task.');
    }

    private function assertIsMember(User $actor, Project $project, ?string $projectRole, string $action): void
    {
        if (!$this->projectPolicy->canView($actor, $project, $projectRole)) {
            throw new ForbiddenException(sprintf('You do not have permission to %s this project.', $action));
        }

        // Every write that goes through here (create, update - which also
        // covers attachment upload/removal - and move) is blocked on an
        // archived project. Checked after visibility, so an outsider learns
        // nothing about a project they cannot see.
        $this->projectPolicy->assertNotArchived($project);
    }
}
