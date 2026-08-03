-- Migration: create_activity_logs_table
--
-- Append-only audit trail. Intentionally has NO updated_at and NO deleted_at:
-- an audit row that can be edited or hidden is not an audit row.
--
-- subject_type/subject_id is a deliberate polymorphic pointer with no FK. This
-- is the one place that trade-off is correct: the log must survive the deletion
-- of whatever it describes, which a foreign key would actively prevent.

-- @UP
CREATE TABLE activity_logs (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id      BIGINT UNSIGNED     NULL DEFAULT NULL COMMENT 'NULL for system generated events',
    project_id   BIGINT UNSIGNED     NULL DEFAULT NULL COMMENT 'Denormalised so a project feed needs no joins',
    subject_type VARCHAR(50)     NOT NULL COMMENT 'task, comment, project, board, ...',
    subject_id   BIGINT UNSIGNED NOT NULL,
    action       VARCHAR(50)     NOT NULL COMMENT 'created, updated, status_changed, deleted, ...',
    description  VARCHAR(255)        NULL DEFAULT NULL COMMENT 'Pre-rendered human readable summary',
    changes      JSON                NULL COMMENT 'Shape: {"before": {...}, "after": {...}}',
    ip_address   VARBINARY(16)       NULL DEFAULT NULL,
    user_agent   VARCHAR(255)        NULL DEFAULT NULL,
    created_at   TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_activity_logs_subject (subject_type, subject_id, created_at),
    KEY idx_activity_logs_project_time (project_id, created_at),
    KEY idx_activity_logs_user_time (user_id, created_at),
    KEY idx_activity_logs_created (created_at),
    CONSTRAINT fk_activity_logs_user FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_activity_logs_project FOREIGN KEY (project_id) REFERENCES projects (id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- @DOWN
DROP TABLE IF EXISTS activity_logs;
