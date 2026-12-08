<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ForbiddenException;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Repositories\PermissionRepository;

/**
 * Who may do what to a project.
 *
 *   Admin              everything, on every project
 *   Owner              full control of their own project, including deletion
 *   Project Manager    a member whose PROJECT role is Manager: may edit the
 *                      project and manage its members, but not delete it
 *   Member             read only
 *   Everyone else      no visibility at all
 *
 * Note the distinction that makes this worth a separate class: a user's global
 * role and their role *within a project* are different things. A global
 * Employee can be the Manager of one project, and a global Manager is not
 * automatically able to touch a project they have nothing to do with — UNLESS
 * their role has been granted the matching global permission (projects.create/
 * edit/delete/manage_members, see Settings > Permissions), which reaches
 * every project, not just ones they're already a member of.
 */
final class ProjectPolicy extends AbstractService
{
    public function __construct(private readonly PermissionRepository $permissions)
    {
    }

    /**
     * Only Admins, and roles granted projects.create, may start new projects.
     */
    public function assertCanCreate(User $actor): void
    {
        if (!$this->isAdmin($actor) && !$this->permissions->roleHasPermission($actor->roleId, 'projects.create')) {
            throw new ForbiddenException('You do not have permission to create projects.');
        }
    }

    /**
     * @param string|null $projectRole The actor's role slug inside this project.
     */
    public function assertCanView(User $actor, Project $project, ?string $projectRole): void
    {
        if ($this->canView($actor, $project, $projectRole)) {
            return;
        }

        // "Not found" would be kinder to probing, but the id came from a list
        // the caller could already see, so a clear 403 is more useful here.
        throw new ForbiddenException('You do not have access to this project.');
    }

    /**
     * Boolean form of assertCanView, public so TaskPolicy (and any future
     * per-project aggregate policy) can reuse the exact same "may see this
     * project" rule - a task's own visibility is otherwise identical to its
     * project's.
     */
    public function canView(User $actor, Project $project, ?string $projectRole): bool
    {
        return $this->isAdmin($actor) || $this->owns($actor, $project) || $projectRole !== null;
    }

    /**
     * An archived project is read-only: its boards, tasks, comments,
     * attachments and labels can be viewed but not changed until the project
     * is unarchived. Archive/unarchive themselves are deliberately NOT gated
     * by this (see assertCanArchive) - otherwise there would be no way back.
     */
    public function assertNotArchived(Project $project): void
    {
        if ($project->isArchived()) {
            throw new ForbiddenException('This project is archived. Unarchive it to make changes.');
        }
    }

    public function assertCanUpdate(User $actor, Project $project, ?string $projectRole): void
    {
        if ($this->canManage($actor, $project, $projectRole) || $this->hasGlobal($actor, 'projects.edit')) {
            return;
        }

        throw new ForbiddenException('You do not have permission to edit this project.');
    }

    /**
     * Archiving is a lighter action than deleting, but still restricted to the
     * people who can edit the project.
     */
    public function assertCanArchive(User $actor, Project $project, ?string $projectRole): void
    {
        if ($this->canManage($actor, $project, $projectRole) || $this->hasGlobal($actor, 'projects.edit')) {
            return;
        }

        throw new ForbiddenException('You do not have permission to archive this project.');
    }

    /**
     * Deletion is deliberately narrower than editing: only an Admin, the
     * owner, or a role granted projects.delete. A project manager can
     * archive, which covers the common case.
     */
    public function assertCanDelete(User $actor, Project $project): void
    {
        if ($this->isAdmin($actor) || $this->owns($actor, $project) || $this->hasGlobal($actor, 'projects.delete')) {
            return;
        }

        throw new ForbiddenException('Only an administrator or the project owner can delete this project.');
    }

    public function assertCanManageMembers(User $actor, Project $project, ?string $projectRole): void
    {
        if ($this->canManage($actor, $project, $projectRole) || $this->hasGlobal($actor, 'projects.manage_members')) {
            return;
        }

        throw new ForbiddenException('You do not have permission to manage this project\'s members.');
    }

    /**
     * Ownership can only be handed to someone by an Admin or the current owner,
     * so a project manager cannot quietly take over.
     */
    public function assertCanTransferOwnership(User $actor, Project $project): void
    {
        if ($this->isAdmin($actor) || $this->owns($actor, $project)) {
            return;
        }

        throw new ForbiddenException('Only an administrator or the current owner can change the project owner.');
    }

    /**
     * Admins see every project; everyone else only their own and those they
     * belong to. Returns the user id to scope by, or null for "no scoping".
     */
    public function visibilityScope(User $actor): ?int
    {
        return $this->isAdmin($actor) ? null : $actor->id;
    }

    /**
     * The tri-state "may manage this project" rule: Admin, owner, or a member
     * whose PROJECT role is Manager.
     *
     * Public so BoardPolicy (and any future per-project aggregate policy) can
     * reuse the exact same rule rather than re-deriving it - a board belongs
     * to a project, and "who may manage this board" starts from "who may
     * manage its project".
     */
    public function canManage(User $actor, Project $project, ?string $projectRole): bool
    {
        return $this->isAdmin($actor)
            || $this->owns($actor, $project)
            || $projectRole === Role::MANAGER;
    }

    /**
     * Whether $actor's role has been granted $key globally (Settings >
     * Permissions) - reaches every project, unlike canManage()'s ownership/
     * project-role checks. Public so BoardPolicy can apply the same
     * "board management = project management" global override it already
     * shares canManage() for.
     */
    public function hasGlobal(User $actor, string $key): bool
    {
        return $this->permissions->roleHasPermission($actor->roleId, $key);
    }

    private function isAdmin(User $actor): bool
    {
        return $actor->hasRole(Role::ADMIN);
    }

    private function owns(User $actor, Project $project): bool
    {
        return $project->ownerId === $actor->id;
    }
}
