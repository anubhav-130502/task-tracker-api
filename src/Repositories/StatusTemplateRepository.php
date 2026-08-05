<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * Reads and writes `board_status_templates` - the reference column sets
 * (Backlog/Todo/In Progress/.../Done) copied into a new board's own
 * `board_statuses` row set at creation time (see
 * BoardStatusRepository::seedDefaultsFor). Plain arrays rather than a model,
 * matching BoardStatusRepository's own convention for this sibling table.
 */
final class StatusTemplateRepository extends AbstractRepository
{
    private const SELECT = 'SELECT id, name, slug, category, color, position, is_default, is_final, board_type
                             FROM board_status_templates';

    /**
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        return $this->fetchAll(self::SELECT . ' ORDER BY board_type ASC, position ASC');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function forBoardType(string $boardType): array
    {
        return $this->fetchAll(
            self::SELECT . ' WHERE board_type = :type ORDER BY position ASC',
            ['type' => $boardType],
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        return $this->fetchOne(self::SELECT . ' WHERE id = :id LIMIT 1', ['id' => $id]);
    }

    public function slugTaken(string $boardType, string $slug, ?int $exceptId = null): bool
    {
        $sql      = 'SELECT 1 FROM board_status_templates WHERE board_type = :type AND slug = :slug';
        $bindings = ['type' => $boardType, 'slug' => $slug];

        if ($exceptId !== null) {
            $sql .= ' AND id <> :id';
            $bindings['id'] = $exceptId;
        }

        return (bool) $this->fetchColumn($sql . ' LIMIT 1', $bindings);
    }

    public function nextPosition(string $boardType): int
    {
        return 1 + (int) $this->fetchColumn(
            'SELECT COALESCE(MAX(position), -1) FROM board_status_templates WHERE board_type = :type',
            ['type' => $boardType],
        );
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public function create(array $attributes): int
    {
        return $this->insert('board_status_templates', $attributes);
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

        $this->execute(
            sprintf('UPDATE board_status_templates SET %s WHERE id = :id', $assignments),
            $attributes + ['id' => $id],
        );
    }

    public function delete(int $id): void
    {
        $this->execute('DELETE FROM board_status_templates WHERE id = :id', ['id' => $id]);
    }

    public function clearDefaultExcept(string $boardType, int $id): void
    {
        $this->execute(
            'UPDATE board_status_templates SET is_default = 0 WHERE board_type = :type AND id <> :id',
            ['type' => $boardType, 'id' => $id],
        );
    }
}
