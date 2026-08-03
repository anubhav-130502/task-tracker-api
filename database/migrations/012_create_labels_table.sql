-- Migration: create_labels_table
--
-- Labels are scoped to a project rather than global, so two teams can both have
-- a "urgent" label with different colours and neither pollutes the other's
-- autocomplete.

-- @UP
CREATE TABLE labels (
    id          BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    project_id  BIGINT UNSIGNED  NOT NULL,
    name        VARCHAR(50)      NOT NULL,
    slug        VARCHAR(50)      NOT NULL,
    color       CHAR(7)          NOT NULL DEFAULT '#64748B',
    description VARCHAR(255)         NULL DEFAULT NULL,
    created_by  BIGINT UNSIGNED      NULL DEFAULT NULL,
    created_at  TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at  TIMESTAMP            NULL DEFAULT NULL,
    active_flag TINYINT UNSIGNED GENERATED ALWAYS AS (IF(deleted_at IS NULL, 1, NULL)) STORED,
    PRIMARY KEY (id),
    UNIQUE KEY uq_labels_project_slug_active (project_id, slug, active_flag),
    KEY idx_labels_project (project_id),
    KEY idx_labels_created_by (created_by),
    KEY idx_labels_deleted (deleted_at),
    CONSTRAINT fk_labels_project FOREIGN KEY (project_id) REFERENCES projects (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_labels_created_by FOREIGN KEY (created_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- @DOWN
DROP TABLE IF EXISTS labels;
