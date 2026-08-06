<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ForbiddenException;
use App\Exceptions\ValidationException;
use App\Models\Role;
use App\Models\User;
use App\Repositories\PermissionRepository;
use App\Repositories\RoleRepository;

/**
 * Settings > Permissions: which of the fixed capability catalog each role
 * has been granted, beyond that role's own baseline.
 *
 * Admin is fixed: PermissionRepository::roleHasPermission() (and every Policy
 * class that calls it) treats an Admin actor as having every permission
 * without a row ever existing for it, so it is shown here as always-granted
 * and cannot be edited - there is no way to lock every admin out of the app
 * by mis-clicking a checkbox.
 */
final class PermissionService extends AbstractService
{
    public function __construct(
        private readonly PermissionRepository $permissions,
        private readonly RoleRepository $roles,
    ) {
    }

    /**
     * @return array{
     *     roles: list<array{id: int, name: string, slug: string, is_admin: bool}>,
     *     groups: list<array{group: string, capabilities: list<array{
     *         key: string, label: string, description: ?string, role_ids: list<int>,
     *     }>}>,
     * }
     */
    public function matrix(User $actor): array
    {
        $this->assertIsAdmin($actor);

        $roles = array_map(
            static fn (Role $role): array => [
                'id'       => $role->id,
                'name'     => $role->name,
                'slug'     => $role->slug,
                'is_admin' => $role->slug === Role::ADMIN,
            ],
            $this->roles->all(),
        );

        $adminRoleIds = array_map(static fn (array $r): int => $r['id'], array_filter($roles, static fn (array $r): bool => $r['is_admin']));

        $groups = [];

        foreach ($this->permissions->matrix() as $row) {
            // Admin is never stored in role_permissions (see class docblock) -
            // add it back in here so the UI can render its column as granted
            // without a caller needing to know that convention.
            $roleIds = array_values(array_unique([...$row['role_ids'], ...$adminRoleIds]));

            $groups[$row['group_name']]['group']              = $row['group_name'];
            $groups[$row['group_name']]['capabilities'][]      = [
                'key'         => $row['key'],
                'label'       => $row['label'],
                'description' => $row['description'],
                'role_ids'    => $roleIds,
            ];
        }

        return ['roles' => $roles, 'groups' => array_values($groups)];
    }

    /**
     * Replace every permission a role has with exactly $keys.
     *
     * @param list<string> $keys
     */
    public function updateRoleGrants(User $actor, int $roleId, array $keys): void
    {
        $this->assertIsAdmin($actor);

        $role = $this->roles->findById($roleId);

        if ($role === null) {
            throw new ValidationException(
                [['field' => 'role_id', 'message' => 'That role could not be found.']],
                'The given data was invalid.',
            );
        }

        if ($role->slug === Role::ADMIN) {
            throw new ForbiddenException('Admin always has every permission and cannot be edited.');
        }

        $unknown = array_values(array_filter($keys, fn (string $key): bool => !$this->permissions->keyExists($key)));

        if ($unknown !== []) {
            throw new ValidationException(
                [['field' => 'permission_keys', 'message' => 'Unknown permission: ' . implode(', ', $unknown)]],
                'The given data was invalid.',
            );
        }

        $this->permissions->replaceForRole($roleId, $keys, $actor->id);
    }

    private function assertIsAdmin(User $actor): void
    {
        if (!$actor->hasRole(Role::ADMIN)) {
            throw new ForbiddenException('Only an administrator can manage permissions.');
        }
    }
}
