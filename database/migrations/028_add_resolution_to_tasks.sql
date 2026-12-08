-- Migration: add_resolution_to_tasks
--
-- "Done" used to mean only "the card sits in a column marked final", so a
-- card closed as a duplicate, or one the team decided not to do, counted as
-- delivered work in every report. A card now carries HOW it was closed:
-- set when it enters a final column, cleared when it leaves one again.
--
-- Reports count resolution = 'done' as completed; any resolution at all
-- means "closed" (no longer open or overdue).
--
-- Existing cards in a final column are backfilled as 'done' - what every
-- report already assumed they were.

-- @UP
ALTER TABLE tasks
    ADD COLUMN resolution ENUM('done', 'wont_do', 'duplicate', 'cannot_reproduce') NULL DEFAULT NULL
        COMMENT 'How the card was closed; NULL while it is open'
        AFTER completed_at,
    ADD KEY idx_tasks_resolution (resolution);

UPDATE tasks t
INNER JOIN board_statuses bs ON bs.id = t.board_status_id
SET t.resolution = 'done',
    t.completed_at = COALESCE(t.completed_at, t.updated_at)
WHERE bs.is_final = 1;

-- @DOWN
ALTER TABLE tasks DROP KEY idx_tasks_resolution, DROP COLUMN resolution;
