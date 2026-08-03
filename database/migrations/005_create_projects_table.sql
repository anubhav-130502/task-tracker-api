-- Migration: create_projects_table
--
-- `code` is the short prefix used to build human task keys (TT-101), so it is
-- unique among live projects via the same generated-column trick used on users.
-- `task_sequence` is the per-project counter the application increments inside
-- the same transaction that inserts a task, giving gap-free, project-local
-- numbering without a global lock.

-- @UP
CREATE TABLE projects (
    id            BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    uuid          CHAR(36)         NOT NULL,
    owner_id      BIGINT UNSIGNED  NOT NULL COMMENT 'RESTRICT: ownership must be reassigned before purge',
    code          VARCHAR(16)      NOT NULL COMMENT 'Short key prefix, e.g. TT',
    name          VARCHAR(150)     NOT NULL,
    description   TEXT                 NULL,
    color         CHAR(7)          NOT NULL DEFAULT '#2563EB',
    status        ENUM('planning', 'active', 'on_hold', 'completed', 'archived') NOT NULL DEFAULT 'active',
    is_private    TINYINT(1)       NOT NULL DEFAULT 1,
    start_date    DATE                 NULL DEFAULT NULL,
    due_date      DATE                 NULL DEFAULT NULL,
    task_sequence INT UNSIGNED     NOT NULL DEFAULT 0 COMMENT 'Last issued task_number for this project',
    created_at    TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at    TIMESTAMP            NULL DEFAULT NULL,
    active_flag   TINYINT UNSIGNED GENERATED ALWAYS AS (IF(deleted_at IS NULL, 1, NULL)) STORED,
    PRIMARY KEY (id),
    UNIQUE KEY uq_projects_uuid (uuid),
    UNIQUE KEY uq_projects_code_active (code, active_flag),
    KEY idx_projects_owner (owner_id),
    KEY idx_projects_status_deleted (status, deleted_at),
    KEY idx_projects_deleted (deleted_at),
    CONSTRAINT fk_projects_owner FOREIGN KEY (owner_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- @DOWN
DROP TABLE IF EXISTS projects;
