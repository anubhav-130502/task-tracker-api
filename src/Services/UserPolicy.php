<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ForbiddenException;
use App\Models\Role;
use App\Models\User;
use App\Repositories\PermissionRepository;

/**
 * Who may do what to whom.
 *
 * RoleMiddleware keeps Employees off the /users routes entirely; this class
 * handles the finer questions it cannot answer — "may a Manager edit an Admin?",
 * "may anyone deactivate themselves?".
 *
 *   Admin                          full control over every account, fixed
 *   users.manage permission        may list and view everyone, but only
 *                                  create/edit/reset Employees, never delete
 *   users.delete permission        may delete any account (subject to the
 *                                  invariants below)
 *   Neither                        no access at all
 *
 * Manager holds users.manage by default (see the 005_permissions seed); any
 * role — including a custom one — can be granted either permission from
 * Settings > Permissions, which is what actually decides the boolean here,
 * not the role's slug.
 *
 * Two invariants hold regardless of role or permission:
 *   1. Nobody may deactivate, delete or demote their own account — that is how
 *      an organisation accidentally locks itself out.
 *   2. The last active Admin cannot be removed, demoted or deactivated.
 */
final class UserPolicy extends AbstractService
{
    public function __construct(private readonly PermissionRepository $permissions)
    {
    }

    public function assertCanList(User $actor): void
    {
        if (!$this->canManageOrView($actor)) {
            throw new ForbiddenException('You do not have permission to view users.');
        }
    }

    public function assertCanView(User $actor, User $target): void
    {
        $this->assertCanList($actor);
    }

    /**
     * A non-Admin manager-permission holder may only bring Employees into the system.
     */
    public function assertCanCreate(User $actor, Role $newRole): void
    {
        if ($actor->hasRole(Role::ADMIN)) {
            return;
        }

        if ($this->canManage($actor) && $newRole->slug === Role::EMPLOYEE) {
            return;
        }

        throw new ForbiddenException(
            $this->canManage($actor)
                ? 'You can only create Employee accounts.'
                : 'You do not have permission to create users.',
        );
    }

    /**
     * @param Role|null $newRole The role being assigned, when it is changing.
     */
    public function assertCanUpdate(User $actor, User $target, ?Role $newRole = null): void
    {
        if ($actor->id === $target->id && $newRole !== null && $newRole->id !== $target->roleId) {
            throw new ForbiddenException('You cannot change your own role.');
        }

        if ($actor->hasRole(Role::ADMIN)) {
            return;
        }

        if (!$this->canManage($actor)) {
            throw new ForbiddenException('You do not have permission to edit users.');
        }

        // A manager-permission holder may only touch Employees, and may not promote them.
        if (!$target->hasRole(Role::EMPLOYEE)) {
            throw new ForbiddenException('You can only edit Employee accounts.');
        }

        if ($newRole !== null && $newRole->slug !== Role::EMPLOYEE) {
            throw new ForbiddenException('You cannot change a user to that role.');
        }
    }

    public function assertCanChangeStatus(User $actor, User $target, string $newStatus): void
    {
        if ($actor->id === $target->id) {
            throw new ForbiddenException('You cannot change the status of your own account.');
        }

        if ($actor->hasRole(Role::ADMIN)) {
            return;
        }

        if ($this->canManage($actor) && $target->hasRole(Role::EMPLOYEE)) {
            return;
        }

        throw new ForbiddenException('You do not have permission to change this user\'s status.');
    }

    public function assertCanDelete(User $actor, User $target): void
    {
        if ($actor->id === $target->id) {
            throw new ForbiddenException('You cannot delete your own account.');
        }

        if (!$actor->hasRole(Role::ADMIN) && !$this->permissions->roleHasPermission($actor->roleId, 'users.delete')) {
            throw new ForbiddenException('You do not have permission to delete users.');
        }
    }

    public function assertCanResetPassword(User $actor, User $target): void
    {
        if ($actor->hasRole(Role::ADMIN)) {
            return;
        }

        if ($this->canManage($actor) && $target->hasRole(Role::EMPLOYEE)) {
            return;
        }

        throw new ForbiddenException('You do not have permission to reset this user\'s password.');
    }

    /**
     * Only Admins see soft-deleted accounts.
     */
    public function assertCanViewDeleted(User $actor): void
    {
        if (!$actor->hasRole(Role::ADMIN)) {
            throw new ForbiddenException('Only administrators can view deleted users.');
        }
    }

    /**
     * The "last active Admin" rule.
     *
     * The count is passed in rather than queried here: UserService owns the
     * repository, and a policy that reaches for the database stops being cheap
     * to call and to test.
     */
    public function assertNotRemovingLastAdmin(int $remainingAdmins): void
    {
        if ($remainingAdmins < 1) {
            throw new ForbiddenException(
                'This is the last active administrator. Promote another user before making this change.',
            );
        }
    }

    /**
     * The restricted, Employees-only tier of user management - granted by
     * default to Manager, but really keyed off the users.manage permission
     * so any role (including a custom one) can be given it.
     */
    private function canManage(User $actor): bool
    {
        return $this->permissions->roleHasPermission($actor->roleId, 'users.manage');
    }

    private function canManageOrView(User $actor): bool
    {
        return $actor->hasRole(Role::ADMIN)
            || $this->canManage($actor)
            || $this->permissions->roleHasPermission($actor->roleId, 'users.view');
    }
}
