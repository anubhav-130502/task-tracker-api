<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ForbiddenException;
use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationException;
use App\Models\Role;
use App\Models\User;
use App\Repositories\PermissionRepository;
use App\Repositories\RoleRepository;

/**
 * Role management for the Settings page.
 *
 * Every mutation requires the settings.manage_reference_data permission (see
 * assertIsAdmin; Admin always has it) and every mutation on one of the three
 * system roles (is_system = 1) is narrowed further: their slug, level and
 * existence are load-bearing throughout the policy layer (UserPolicy,
 * ProjectPolicy, ...), so only their name/description may change. A custom
 * (non-system) role is free to change and delete, but a delete is still
 * blocked while any user holds it - the same rule the `role_id` foreign
 * key's ON DELETE RESTRICT would otherwise enforce as a raw SQL error.
 *
 * This never grants access to role_permissions itself (see PermissionService,
 * which stays strictly Admin-only) - editing a role's name/level/description
 * here cannot be used to bootstrap further access.
 */
final class RoleService extends AbstractService
{
    public function __construct(
        private readonly RoleRepository $roles,
        private readonly PermissionRepository $permissions,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(User $actor): array
    {
        $this->assertIsAdmin($actor);

        return array_map(static fn (Role $role): array => $role->toArray(), $this->roles->all());
    }

    /**
     * @param array<string, mixed> $data
     */
    public function create(User $actor, array $data): Role
    {
        $this->assertIsAdmin($actor);

        $name = trim((string) $data['name']);
        $slug = $this->slugify($name);

        if ($this->roles->slugTaken($slug)) {
            throw new ValidationException(
                [['field' => 'name', 'message' => 'A role with an equivalent name already exists.']],
                'The given data was invalid.',
            );
        }

        $id = $this->roles->create([
            'name'        => $name,
            'slug'        => $slug,
            // Custom roles sit below every system role by default (Employee
            // is 10) so a level-based check never accidentally treats one
            // as more privileged than a real Employee.
            'level'       => (int) ($data['level'] ?? 1),
            'description' => $this->nullable($data['description'] ?? null),
        ]);

        return $this->requireRole($id);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function update(User $actor, int $id, array $data): Role
    {
        $this->assertIsAdmin($actor);

        $role = $this->requireRole($id);

        if ($role->isSystem) {
            // Only the label may change - slug/level are what the policy
            // layer's Role::ADMIN/MANAGER/EMPLOYEE checks actually compare.
            $this->roles->update($id, [
                'description' => $this->nullable($data['description'] ?? $role->description),
            ]);

            return $this->requireRole($id);
        }

        $attributes = ['description' => $this->nullable($data['description'] ?? $role->description)];

        if (array_key_exists('name', $data) && trim((string) $data['name']) !== '') {
            $attributes['name'] = trim((string) $data['name']);
        }

        if (array_key_exists('level', $data)) {
            $attributes['level'] = (int) $data['level'];
        }

        $this->roles->update($id, $attributes);

        return $this->requireRole($id);
    }

    public function delete(User $actor, int $id): void
    {
        $this->assertIsAdmin($actor);

        $role = $this->requireRole($id);

        if ($role->isSystem) {
            throw new ForbiddenException('The built-in ' . $role->name . ' role cannot be deleted.');
        }

        $inUse = $this->roles->userCount($id);

        if ($inUse > 0) {
            throw new ValidationException(
                [['field' => 'id', 'message' => sprintf(
                    '%d user(s) still hold this role. Reassign them before deleting it.',
                    $inUse,
                )]],
                'The given data was invalid.',
            );
        }

        $this->roles->delete($id);
    }

    private function requireRole(int $id): Role
    {
        $role = $this->roles->findById($id);

        if ($role === null) {
            throw new NotFoundException('That role could not be found.');
        }

        return $role;
    }

    private function assertIsAdmin(User $actor): void
    {
        if (!$actor->hasRole(Role::ADMIN) && !$this->permissions->roleHasPermission($actor->roleId, 'settings.manage_reference_data')) {
            throw new ForbiddenException('Only an administrator can manage roles.');
        }
    }

    /**
     * Stored lower-case with spaces collapsed to hyphens, matching how
     * ProjectService normalises a project code - keeps the slug URL/CSS-
     * class safe without a separate "slug" input for the admin to fill in.
     */
    private function slugify(string $name): string
    {
        $slug = strtolower(trim($name));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? $slug;

        return trim($slug, '-') ?: 'role';
    }

    private function nullable(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
