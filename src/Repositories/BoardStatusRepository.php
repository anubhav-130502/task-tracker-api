<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * The columns of a board.
 *
 * Deliberately read-only here (plus the one seeding write): full status-column
 * management - renaming, reordering, adding a "Blocked" column - is a Kanban
 * board UI concern that belongs to a future milestone. This repository exists
 * so a freshly created board is not empty, and so the API can tell a client
 * what its columns are called.
 */
final class BoardStatusRepository extends AbstractRepository
{
    /**
     * @return list<array<string, mixed>>
     */
    public function forBoard(int $boardId): array
    {
        return $this->fetchAll(
            'SELECT id, name, slug, category, color, position, is_default, is_final
             FROM board_statuses
             WHERE board_id = :board AND deleted_at IS NULL
             ORDER BY position ASC',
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
}
