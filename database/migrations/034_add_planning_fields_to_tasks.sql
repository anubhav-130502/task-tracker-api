-- Migration: add_planning_fields_to_tasks
--
--   story_points  relative size (0.5 steps allowed); null = not estimated
--   epic_id       the epic (a task of type 'epic', same project) this belongs to
--   sprint_id     the sprint it is planned into; null = in the backlog

-- @UP
ALTER TABLE tasks
    ADD COLUMN story_points DECIMAL(5, 1) UNSIGNED NULL DEFAULT NULL AFTER spent_minutes,
    ADD COLUMN epic_id      BIGINT UNSIGNED        NULL DEFAULT NULL AFTER parent_task_id,
    ADD COLUMN sprint_id    BIGINT UNSIGNED        NULL DEFAULT NULL AFTER epic_id,
    ADD KEY idx_tasks_epic (epic_id),
    ADD KEY idx_tasks_sprint (sprint_id),
    ADD CONSTRAINT fk_tasks_epic FOREIGN KEY (epic_id) REFERENCES tasks (id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    ADD CONSTRAINT fk_tasks_sprint FOREIGN KEY (sprint_id) REFERENCES sprints (id)
        ON UPDATE CASCADE ON DELETE SET NULL;

-- @DOWN
ALTER TABLE tasks
    DROP FOREIGN KEY fk_tasks_sprint,
    DROP FOREIGN KEY fk_tasks_epic,
    DROP KEY idx_tasks_sprint,
    DROP KEY idx_tasks_epic,
    DROP COLUMN sprint_id,
    DROP COLUMN epic_id,
    DROP COLUMN story_points;
