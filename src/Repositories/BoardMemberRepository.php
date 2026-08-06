<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\BoardMember;

final class BoardMemberRepository extends AbstractRepository
{
    /**
     * The project role is joined in (via the board's own project_members) so
     * the UI can show what a board member is actually authorised to do,
     * without a second round trip.
     */
    private const SELECT = '
        SELECT bm.id, bm.board_id, bm.user_id, bm.created_at AS joined_at,
               u.uuid AS user_uuid, u.first_name, u.last_name, u.email,
               u.job_title, u.status AS user_status,
               pr.name AS project_role_name, pr.slug AS project_role_slug, pr.level AS project_role_level
        FROM board_members bm
        INNER JOIN users u ON u.id = bm.user_id
        INNER JOIN boards b ON b.id = bm.board_id
        LEFT JOIN project_members pm ON pm.project_id = b.project_id AND pm.user_id = bm.user_id
        LEFT JOIN roles pr ON pr.id = pm.role_id
    ';

    /**
     * @return list<BoardMember>
     */
    public function forBoard(int $boardId): array
    {
        $rows = $this->fetchAll(
            self::SELECT . ' WHERE bm.board_id = :board AND u.deleted_at IS NULL
                             ORDER BY pr.level DESC, u.first_name ASC',
            ['board' => $boardId],
        );

        return array_map(static fn (array $row): BoardMember => BoardMember::fromArray($row), $rows);
    }

    public function exists(int $boardId, int $userId): bool
    {
        return (bool) $this->fetchColumn(
            'SELECT 1 FROM board_members WHERE board_id = :board AND user_id = :user LIMIT 1',
            ['board' => $boardId, 'user' => $userId],
        );
    }

    public function add(int $boardId, int $userId, ?int $addedBy = null): int
    {
        return $this->insert('board_members', [
            'board_id' => $boardId,
            'user_id'  => $userId,
            'added_by' => $addedBy,
        ]);
    }

    public function remove(int $boardId, int $userId): int
    {
        return $this->execute(
            'DELETE FROM board_members WHERE board_id = :board AND user_id = :user',
            ['board' => $boardId, 'user' => $userId],
        );
    }

    /**
     * Drop a user from every board of one project.
     *
     * There is no foreign key from board_members back to project_members - one
     * cannot be expressed across the join through boards - so this is how
     * ProjectService::removeMember keeps board membership from silently
     * outliving project membership.
     */
    public function removeUserFromProjectBoards(int $projectId, int $userId): int
    {
        return $this->execute(
            'DELETE bm FROM board_members bm
             INNER JOIN boards b ON b.id = bm.board_id
             WHERE b.project_id = :project AND bm.user_id = :user',
            ['project' => $projectId, 'user' => $userId],
        );
    }

    /**
     * Add one user to every (non-deleted) board of one project.
     *
     * Mirrors removeUserFromProjectBoards() above: project membership implies
     * board membership everywhere in that project, so ProjectService::addMember
     * (and ownership transfer in ProjectService::update) call this to keep new
     * project members immediately assignable on all of the project's existing
     * boards, not just future ones.
     */
    public function addUserToProjectBoards(int $projectId, int $userId, ?int $addedBy = null): int
    {
        return $this->execute(
            'INSERT IGNORE INTO board_members (board_id, user_id, added_by)
             SELECT b.id, :user, :added_by
             FROM boards b
             WHERE b.project_id = :project AND b.deleted_at IS NULL',
            ['project' => $projectId, 'user' => $userId, 'added_by' => $addedBy],
        );
    }

    /**
     * Seed a newly created board with every current member of its project.
     *
     * The counterpart to addUserToProjectBoards() above: that keeps existing
     * boards in sync when someone joins the project, this keeps a brand new
     * board in sync with everyone already on the project. Called once from
     * BoardService::create(), right after the board itself is inserted.
     */
    public function addAllProjectMembersToBoard(int $boardId, int $projectId, ?int $addedBy = null): int
    {
        return $this->execute(
            'INSERT IGNORE INTO board_members (board_id, user_id, added_by)
             SELECT :board, pm.user_id, :added_by
             FROM project_members pm
             WHERE pm.project_id = :project',
            ['board' => $boardId, 'project' => $projectId, 'added_by' => $addedBy],
        );
    }
}
