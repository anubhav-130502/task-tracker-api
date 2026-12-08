<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ForbiddenException;
use App\Models\Project;
use App\Models\User;

/**
 * Who may do what to a board.
 *
 * A board has no owner or role of its own - it belongs to a project, so
 * "may this actor manage this board" is exactly "may this actor manage the
 * board's project", which ProjectPolicy already knows how to answer. This
 * class exists only to give board actions their own call sites and messages,
 * matching the one-policy-per-aggregate convention used throughout (compare
 * UserPolicy, ProjectPolicy).
 *
 *   Admin              everything, on every board
 *   Owner               of the parent project: full control of its boards
 *   Project Manager     a member whose PROJECT role is Manager: may create,
 *                       edit, delete boards and manage board members
 *   Member              read only
 *   Everyone else        no visibility at all
 *
 * Note this is deliberately MORE permissive than ProjectPolicy::assertCanDelete
 * (project deletion is Admin/owner only): deleting one board is a smaller,
 * more reversible action than deleting the whole project, so a project
 * manager - who can already edit the project and manage its members - may
 * also delete a board within it.
 */
final class BoardPolicy extends AbstractService
{
    public function __construct(private readonly ProjectPolicy $projectPolicy)
    {
    }

    /**
     * @param string|null $projectRole The actor's role slug inside the parent project.
     */
    public function assertCanView(User $actor, Project $project, ?string $projectRole): void
    {
        // Seeing a project's boards requires nothing more than seeing the
        // project itself, so the project's own message is accurate here too.
        $this->projectPolicy->assertCanView($actor, $project, $projectRole);
    }

    public function assertCanCreate(User $actor, Project $project, ?string $projectRole): void
    {
        if ($this->canManage($actor, $project, $projectRole)) {
            // Allowed in principle - but an archived project is read-only.
            $this->projectPolicy->assertNotArchived($project);

            return;
        }

        throw new ForbiddenException('You do not have permission to create boards in this project.');
    }

    public function assertCanUpdate(User $actor, Project $project, ?string $projectRole): void
    {
        if ($this->canManage($actor, $project, $projectRole)) {
            // Allowed in principle - but an archived project is read-only.
            $this->projectPolicy->assertNotArchived($project);

            return;
        }

        throw new ForbiddenException('You do not have permission to edit this board.');
    }

    public function assertCanDelete(User $actor, Project $project, ?string $projectRole): void
    {
        if ($this->canManage($actor, $project, $projectRole)) {
            // Allowed in principle - but an archived project is read-only.
            $this->projectPolicy->assertNotArchived($project);

            return;
        }

        throw new ForbiddenException('You do not have permission to delete this board.');
    }

    public function assertCanManageMembers(User $actor, Project $project, ?string $projectRole): void
    {
        if ($this->canManage($actor, $project, $projectRole)) {
            // Allowed in principle - but an archived project is read-only.
            $this->projectPolicy->assertNotArchived($project);

            return;
        }

        throw new ForbiddenException('You do not have permission to manage this board\'s members.');
    }

    /**
     * Board management follows project management exactly (see class docblock),
     * including the global projects.edit permission override.
     */
    private function canManage(User $actor, Project $project, ?string $projectRole): bool
    {
        return $this->projectPolicy->canManage($actor, $project, $projectRole)
            || $this->projectPolicy->hasGlobal($actor, 'projects.edit');
    }
}
