-- Migration: soft_delete_orphaned_board_tasks
--
-- Until now, deleting a board or a project soft-deleted only that one row:
-- the board's tasks (and a project's boards) stayed live, so they kept
-- appearing in the project-wide task list, the dashboard, reports and search,
-- and were still editable via /tasks/{id}. BoardService::delete and
-- ProjectService::delete now cascade the soft delete themselves; this is the
-- one-time catch-up for rows orphaned before that change shipped.
--
-- Each child takes its parent's own deleted_at, so the cleaned-up rows share
-- one timestamp with whatever was deleted - the same convention the services
-- now follow.

-- @UP
UPDATE boards b
INNER JOIN projects p ON p.id = b.project_id
SET b.deleted_at = p.deleted_at
WHERE p.deleted_at IS NOT NULL AND b.deleted_at IS NULL;

UPDATE tasks t
INNER JOIN boards b ON b.id = t.board_id
SET t.deleted_at = b.deleted_at
WHERE b.deleted_at IS NOT NULL AND t.deleted_at IS NULL;

UPDATE tasks t
INNER JOIN projects p ON p.id = t.project_id
SET t.deleted_at = p.deleted_at
WHERE p.deleted_at IS NOT NULL AND t.deleted_at IS NULL;

-- @DOWN
-- Not reversible: a cleaned-up row is indistinguishable from one deleted
-- through the API afterwards, and un-deleting tasks of a deleted board would
-- only reintroduce the bug. Rolling back is a deliberate no-op.
DO 0;
