<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * A board's workflow: from each column, which columns a card may move to.
 * A column with no rows is unrestricted (see migration 030).
 */
final class BoardStatusTransitionRepository extends AbstractRepository
{
    /**
     * Every restricted column of a board and where its cards may go.
     *
     * @return list<array{from_status_id: int, to_status_ids: list<int>}>
     */
    public function forBoard(int $boardId): array
    {
        $rows = $this->fetchAll(
            'SELECT t.from_status_id, t.to_status_id
             FROM board_status_transitions t
             INNER JOIN board_statuses f ON f.id = t.from_status_id AND f.deleted_at IS NULL
             INNER JOIN board_statuses s ON s.id = t.to_status_id AND s.deleted_at IS NULL
             WHERE t.board_id = :board
             ORDER BY f.position ASC, t.from_status_id ASC, s.position ASC',
            ['board' => $boardId],
        );

        $byFrom = [];

        foreach ($rows as $row) {
            $byFrom[(int) $row['from_status_id']][] = (int) $row['to_status_id'];
        }

        $result = [];

        foreach ($byFrom as $from => $targets) {
            $result[] = ['from_status_id' => $from, 'to_status_ids' => $targets];
        }

        return $result;
    }

    /**
     * Where a card in this column may go; an empty list means anywhere.
     *
     * @return list<int>
     */
    public function allowedFrom(int $fromStatusId): array
    {
        $rows = $this->fetchAll(
            'SELECT t.to_status_id
             FROM board_status_transitions t
             INNER JOIN board_statuses s ON s.id = t.to_status_id AND s.deleted_at IS NULL
             WHERE t.from_status_id = :from',
            ['from' => $fromStatusId],
        );

        return array_map(static fn (array $row): int => (int) $row['to_status_id'], $rows);
    }

    /**
     * Replace the board's whole workflow.
     *
     * @param array<int, list<int>> $targetsByFrom from status id => allowed target ids (empty = unrestricted)
     */
    public function replaceForBoard(int $boardId, array $targetsByFrom): void
    {
        $this->execute('DELETE FROM board_status_transitions WHERE board_id = :board', ['board' => $boardId]);

        foreach ($targetsByFrom as $from => $targets) {
            foreach (array_unique($targets) as $to) {
                $this->insert('board_status_transitions', [
                    'board_id'       => $boardId,
                    'from_status_id' => $from,
                    'to_status_id'   => $to,
                ]);
            }
        }
    }

    /**
     * A column is being deleted and its cards are going to $toId: every rule
     * that allowed moving INTO the old column now allows moving into $toId
     * instead, so restricted columns don't silently become unrestricted.
     */
    public function retarget(int $fromId, int $toId): void
    {
        $this->execute(
            'INSERT IGNORE INTO board_status_transitions (board_id, from_status_id, to_status_id)
             SELECT board_id, from_status_id, :new_target
             FROM board_status_transitions
             WHERE to_status_id = :old_target AND from_status_id <> :skip_from',
            ['new_target' => $toId, 'old_target' => $fromId, 'skip_from' => $toId],
        );
    }

    /** Forget every rule into or out of a column (it is being deleted). */
    public function deleteForStatus(int $statusId): void
    {
        $this->execute(
            'DELETE FROM board_status_transitions WHERE from_status_id = :from OR to_status_id = :to',
            ['from' => $statusId, 'to' => $statusId],
        );
    }
}
