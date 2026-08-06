<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * Reads and writes which of the fixed permission catalog each role has been
 * granted. Admin is never represented here - it always has everything,
 * enforced in code (see roleHasPermission()) - so there is nothing to seed or
 * drift for it, and the Settings > Permissions grid shows its column as fixed.
 */
final class PermissionRepository extends AbstractRepository
{
    /**
     * The full catalog, each row annotated with which roles currently have it -
     * backs the Settings > Permissions grid.
     *
     * @return list<array{
     *     id: int, group_name: string, key: string, label: string,
     *     description: ?string, role_ids: list<int>,
     * }>
     */
    public function matrix(): array
    {
        $permissions = $this->fetchAll(
            'SELECT id, group_name, `key`, label, description
             FROM permissions
             ORDER BY group_name ASC, sort_order ASC, id ASC',
        );

        $grants = $this->fetchAll('SELECT role_id, permission_id FROM role_permissions');

        $roleIdsByPermission = [];

        foreach ($grants as $grant) {
            $roleIdsByPermission[(int) $grant['permission_id']][] = (int) $grant['role_id'];
        }

        return array_map(
            static fn (array $row): array => [
                'id'          => (int) $row['id'],
                'group_name'  => (string) $row['group_name'],
                'key'         => (string) $row['key'],
                'label'       => (string) $row['label'],
                'description' => $row['description'],
                'role_ids'    => $roleIdsByPermission[(int) $row['id']] ?? [],
            ],
            $permissions,
        );
    }

    /**
     * @return list<string> Every permission key granted to this role.
     */
    public function keysForRole(int $roleId): array
    {
        $rows = $this->fetchAll(
            'SELECT p.`key`
             FROM role_permissions rp
             INNER JOIN permissions p ON p.id = rp.permission_id
             WHERE rp.role_id = :role',
            ['role' => $roleId],
        );

        return array_map(static fn (array $row): string => (string) $row['key'], $rows);
    }

    public function roleHasPermission(int $roleId, string $key): bool
    {
        return (bool) $this->fetchColumn(
            'SELECT 1
             FROM role_permissions rp
             INNER JOIN permissions p ON p.id = rp.permission_id
             WHERE rp.role_id = :role AND p.`key` = :key
             LIMIT 1',
            ['role' => $roleId, 'key' => $key],
        );
    }

    public function keyExists(string $key): bool
    {
        return (bool) $this->fetchColumn('SELECT 1 FROM permissions WHERE `key` = :key LIMIT 1', ['key' => $key]);
    }

    /**
     * Replaces the entire grant set for a role in one transaction - simpler
     * and less error-prone than diffing an add/remove delta, and this table
     * is small enough that a full replace costs nothing.
     *
     * @param list<string> $keys
     */
    public function replaceForRole(int $roleId, array $keys, ?int $grantedBy): void
    {
        $this->transaction(function () use ($roleId, $keys, $grantedBy): void {
            $this->execute('DELETE FROM role_permissions WHERE role_id = :role', ['role' => $roleId]);

            $keys = array_values(array_unique($keys));

            if ($keys === []) {
                return;
            }

            $placeholders = implode(', ', array_fill(0, count($keys), '?'));

            $ids = $this->run(
                "SELECT id FROM permissions WHERE `key` IN ($placeholders)",
                array_values($keys),
            )->fetchAll();

            if ($ids === []) {
                return;
            }

            // Native (non-emulated) prepares don't support the same named
            // placeholder appearing more than once in a query - each of
            // role_id/permission_id/granted_by needs its own bound value
            // per row, not one :role/:by shared across every tuple.
            $rows     = [];
            $bindings = [];

            foreach ($ids as $i => $row) {
                $rows[] = "(:role_{$i}, :perm_{$i}, :by_{$i})";
                $bindings["role_{$i}"] = $roleId;
                $bindings["perm_{$i}"] = (int) $row['id'];
                $bindings["by_{$i}"]   = $grantedBy;
            }

            $this->run(
                'INSERT INTO role_permissions (role_id, permission_id, granted_by) VALUES ' . implode(', ', $rows),
                $bindings,
            );
        });
    }
}
