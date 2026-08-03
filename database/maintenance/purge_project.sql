-- Maintenance: hard-purge a project and everything under it.
--
-- WHY THIS SCRIPT EXISTS
-- ----------------------
-- `DELETE FROM projects WHERE id = ?` on its own FAILS with error 1451.
--
-- A project cascades down two independent paths at the same time:
--
--     projects -> tasks                      (ON DELETE CASCADE)
--     projects -> boards -> board_statuses   (ON DELETE CASCADE)
--
-- and tasks.board_status_id is ON DELETE RESTRICT, because dropping a Kanban
-- column that still holds tasks must never silently destroy them. MySQL does
-- not guarantee the order in which parallel cascade paths run, so if the
-- board_statuses branch is processed first, the RESTRICT aborts the whole
-- statement.
--
-- Deleting the tasks explicitly first removes the RESTRICT dependency, after
-- which the project delete cascades cleanly. The RESTRICT is kept deliberately:
-- it is the correct rule for the far more common operation (deleting one
-- column), and this ordered purge is the rare admin path.
--
-- NOTE: normal application flow SOFT deletes a project (SET deleted_at = NOW()).
-- This script is for genuine erasure only - data-retention requests, tearing
-- down test fixtures - and cannot be undone.
--
-- USAGE
--   mysql -u user -p task_tracker < database/maintenance/purge_project.sql
-- after setting the target below, or run the two DELETEs from application code
-- inside one transaction.

-- The schema is utf8mb4_unicode_ci, but MySQL 8 clients default to
-- utf8mb4_0900_ai_ci. A string user variable inherits the connection collation
-- and has the same coercibility as a column, so comparing the two raises
-- error 1267. Pinning the connection collation avoids it. (The application is
-- already immune: Database::options() sends the same statement via
-- MYSQL_ATTR_INIT_COMMAND on every connection.)
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

SET @project_code = 'TT';

SET @project_id = (SELECT id FROM projects WHERE code = @project_code);

START TRANSACTION;

-- 1. Tasks first. This cascades task_labels, comments, attachments,
--    notifications and any subtasks via the tasks self reference.
DELETE FROM tasks WHERE project_id = @project_id;

-- 2. Now the project. Cascades boards -> board_statuses, plus labels,
--    project_members, activity_logs and project-scoped notifications.
DELETE FROM projects WHERE id = @project_id;

COMMIT;

SELECT CONCAT('Purged project ', @project_code) AS result;
