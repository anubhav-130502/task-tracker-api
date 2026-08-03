-- Migration: create_tasks_table
--
-- The hot table of the schema. Notes on the deliberate choices:
--
--  * project_id is denormalised alongside board_id (board already implies the
--    project). It is kept because almost every authorisation check and listing
--    query filters by project, and the alternative is a join on every request.
--    Integrity is held by fk_tasks_board plus the application always writing
--    both from the same board row.
--  * board_status_id uses ON DELETE RESTRICT: a column that still holds tasks
--    cannot be dropped until they are moved.
--  * assignee_id is SET NULL so removing a person never destroys their tasks,
--    while reporter_id is RESTRICT so authorship cannot silently vanish.
--  * UNIQUE(project_id, task_number) has no active_flag: task numbers are never
--    reused, so a soft-deleted TT-14 must keep blocking a second TT-14.

-- @UP
CREATE TABLE tasks (
    id               BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    uuid             CHAR(36)         NOT NULL,
    project_id       BIGINT UNSIGNED  NOT NULL,
    board_id         BIGINT UNSIGNED  NOT NULL,
    board_status_id  BIGINT UNSIGNED  NOT NULL,
    priority_id      TINYINT UNSIGNED NOT NULL,
    parent_task_id   BIGINT UNSIGNED      NULL DEFAULT NULL COMMENT 'Self reference for subtasks',
    reporter_id      BIGINT UNSIGNED  NOT NULL COMMENT 'Who raised it',
    assignee_id      BIGINT UNSIGNED      NULL DEFAULT NULL COMMENT 'Who owns it now',
    task_number      INT UNSIGNED     NOT NULL COMMENT 'Project-local number rendered as CODE-number',
    title            VARCHAR(255)     NOT NULL,
    description      MEDIUMTEXT           NULL,
    type             ENUM('task', 'bug', 'story', 'epic') NOT NULL DEFAULT 'task',
    position         INT UNSIGNED     NOT NULL DEFAULT 0 COMMENT 'Manual ordering inside a status column',
    estimate_minutes INT UNSIGNED         NULL DEFAULT NULL,
    spent_minutes    INT UNSIGNED     NOT NULL DEFAULT 0,
    start_date       DATE                 NULL DEFAULT NULL,
    due_date         DATE                 NULL DEFAULT NULL,
    completed_at     TIMESTAMP            NULL DEFAULT NULL COMMENT 'Stamped when entering an is_final status',
    created_at       TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at       TIMESTAMP            NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_tasks_uuid (uuid),
    UNIQUE KEY uq_tasks_project_number (project_id, task_number),
    KEY idx_tasks_board_column (board_id, board_status_id, position),
    KEY idx_tasks_project_deleted (project_id, deleted_at),
    KEY idx_tasks_assignee_open (assignee_id, deleted_at, due_date),
    KEY idx_tasks_reporter (reporter_id),
    KEY idx_tasks_priority (priority_id),
    KEY idx_tasks_parent (parent_task_id),
    KEY idx_tasks_due_date (due_date),
    KEY idx_tasks_status (board_status_id),
    FULLTEXT KEY ft_tasks_search (title, description),
    CONSTRAINT fk_tasks_project FOREIGN KEY (project_id) REFERENCES projects (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_tasks_board FOREIGN KEY (board_id) REFERENCES boards (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_tasks_board_status FOREIGN KEY (board_status_id) REFERENCES board_statuses (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_tasks_priority FOREIGN KEY (priority_id) REFERENCES priorities (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_tasks_parent FOREIGN KEY (parent_task_id) REFERENCES tasks (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_tasks_reporter FOREIGN KEY (reporter_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_tasks_assignee FOREIGN KEY (assignee_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- @DOWN
DROP TABLE IF EXISTS tasks;
