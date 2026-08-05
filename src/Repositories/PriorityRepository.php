<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Priority;

/**
 * Reads and writes the `priorities` lookup table.
 *
 * Unlike Role, no policy anywhere hard-codes a priority slug - `priority_id`
 * on tasks is a pure FK, compared only by id/level - so this table can be
 * fully managed without the system/custom split RoleRepository needs.
 */
final class PriorityRepository extends AbstractRepository
{
    private const SELECT = 'SELECT id, name, slug, level, color, icon, is_default FROM priorities';

    /**
     * @return list<Priority>
     */
    public function all(): array
    {
        $rows = $this->fetchAll(self::SELECT . ' ORDER BY level ASC');

        return array_map(static fn (array $row): Priority => Priority::fromArray($row), $rows);
    }

    public function exists(int $id): bool
    {
        return (bool) $this->fetchColumn('SELECT 1 FROM priorities WHERE id = :id LIMIT 1', ['id' => $id]);
    }

    public function findById(int $id): ?Priority
    {
        $row = $this->fetchOne(self::SELECT . ' WHERE id = :id LIMIT 1', ['id' => $id]);

        return $row === null ? null : Priority::fromArray($row);
    }

    /**
     * The priority a task gets when the client specifies none.
     */
    public function defaultId(): int
    {
        $id = $this->fetchColumn('SELECT id FROM priorities WHERE is_default = 1 ORDER BY id ASC LIMIT 1');

        return $id === false || $id === null ? 1 : (int) $id;
    }

    public function slugTaken(string $slug, ?int $exceptId = null): bool
    {
        return $this->columnTaken('slug', $slug, $exceptId);
    }

    public function nameTaken(string $name, ?int $exceptId = null): bool
    {
        return $this->columnTaken('name', $name, $exceptId);
    }

    /**
     * `level` is UNIQUE too (see the migration) - it is what sort order and
     * "higher than" comparisons key off, so two priorities can never tie.
     */
    public function levelTaken(int $level, ?int $exceptId = null): bool
    {
        return $this->columnTaken('level', $level, $exceptId);
    }

    private function columnTaken(string $column, string|int $value, ?int $exceptId): bool
    {
        $sql      = "SELECT 1 FROM priorities WHERE {$column} = :value";
        $bindings = ['value' => $value];

        if ($exceptId !== null) {
            $sql .= ' AND id <> :id';
            $bindings['id'] = $exceptId;
        }

        return (bool) $this->fetchColumn($sql . ' LIMIT 1', $bindings);
    }

    /**
     * Tasks currently set to this priority - PriorityService blocks
     * deletion while this is non-zero, same rationale as
     * RoleRepository::userCount.
     */
    public function taskCount(int $priorityId): int
    {
        return (int) $this->fetchColumn(
            'SELECT COUNT(*) FROM tasks WHERE priority_id = :priority AND deleted_at IS NULL',
            ['priority' => $priorityId],
        );
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public function create(array $attributes): int
    {
        return $this->insert('priorities', $attributes);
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

        $this->execute(sprintf('UPDATE priorities SET %s WHERE id = :id', $assignments), $attributes + ['id' => $id]);
    }

    public function delete(int $id): void
    {
        $this->execute('DELETE FROM priorities WHERE id = :id', ['id' => $id]);
    }

    /**
     * Clears is_default from every OTHER row before a new default is set -
     * exactly one priority may be the default at a time.
     */
    public function clearDefaultExcept(int $id): void
    {
        $this->execute('UPDATE priorities SET is_default = 0 WHERE id <> :id', ['id' => $id]);
    }
}
