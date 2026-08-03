<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Role;

/**
 * Reads the `roles` lookup table.
 *
 * Roles are reference data seeded by migration, so this is read-only: there is
 * no API for creating roles, and `is_system` marks the three that ship with the
 * product as undeletable.
 */
final class RoleRepository extends AbstractRepository
{
    /**
     * @return list<Role>
     */
    public function all(): array
    {
        $rows = $this->fetchAll(
            'SELECT id, name, slug, level, description FROM roles ORDER BY level DESC',
        );

        return array_map(static fn (array $row): Role => Role::fromArray($row), $rows);
    }

    public function findBySlug(string $slug): ?Role
    {
        $row = $this->fetchOne(
            'SELECT id, name, slug, level, description FROM roles WHERE slug = :slug LIMIT 1',
            ['slug' => $slug],
        );

        return $row === null ? null : Role::fromArray($row);
    }

    public function findById(int $id): ?Role
    {
        $row = $this->fetchOne(
            'SELECT id, name, slug, level, description FROM roles WHERE id = :id LIMIT 1',
            ['id' => $id],
        );

        return $row === null ? null : Role::fromArray($row);
    }
}
