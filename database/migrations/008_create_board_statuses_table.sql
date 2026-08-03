-- Migration: create_board_statuses_table
--
-- The columns of a board. Each board owns its own status rows so one project
-- can add "Blocked" without affecting any other board.
--
-- `category` groups arbitrary user-named columns into the three semantics that
-- reporting needs (todo / in_progress / done), so cycle-time and burndown
-- queries never have to string-match column names.

-- @UP
CREATE TABLE board_statuses (
    id          BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    board_id    BIGINT UNSIGNED  NOT NULL,
    name        VARCHAR(100)     NOT NULL,
    slug        VARCHAR(100)     NOT NULL,
    category    ENUM('todo', 'in_progress', 'done') NOT NULL DEFAULT 'todo',
    color       CHAR(7)          NOT NULL DEFAULT '#94A3B8',
    position    SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Left-to-right column order',
    wip_limit   SMALLINT UNSIGNED    NULL DEFAULT NULL COMMENT 'NULL = unlimited work in progress',
    is_default  TINYINT(1)       NOT NULL DEFAULT 0 COMMENT 'Column new tasks land in',
    is_final    TINYINT(1)       NOT NULL DEFAULT 0 COMMENT 'Reaching it stamps tasks.completed_at',
    created_at  TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at  TIMESTAMP            NULL DEFAULT NULL,
    active_flag TINYINT UNSIGNED GENERATED ALWAYS AS (IF(deleted_at IS NULL, 1, NULL)) STORED,
    PRIMARY KEY (id),
    UNIQUE KEY uq_board_statuses_board_slug_active (board_id, slug, active_flag),
    KEY idx_board_statuses_board_position (board_id, position),
    KEY idx_board_statuses_category (category),
    KEY idx_board_statuses_deleted (deleted_at),
    CONSTRAINT fk_board_statuses_board FOREIGN KEY (board_id) REFERENCES boards (id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- @DOWN
DROP TABLE IF EXISTS board_statuses;
