<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Role;

/**
 * Reads and writes the `roles` lookup table.
 *
 * The three shipped roles (admin/manager/employee, `is_system = 1`) are
 * still effectively read-only in practice: RoleService refuses to rename
 * their slug, change their level, or delete them, because those exact slugs
 * are hard-coded throughout the policy layer (UserPolicy, ProjectPolicy,
 * ...). What this repository adds is room for an org to define its OWN
 * extra roles (e.g. "Contractor") for organisational/reporting purposes -
 * a custom role never gains admin/manager-specific permissions (nothing
 * hard-codes its slug), but it gives teams a way to label people beyond the
 * three built-in tiers.
 */
final class RoleRepository extends AbstractRepository
{
    private const SELECT = 'SELECT id, name, slug, level, description, is_system FROM roles';

    /**
     * @return list<Role>
     */
    public function all(): array
    {
        $rows = $this->fetchAll(self::SELECT . ' ORDER BY level DESC');

        return array_map(static fn (array $row): Role => Role::fromArray($row), $rows);
    }

    public function findBySlug(string $slug): ?Role
    {
        $row = $this->fetchOne(self::SELECT . ' WHERE slug = :slug LIMIT 1', ['slug' => $slug]);

        return $row === null ? null : Role::fromArray($row);
    }

    public function findById(int $id): ?Role
    {
        $row = $this->fetchOne(self::SELECT . ' WHERE id = :id LIMIT 1', ['id' => $id]);

        return $row === null ? null : Role::fromArray($row);
    }

    public function slugTaken(string $slug, ?int $exceptId = null): bool
    {
        $sql      = 'SELECT 1 FROM roles WHERE slug = :slug';
        $bindings = ['slug' => $slug];

        if ($exceptId !== null) {
            $sql .= ' AND id <> :id';
            $bindings['id'] = $exceptId;
        }

        return (bool) $this->fetchColumn($sql . ' LIMIT 1', $bindings);
    }

    /**
     * How many users currently hold this role - RoleService blocks deletion
     * while this is non-zero rather than relying on the FK's ON DELETE
     * RESTRICT to surface a raw SQL error to the client.
     */
    public function userCount(int $roleId): int
    {
        return (int) $this->fetchColumn(
            'SELECT COUNT(*) FROM users WHERE role_id = :role AND deleted_at IS NULL',
            ['role' => $roleId],
        );
    }

    /**
     * @param array<string, mixed> $attributes name, slug, level, description; is_system always 0 here
     */
    public function create(array $attributes): int
    {
        return $this->insert('roles', $attributes + ['is_system' => 0]);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public function update(int $id, array $attributes): void
    {
        if ($attributes === []) {
            return;
        }

        $assignments = implode(
            ', ',
            array_map(static fn (string $c): string => sprintf('%s = :%s', $c, $c), array_keys($attributes)),
        );

        $this->execute(sprintf('UPDATE roles SET %s WHERE id = :id', $assignments), $attributes + ['id' => $id]);
    }

    public function delete(int $id): void
    {
        $this->execute('DELETE FROM roles WHERE id = :id', ['id' => $id]);
    }
}
