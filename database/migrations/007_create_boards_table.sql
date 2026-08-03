-- Migration: create_boards_table
--
-- A project owns one or more boards (Kanban, Scrum, plain list). Boards cascade
-- from projects: hard-purging a project removes its boards, statuses and tasks.

-- @UP
CREATE TABLE boards (
    id          BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    project_id  BIGINT UNSIGNED  NOT NULL,
    name        VARCHAR(150)     NOT NULL,
    description VARCHAR(500)         NULL DEFAULT NULL,
    type        ENUM('kanban', 'scrum', 'list') NOT NULL DEFAULT 'kanban',
    position    SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Display order within the project',
    is_default  TINYINT(1)       NOT NULL DEFAULT 0 COMMENT 'Board opened when the project is entered',
    created_by  BIGINT UNSIGNED      NULL DEFAULT NULL,
    created_at  TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at  TIMESTAMP            NULL DEFAULT NULL,
    active_flag TINYINT UNSIGNED GENERATED ALWAYS AS (IF(deleted_at IS NULL, 1, NULL)) STORED,
    PRIMARY KEY (id),
    UNIQUE KEY uq_boards_project_name_active (project_id, name, active_flag),
    KEY idx_boards_project_position (project_id, position),
    KEY idx_boards_created_by (created_by),
    KEY idx_boards_deleted (deleted_at),
    CONSTRAINT fk_boards_project FOREIGN KEY (project_id) REFERENCES projects (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_boards_created_by FOREIGN KEY (created_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- @DOWN
DROP TABLE IF EXISTS boards;
