<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * The columns of a board: seeded from a template when the board is created
 * (seedDefaultsFor), then edited per board via BoardColumnService.
 */
final class BoardStatusRepository extends AbstractRepository
{
    /**
     * @return list<array<string, mixed>>
     */
    public function forBoard(int $boardId): array
    {
        return array_map([self::class, 'present'], $this->fetchAll(
            'SELECT id, name, slug, category, color, position, wip_limit, required_fields, is_default, is_final
             FROM board_statuses
             WHERE board_id = :board AND deleted_at IS NULL
             ORDER BY position ASC, id ASC',
            ['board' => $boardId],
        ));
    }

    /**
     * One column, scoped to its board so a status id from a different board
     * can never be used to move a task where it does not belong.
     *
     * @return array<string, mixed>|null
     */
    public function find(int $boardId, int $statusId): ?array
    {
        return $this->fetchOne(
            'SELECT id, name, slug, category, color, position, wip_limit, required_fields, is_default, is_final
             FROM board_statuses
             WHERE id = :id AND board_id = :board AND deleted_at IS NULL
             LIMIT 1',
            ['id' => $statusId, 'board' => $boardId],
        );
    }

    /**
     * The column new tasks land in when the client specifies none.
     *
     * @return array<string, mixed>|null
     */
    public function findDefault(int $boardId): ?array
    {
        return $this->fetchOne(
            'SELECT id, name, slug, category, color, position, wip_limit, required_fields, is_default, is_final
             FROM board_statuses
             WHERE board_id = :board AND deleted_at IS NULL
             ORDER BY is_default DESC, position ASC
             LIMIT 1',
            ['board' => $boardId],
        );
    }

    /**
     * Copies the reference template for one board type into board_statuses,
     * exactly as documented in the board_status_templates seed file.
     */
    public function seedDefaultsFor(int $boardId, string $boardType): void
    {
        $this->execute(
            'INSERT INTO board_statuses (board_id, name, slug, category, color, position, is_default, is_final)
             SELECT :board, name, slug, category, color, position, is_default, is_final
             FROM board_status_templates
             WHERE board_type = :type
             ORDER BY position',
            ['board' => $boardId, 'type' => $boardType],
        );
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public function create(int $boardId, array $attributes): int
    {
        return $this->insert('board_statuses', $attributes + ['board_id' => $boardId]);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public function update(int $id, array $attributes): void
    {
        if ($attributes === []) {
            return;
        }

        $assignments = implode(', ', array_map(
            static fn (string $c): string => sprintf('%s = :%s', $c, $c),
            array_keys($attributes),
        ));

        $this->execute(sprintf('UPDATE board_statuses SET %s WHERE id = :id', $assignments), $attributes + ['id' => $id]);
    }

    public function softDelete(int $id): void
    {
        $this->execute(
            'UPDATE board_statuses SET deleted_at = NOW(), is_default = 0 WHERE id = :id AND deleted_at IS NULL',
            ['id' => $id],
        );
    }

    public function slugTaken(int $boardId, string $slug, ?int $exceptId = null): bool
    {
        return $this->fetchOne(
            'SELECT 1 FROM board_statuses
             WHERE board_id = :board AND slug = :slug AND deleted_at IS NULL AND id <> :except
             LIMIT 1',
            ['board' => $boardId, 'slug' => $slug, 'except' => $exceptId ?? 0],
        ) !== null;
    }

    public function nextPosition(int $boardId): int
    {
        $row = $this->fetchOne(
            'SELECT COALESCE(MAX(position) + 1, 0) AS next FROM board_statuses WHERE board_id = :board AND deleted_at IS NULL',
            ['board' => $boardId],
        );

        return (int) ($row['next'] ?? 0);
    }

    public function clearDefaultExcept(int $boardId, int $keepId): void
    {
        $this->execute(
            'UPDATE board_statuses SET is_default = 0 WHERE board_id = :board AND id <> :keep AND is_default = 1',
            ['board' => $boardId, 'keep' => $keepId],
        );
    }

    /**
     * Number every listed column 0..n-1 in the given order.
     *
     * @param list<int> $orderedIds
     */
    public function reorder(int $boardId, array $orderedIds): void
    {
        foreach ($orderedIds as $position => $id) {
            $this->execute(
                'UPDATE board_statuses SET position = :position WHERE id = :id AND board_id = :board',
                ['position' => $position, 'id' => $id, 'board' => $boardId],
            );
        }
    }

    /**
     * The SET column as a list, e.g. "assignee,resolution" -> ['assignee', 'resolution'].
     *
     * @return list<string>
     */
    public static function requiredFields(mixed $value): array
    {
        return array_values(array_filter(explode(',', (string) $value), static fn (string $f): bool => $f !== ''));
    }

    /**
     * Typed shape of one column for the API.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public static function present(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'name'       => (string) $row['name'],
            'slug'       => (string) $row['slug'],
            'category'   => (string) $row['category'],
            'color'      => (string) $row['color'],
            'position'   => (int) $row['position'],
            'wip_limit'  => $row['wip_limit'] === null ? null : (int) $row['wip_limit'],
            'required_fields' => self::requiredFields($row['required_fields'] ?? ''),
            'is_default' => (bool) $row['is_default'],
            'is_final'   => (bool) $row['is_final'],
        ];
    }
}
