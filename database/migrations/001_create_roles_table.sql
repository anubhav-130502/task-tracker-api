-- Migration: create_roles_table
-- Global (system-wide) roles. Also reused by project_members to express a
-- user's role *within* a single project, so a global Employee can still be a
-- Manager on one project without duplicating the role vocabulary.

-- @UP
CREATE TABLE roles (
    id          TINYINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name        VARCHAR(50)      NOT NULL,
    slug        VARCHAR(50)      NOT NULL,
    description VARCHAR(255)         NULL DEFAULT NULL,
    level       TINYINT UNSIGNED NOT NULL DEFAULT 10 COMMENT 'Higher wins when comparing privileges',
    is_system   TINYINT(1)       NOT NULL DEFAULT 0 COMMENT 'System roles cannot be deleted by users',
    created_at  TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_roles_slug (slug),
    UNIQUE KEY uq_roles_name (name),
    KEY idx_roles_level (level)
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- @DOWN
DROP TABLE IF EXISTS roles;
