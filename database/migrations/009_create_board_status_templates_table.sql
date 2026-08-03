-- Migration: create_board_status_templates_table
--
-- NOT in the original table list, added because "default board statuses" has to
-- live somewhere reusable. Board statuses are per-board rows, so the six
-- defaults are stored here once and COPIED into board_statuses whenever a board
-- is created. That keeps the default set editable by an admin instead of
-- hard-coded in PHP, and avoids duplicating the list in application code.

-- @UP
CREATE TABLE board_status_templates (
    id         TINYINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    name       VARCHAR(100)      NOT NULL,
    slug       VARCHAR(100)      NOT NULL,
    category   ENUM('todo', 'in_progress', 'done') NOT NULL DEFAULT 'todo',
    color      CHAR(7)           NOT NULL DEFAULT '#94A3B8',
    position   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    is_default TINYINT(1)        NOT NULL DEFAULT 0,
    is_final   TINYINT(1)        NOT NULL DEFAULT 0,
    board_type ENUM('kanban', 'scrum', 'list') NOT NULL DEFAULT 'kanban',
    created_at TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_board_status_templates_type_slug (board_type, slug),
    KEY idx_board_status_templates_position (board_type, position)
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- @DOWN
DROP TABLE IF EXISTS board_status_templates;
