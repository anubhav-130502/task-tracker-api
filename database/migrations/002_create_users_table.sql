-- Migration: create_users_table
--
-- Soft-deleted. `active_flag` is a generated column that is 1 for live rows and
-- NULL for soft-deleted ones. Because MySQL treats NULLs in a unique index as
-- distinct, UNIQUE (email, active_flag) permits many soft-deleted rows with the
-- same address while still allowing only ONE live account per email.

-- @UP
CREATE TABLE users (
    id                BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    uuid              CHAR(36)         NOT NULL COMMENT 'Public identifier so sequential ids are never exposed',
    role_id           TINYINT UNSIGNED NOT NULL,
    first_name        VARCHAR(100)     NOT NULL,
    last_name         VARCHAR(100)     NOT NULL,
    email             VARCHAR(255)     NOT NULL,
    email_verified_at TIMESTAMP            NULL DEFAULT NULL,
    password_hash     VARCHAR(255)     NOT NULL COMMENT 'password_hash() output, never a plaintext or reversible value',
    avatar_path       VARCHAR(512)         NULL DEFAULT NULL,
    job_title         VARCHAR(100)         NULL DEFAULT NULL,
    timezone          VARCHAR(64)      NOT NULL DEFAULT 'UTC',
    status            ENUM('invited', 'active', 'suspended') NOT NULL DEFAULT 'active',
    last_login_at     TIMESTAMP            NULL DEFAULT NULL,
    created_at        TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at        TIMESTAMP            NULL DEFAULT NULL,
    active_flag       TINYINT UNSIGNED GENERATED ALWAYS AS (IF(deleted_at IS NULL, 1, NULL)) STORED,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_uuid (uuid),
    UNIQUE KEY uq_users_email_active (email, active_flag),
    KEY idx_users_role (role_id),
    KEY idx_users_status_deleted (status, deleted_at),
    KEY idx_users_deleted (deleted_at),
    CONSTRAINT fk_users_role FOREIGN KEY (role_id) REFERENCES roles (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- @DOWN
DROP TABLE IF EXISTS users;
