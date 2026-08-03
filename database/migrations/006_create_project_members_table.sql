-- Migration: create_project_members_table
--
-- Resolves the many-to-many between users and projects, and carries the
-- per-project role. Deliberately NOT soft-deleted: membership is a link, and
-- removing someone is recorded in activity_logs rather than kept as a tombstone
-- (which would also break the UNIQUE(project_id, user_id) guarantee).

-- @UP
CREATE TABLE project_members (
    id         BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    project_id BIGINT UNSIGNED  NOT NULL,
    user_id    BIGINT UNSIGNED  NOT NULL,
    role_id    TINYINT UNSIGNED NOT NULL COMMENT 'Role scoped to THIS project, independent of users.role_id',
    invited_by BIGINT UNSIGNED      NULL DEFAULT NULL,
    joined_at  TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_at TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_project_members_project_user (project_id, user_id),
    KEY idx_project_members_user (user_id),
    KEY idx_project_members_role (role_id),
    KEY idx_project_members_invited_by (invited_by),
    CONSTRAINT fk_project_members_project FOREIGN KEY (project_id) REFERENCES projects (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_project_members_user FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_project_members_role FOREIGN KEY (role_id) REFERENCES roles (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_project_members_invited_by FOREIGN KEY (invited_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- @DOWN
DROP TABLE IF EXISTS project_members;
