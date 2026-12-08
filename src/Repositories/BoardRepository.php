<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Board;

final class BoardRepository extends AbstractRepository
{
    /**
     * LEFT JOIN, unlike ProjectRepository's owner join: created_by is nullable
     * (ON DELETE SET NULL), so the creator may legitimately be absent.
     *
     * Counts come from correlated subqueries, matching ProjectRepository, so
     * joining board_members or tasks directly never multiplies rows.
     */
    private const SELECT = "
        SELECT b.id, b.project_id, b.name, b.description, b.type, b.position,
               b.is_default, b.created_by, b.created_at, b.updated_at, b.deleted_at,
               u.uuid AS creator_uuid, u.first_name AS creator_first_name,
               u.last_name AS creator_last_name, u.email AS creator_email,
               (SELECT COUNT(*) FROM board_members bm WHERE bm.board_id = b.id) AS member_count,
               (SELECT COUNT(*) FROM tasks t WHERE t.board_id = b.id AND t.deleted_at IS NULL) AS task_count,
               (SELECT COUNT(*) FROM board_statuses bs WHERE bs.board_id = b.id AND bs.deleted_at IS NULL) AS status_count
        FROM boards b
        LEFT JOIN users u ON u.id = b.created_by
    ";

    /**
     * Every board of a project, in display order. A project typically owns a
     * handful of boards, so this returns the full list rather than a paginated
     * page - unlike users and projects, there is no filter/search/sort surface
     * here because there is nothing meaningful to filter yet.
     *
     * @return list<Board>
     */
    public function forProject(int $projectId): array
    {
        $rows = $this->fetchAll(
            self::SELECT . ' WHERE b.project_id = :project AND b.deleted_at IS NULL
                             ORDER BY b.position ASC, b.id ASC',
            ['project' => $projectId],
        );

        return array_map(static fn (array $row): Board => Board::fromArray($row), $rows);
    }

    public function findById(int $id): ?Board
    {
        $row = $this->fetchOne(self::SELECT . ' WHERE b.id = :id AND b.deleted_at IS NULL LIMIT 1', ['id' => $id]);

        return $row === null ? null : Board::fromArray($row);
    }

    public function countForProject(int $projectId): int
    {
        return (int) $this->fetchColumn(
            'SELECT COUNT(*) FROM boards WHERE project_id = :project AND deleted_at IS NULL',
            ['project' => $projectId],
        );
    }

    public function nameTaken(int $projectId, string $name, ?int $exceptId = null): bool
    {
        $sql      = 'SELECT 1 FROM boards WHERE project_id = :project AND name = :name AND deleted_at IS NULL';
        $bindings = ['project' => $projectId, 'name' => $name];

        if ($exceptId !== null) {
            $sql .= ' AND id <> :id';
            $bindings['id'] = $exceptId;
        }

        return (bool) $this->fetchColumn($sql . ' LIMIT 1', $bindings);
    }

    public function nextPosition(int $projectId): int
    {
        return 1 + (int) $this->fetchColumn(
            'SELECT COALESCE(MAX(position), 0) FROM boards WHERE project_id = :project AND deleted_at IS NULL',
            ['project' => $projectId],
        );
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public function create(array $attributes): int
    {
        return $this->insert('boards', $attributes);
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
            sprintf('UPDATE boards SET %s WHERE id = :id', $assignments),
            $attributes + ['id' => $id],
        );
    }

    /**
     * Take an exclusive row lock on a board until the surrounding transaction
     * ends - the mutex that serialises every card move/create on one board.
     *
     * Ordering cards needs a consistent read-modify-write of whole columns
     * (TaskRepository::idsInStatus then reorder): without this, two people
     * dragging in the same column at once each read the old order and one
     * silently overwrites the other, or positions collide. Locking the board
     * row - rather than the task rows themselves - gives every writer the
     * same single lock to queue on first, so they can never deadlock each
     * other by locking task rows in different orders.
     *
     * Must be called inside a transaction (FOR UPDATE is a no-op otherwise).
     */
    public function lockForUpdate(int $id): void
    {
        $this->fetchColumn('SELECT id FROM boards WHERE id = :id FOR UPDATE', ['id' => $id]);
    }

    public function softDelete(int $id, ?string $deletedAt = null): void
    {
        $this->execute(
            'UPDATE boards SET deleted_at = COALESCE(:at, NOW()) WHERE id = :id AND deleted_at IS NULL',
            ['at' => $deletedAt, 'id' => $id],
        );
    }

    /** Soft-delete every live board of a project, stamped with one shared time (see TaskRepository::softDeleteForBoard). */
    public function softDeleteForProject(int $projectId, string $deletedAt): int
    {
        return $this->execute(
            'UPDATE boards SET deleted_at = :at WHERE project_id = :project AND deleted_at IS NULL',
            ['at' => $deletedAt, 'project' => $projectId],
        );
    }

    /**
     * Unset the current default so a new one can be set - a project must
     * never end up with two boards flagged as default at once.
     */
    public function clearDefault(int $projectId, ?int $exceptId = null): void
    {
        $sql      = "UPDATE boards SET is_default = 0 WHERE project_id = :project AND deleted_at IS NULL";
        $bindings = ['project' => $projectId];

        if ($exceptId !== null) {
            $sql .= ' AND id <> :id';
            $bindings['id'] = $exceptId;
        }

        $this->execute($sql, $bindings);
    }

    public function setDefaultFlag(int $id, bool $isDefault): void
    {
        $this->execute(
            'UPDATE boards SET is_default = :flag WHERE id = :id',
            ['flag' => $isDefault ? 1 : 0, 'id' => $id],
        );
    }

    /**
     * The board that should become the new default after the current default
     * is deleted - the longest-standing remaining board.
     */
    public function earliestRemaining(int $projectId, int $excludingId): ?int
    {
        $id = $this->fetchColumn(
            'SELECT id FROM boards
             WHERE project_id = :project AND deleted_at IS NULL AND id <> :excluding
             ORDER BY position ASC, id ASC
             LIMIT 1',
            ['project' => $projectId, 'excluding' => $excludingId],
        );

        return $id === false || $id === null ? null : (int) $id;
    }
}
