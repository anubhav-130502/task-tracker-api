-- Migration: backfill_board_members_from_project_members
--
-- board_members (018_create_board_members_table.sql) was introduced with no
-- backfill, so every board that existed before that migration - and any
-- board whose members were never explicitly managed since - has zero rows
-- here even though its project has real members. ProjectService::addMember,
-- ProjectService::update (ownership transfer) and BoardService::create now
-- keep board_members in sync with project_members going forward; this is the
-- one-time catch-up for data that already existed before that behaviour
-- shipped, so every existing board's assignee list reflects its project's
-- members immediately rather than only after someone is re-added.

-- @UP
INSERT IGNORE INTO board_members (board_id, user_id, added_by)
SELECT b.id, pm.user_id, pm.invited_by
FROM boards b
INNER JOIN project_members pm ON pm.project_id = b.project_id
WHERE b.deleted_at IS NULL;

-- @DOWN
-- Not reversible: a backfilled row is indistinguishable from one a manager
-- added by hand through the board members UI afterwards, so there is nothing
-- safe to delete here.
DO 0;
