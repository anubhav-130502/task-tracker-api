-- Migration: create_sprints_table
--
-- Time-boxed iterations of a scrum board. A board has any number of planned
-- sprints, at most one active, and its closed history (for velocity).
--
--   committed_points   story points in the sprint when it was started
--   completed_points   points resolved as done when it was completed
--   incomplete_points  points still open when it was completed (those issues
--                      moved on to the backlog or another sprint)

-- @UP
CREATE TABLE sprints (
    id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    board_id          BIGINT UNSIGNED NOT NULL,
    name              VARCHAR(120)    NOT NULL,
    goal              VARCHAR(500)        NULL DEFAULT NULL,
    state             ENUM('planned', 'active', 'closed') NOT NULL DEFAULT 'planned',
    start_date        DATE                NULL DEFAULT NULL,
    end_date          DATE                NULL DEFAULT NULL,
    started_at        TIMESTAMP           NULL DEFAULT NULL,
    completed_at      TIMESTAMP           NULL DEFAULT NULL,
    committed_points  DECIMAL(8, 1)       NULL DEFAULT NULL,
    completed_points  DECIMAL(8, 1)       NULL DEFAULT NULL,
    incomplete_points DECIMAL(8, 1)       NULL DEFAULT NULL,
    created_by        BIGINT UNSIGNED     NULL DEFAULT NULL,
    created_at        TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_sprints_board_state (board_id, state),
    CONSTRAINT fk_sprints_board FOREIGN KEY (board_id) REFERENCES boards (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_sprints_creator FOREIGN KEY (created_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- @DOWN
DROP TABLE IF EXISTS sprints;
