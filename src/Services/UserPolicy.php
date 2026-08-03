<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ForbiddenException;
use App\Models\Role;
use App\Models\User;

/**
 * Who may do what to whom.
 *
 * RoleMiddleware keeps Employees off the /users routes entirely; this class
 * handles the finer questions it cannot answer — "may a Manager edit an Admin?",
 * "may anyone deactivate themselves?".
 *
 *   Admin    full control over every account
 *   Manager  may list and view everyone, but only create/edit/reset Employees,
 *            and may never delete
 *   Employee no access at all
 *
 * Two invariants hold regardless of role:
 *   1. Nobody may deactivate, delete or demote their own account — that is how
 *      an organisation accidentally locks itself out.
 *   2. The last active Admin cannot be removed, demoted or deactivated.
 */
final class UserPolicy extends AbstractService
{
    public function assertCanList(User $actor): void
    {
        if (!$actor->hasRole(Role::ADMIN, Role::MANAGER)) {
            throw new ForbiddenException('You do not have permission to view users.');
        }
    }

    public function assertCanView(User $actor, User $target): void
    {
        $this->assertCanList($actor);
    }

    /**
     * A Manager may only bring Employees into the system.
     */
    public function assertCanCreate(User $actor, Role $newRole): void
    {
        if ($actor->hasRole(Role::ADMIN)) {
            return;
        }

        if ($actor->hasRole(Role::MANAGER) && $newRole->slug === Role::EMPLOYEE) {
            return;
        }

        throw new ForbiddenException(
            $actor->hasRole(Role::MANAGER)
                ? 'Managers can only create Employee accounts.'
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

        if (!$actor->hasRole(Role::MANAGER)) {
            throw new ForbiddenException('You do not have permission to edit users.');
        }

        // Managers may only touch Employees, and may not promote them.
        if (!$target->hasRole(Role::EMPLOYEE)) {
            throw new ForbiddenException('Managers can only edit Employee accounts.');
        }

        if ($newRole !== null && $newRole->slug !== Role::EMPLOYEE) {
            throw new ForbiddenException('Managers cannot change a user to that role.');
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

        if ($actor->hasRole(Role::MANAGER) && $target->hasRole(Role::EMPLOYEE)) {
            return;
        }

        throw new ForbiddenException('You do not have permission to change this user\'s status.');
    }

    public function assertCanDelete(User $actor, User $target): void
    {
        if ($actor->id === $target->id) {
            throw new ForbiddenException('You cannot delete your own account.');
        }

        if (!$actor->hasRole(Role::ADMIN)) {
            throw new ForbiddenException('Only administrators can delete users.');
        }
    }

    public function assertCanResetPassword(User $actor, User $target): void
    {
        if ($actor->hasRole(Role::ADMIN)) {
            return;
        }

        if ($actor->hasRole(Role::MANAGER) && $target->hasRole(Role::EMPLOYEE)) {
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
}
