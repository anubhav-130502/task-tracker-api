-- =========================================================================
--  Task Tracker - complete database installer
--
--  GENERATED FILE - do not edit by hand.
--  Rebuild with: php bin/build-install-sql.php
--
--  Generated: 2026-12-08 14:13:56 UTC
--  Contents:  27 tables, reference data, demo workspace
--
--  Import via phpMyAdmin: Import tab -> choose this file -> Go
--  Import via CLI:        mysql -u root -p < database/install.sql
-- =========================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET FOREIGN_KEY_CHECKS = 0;
SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';

CREATE DATABASE IF NOT EXISTS `rxconne1_taskio` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `rxconne1_taskio`;

-- -------------------------------------------------------------------------
--  SCHEMA
-- -------------------------------------------------------------------------

-- 001_create_roles_table.sql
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

-- 002_create_users_table.sql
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

-- 003_create_password_resets_table.sql
CREATE TABLE password_resets (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id      BIGINT UNSIGNED NOT NULL,
    token_hash   CHAR(64)        NOT NULL COMMENT 'SHA-256 of the token that was emailed to the user',
    requested_ip VARBINARY(16)       NULL DEFAULT NULL COMMENT 'INET6_ATON packed, IPv4 and IPv6 safe',
    user_agent   VARCHAR(255)        NULL DEFAULT NULL,
    expires_at   TIMESTAMP       NOT NULL,
    used_at      TIMESTAMP           NULL DEFAULT NULL COMMENT 'Set on redemption so a token is single-use',
    created_at   TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_password_resets_token (token_hash),
    KEY idx_password_resets_user (user_id, expires_at),
    KEY idx_password_resets_expiry (expires_at),
    CONSTRAINT fk_password_resets_user FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- 004_create_refresh_tokens_table.sql
CREATE TABLE refresh_tokens (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id    BIGINT UNSIGNED NOT NULL,
    parent_id  BIGINT UNSIGNED     NULL DEFAULT NULL COMMENT 'Token this one replaced during rotation',
    jti        CHAR(32)        NOT NULL COMMENT 'Matches the jti claim inside the JWT',
    token_hash CHAR(64)        NOT NULL COMMENT 'SHA-256 of the refresh token; the raw value is never stored',
    user_agent VARCHAR(255)        NULL DEFAULT NULL,
    ip_address VARBINARY(16)       NULL DEFAULT NULL,
    expires_at TIMESTAMP       NOT NULL,
    revoked_at TIMESTAMP           NULL DEFAULT NULL COMMENT 'Revocation acts as this table soft delete',
    created_at TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_refresh_tokens_jti (jti),
    UNIQUE KEY uq_refresh_tokens_hash (token_hash),
    KEY idx_refresh_tokens_user_active (user_id, revoked_at, expires_at),
    KEY idx_refresh_tokens_expiry (expires_at),
    KEY idx_refresh_tokens_parent (parent_id),
    CONSTRAINT fk_refresh_tokens_user FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_refresh_tokens_parent FOREIGN KEY (parent_id) REFERENCES refresh_tokens (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- 005_create_projects_table.sql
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

-- 006_create_project_members_table.sql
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

-- 007_create_boards_table.sql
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

-- 008_create_board_statuses_table.sql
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

-- 009_create_board_status_templates_table.sql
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

-- 010_create_priorities_table.sql
CREATE TABLE priorities (
    id         TINYINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name       VARCHAR(50)      NOT NULL,
    slug       VARCHAR(50)      NOT NULL,
    level      TINYINT UNSIGNED NOT NULL COMMENT 'Sort weight: 1 = Lowest .. 5 = Highest',
    color      CHAR(7)          NOT NULL DEFAULT '#64748B',
    icon       VARCHAR(50)          NULL DEFAULT NULL,
    is_default TINYINT(1)       NOT NULL DEFAULT 0 COMMENT 'Applied when a task specifies no priority',
    created_at TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_priorities_slug (slug),
    UNIQUE KEY uq_priorities_name (name),
    UNIQUE KEY uq_priorities_level (level),
    KEY idx_priorities_default (is_default)
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- 011_create_tasks_table.sql
CREATE TABLE tasks (
    id               BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    uuid             CHAR(36)         NOT NULL,
    project_id       BIGINT UNSIGNED  NOT NULL,
    board_id         BIGINT UNSIGNED  NOT NULL,
    board_status_id  BIGINT UNSIGNED  NOT NULL,
    priority_id      TINYINT UNSIGNED NOT NULL,
    parent_task_id   BIGINT UNSIGNED      NULL DEFAULT NULL COMMENT 'Self reference for subtasks',
    reporter_id      BIGINT UNSIGNED  NOT NULL COMMENT 'Who raised it',
    assignee_id      BIGINT UNSIGNED      NULL DEFAULT NULL COMMENT 'Who owns it now',
    task_number      INT UNSIGNED     NOT NULL COMMENT 'Project-local number rendered as CODE-number',
    title            VARCHAR(255)     NOT NULL,
    description      MEDIUMTEXT           NULL,
    type             ENUM('task', 'bug', 'story', 'epic') NOT NULL DEFAULT 'task',
    position         INT UNSIGNED     NOT NULL DEFAULT 0 COMMENT 'Manual ordering inside a status column',
    estimate_minutes INT UNSIGNED         NULL DEFAULT NULL,
    spent_minutes    INT UNSIGNED     NOT NULL DEFAULT 0,
    start_date       DATE                 NULL DEFAULT NULL,
    due_date         DATE                 NULL DEFAULT NULL,
    completed_at     TIMESTAMP            NULL DEFAULT NULL COMMENT 'Stamped when entering an is_final status',
    created_at       TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at       TIMESTAMP            NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_tasks_uuid (uuid),
    UNIQUE KEY uq_tasks_project_number (project_id, task_number),
    KEY idx_tasks_board_column (board_id, board_status_id, position),
    KEY idx_tasks_project_deleted (project_id, deleted_at),
    KEY idx_tasks_assignee_open (assignee_id, deleted_at, due_date),
    KEY idx_tasks_reporter (reporter_id),
    KEY idx_tasks_priority (priority_id),
    KEY idx_tasks_parent (parent_task_id),
    KEY idx_tasks_due_date (due_date),
    KEY idx_tasks_status (board_status_id),
    FULLTEXT KEY ft_tasks_search (title, description),
    CONSTRAINT fk_tasks_project FOREIGN KEY (project_id) REFERENCES projects (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_tasks_board FOREIGN KEY (board_id) REFERENCES boards (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_tasks_board_status FOREIGN KEY (board_status_id) REFERENCES board_statuses (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_tasks_priority FOREIGN KEY (priority_id) REFERENCES priorities (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_tasks_parent FOREIGN KEY (parent_task_id) REFERENCES tasks (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_tasks_reporter FOREIGN KEY (reporter_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_tasks_assignee FOREIGN KEY (assignee_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- 012_create_labels_table.sql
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

-- 013_create_task_labels_table.sql
CREATE TABLE task_labels (
    task_id     BIGINT UNSIGNED NOT NULL,
    label_id    BIGINT UNSIGNED NOT NULL,
    assigned_by BIGINT UNSIGNED     NULL DEFAULT NULL,
    created_at  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (task_id, label_id),
    KEY idx_task_labels_label (label_id),
    KEY idx_task_labels_assigned_by (assigned_by),
    CONSTRAINT fk_task_labels_task FOREIGN KEY (task_id) REFERENCES tasks (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_task_labels_label FOREIGN KEY (label_id) REFERENCES labels (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_task_labels_assigned_by FOREIGN KEY (assigned_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- 014_create_comments_table.sql
CREATE TABLE comments (
    id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    task_id           BIGINT UNSIGNED NOT NULL,
    user_id           BIGINT UNSIGNED NOT NULL,
    parent_comment_id BIGINT UNSIGNED     NULL DEFAULT NULL,
    body              TEXT            NOT NULL,
    is_edited         TINYINT(1)      NOT NULL DEFAULT 0,
    edited_at         TIMESTAMP           NULL DEFAULT NULL,
    created_at        TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at        TIMESTAMP           NULL DEFAULT NULL,
    PRIMARY KEY (id),
    KEY idx_comments_task_created (task_id, deleted_at, created_at),
    KEY idx_comments_user (user_id),
    KEY idx_comments_parent (parent_comment_id),
    CONSTRAINT fk_comments_task FOREIGN KEY (task_id) REFERENCES tasks (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_comments_user FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_comments_parent FOREIGN KEY (parent_comment_id) REFERENCES comments (id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- 015_create_attachments_table.sql
CREATE TABLE attachments (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    uuid            CHAR(36)        NOT NULL,
    task_id         BIGINT UNSIGNED     NULL DEFAULT NULL,
    comment_id      BIGINT UNSIGNED     NULL DEFAULT NULL,
    uploaded_by     BIGINT UNSIGNED NOT NULL,
    original_name   VARCHAR(255)    NOT NULL COMMENT 'Name as supplied by the client',
    stored_name     VARCHAR(255)    NOT NULL COMMENT 'Randomised name on disk, never client controlled',
    storage_path    VARCHAR(512)    NOT NULL,
    mime_type       VARCHAR(127)    NOT NULL,
    extension       VARCHAR(20)         NULL DEFAULT NULL,
    size_bytes      BIGINT UNSIGNED NOT NULL DEFAULT 0,
    checksum_sha256 CHAR(64)            NULL DEFAULT NULL COMMENT 'Deduplication and integrity verification',
    created_at      TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at      TIMESTAMP           NULL DEFAULT NULL COMMENT 'Soft delete; a sweeper removes the file later',
    PRIMARY KEY (id),
    UNIQUE KEY uq_attachments_uuid (uuid),
    KEY idx_attachments_task (task_id, deleted_at),
    KEY idx_attachments_comment (comment_id, deleted_at),
    KEY idx_attachments_uploaded_by (uploaded_by),
    KEY idx_attachments_checksum (checksum_sha256),
    CONSTRAINT chk_attachments_single_owner CHECK (
        (task_id IS NOT NULL AND comment_id IS NULL)
        OR (task_id IS NULL AND comment_id IS NOT NULL)
    ),
    
    
    
    CONSTRAINT fk_attachments_task FOREIGN KEY (task_id) REFERENCES tasks (id)
        ON DELETE CASCADE,
    CONSTRAINT fk_attachments_comment FOREIGN KEY (comment_id) REFERENCES comments (id)
        ON DELETE CASCADE,
    CONSTRAINT fk_attachments_uploaded_by FOREIGN KEY (uploaded_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- 016_create_activity_logs_table.sql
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

-- 017_create_notifications_table.sql
CREATE TABLE notifications (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    uuid       CHAR(36)        NOT NULL,
    user_id    BIGINT UNSIGNED NOT NULL COMMENT 'Recipient',
    actor_id   BIGINT UNSIGNED     NULL DEFAULT NULL COMMENT 'Who triggered it',
    project_id BIGINT UNSIGNED     NULL DEFAULT NULL,
    task_id    BIGINT UNSIGNED     NULL DEFAULT NULL,
    type       VARCHAR(60)     NOT NULL COMMENT 'task.assigned, comment.mention, task.due_soon, ...',
    title      VARCHAR(150)    NOT NULL,
    body       VARCHAR(500)        NULL DEFAULT NULL,
    data       JSON                NULL COMMENT 'Extra payload for deep linking',
    channel    ENUM('in_app', 'email', 'both') NOT NULL DEFAULT 'in_app',
    read_at    TIMESTAMP           NULL DEFAULT NULL,
    sent_at    TIMESTAMP           NULL DEFAULT NULL COMMENT 'When the email channel actually dispatched',
    created_at TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_notifications_uuid (uuid),
    KEY idx_notifications_inbox (user_id, read_at, created_at),
    KEY idx_notifications_actor (actor_id),
    KEY idx_notifications_project (project_id),
    KEY idx_notifications_task (task_id),
    KEY idx_notifications_type (type),
    CONSTRAINT fk_notifications_user FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_notifications_actor FOREIGN KEY (actor_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_notifications_project FOREIGN KEY (project_id) REFERENCES projects (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_notifications_task FOREIGN KEY (task_id) REFERENCES tasks (id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- 018_create_board_members_table.sql
CREATE TABLE board_members (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    board_id   BIGINT UNSIGNED NOT NULL,
    user_id    BIGINT UNSIGNED NOT NULL,
    added_by   BIGINT UNSIGNED     NULL DEFAULT NULL,
    created_at TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_board_members_board_user (board_id, user_id),
    KEY idx_board_members_user (user_id),
    KEY idx_board_members_added_by (added_by),
    CONSTRAINT fk_board_members_board FOREIGN KEY (board_id) REFERENCES boards (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_board_members_user FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_board_members_added_by FOREIGN KEY (added_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- 019_add_comments_fulltext_index.sql
ALTER TABLE comments ADD FULLTEXT KEY ft_comments_search (body);

-- 020_create_settings_table.sql
CREATE TABLE settings (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `key`      VARCHAR(100)    NOT NULL,
    `value`    TEXT                NULL,
    updated_by BIGINT UNSIGNED     NULL DEFAULT NULL,
    created_at TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_settings_key (`key`),
    KEY idx_settings_updated_by (updated_by),
    CONSTRAINT fk_settings_updated_by FOREIGN KEY (updated_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- 021_create_rate_limits_table.sql
CREATE TABLE rate_limits (
    id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    bucket_key        VARCHAR(191)    NOT NULL,
    attempts          INT UNSIGNED    NOT NULL DEFAULT 1,
    window_started_at TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_rate_limits_bucket_key (bucket_key)
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- 022_create_permissions_table.sql
CREATE TABLE permissions (
    id          SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
    group_name  VARCHAR(60)       NOT NULL,
    `key`       VARCHAR(80)       NOT NULL,
    label       VARCHAR(150)      NOT NULL,
    description VARCHAR(255)          NULL DEFAULT NULL,
    sort_order  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    created_at  TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_permissions_key (`key`)
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- 023_create_role_permissions_table.sql
CREATE TABLE role_permissions (
    role_id       TINYINT UNSIGNED  NOT NULL,
    permission_id SMALLINT UNSIGNED NOT NULL,
    granted_at    TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    granted_by    BIGINT UNSIGNED       NULL DEFAULT NULL,
    PRIMARY KEY (role_id, permission_id),
    KEY idx_role_permissions_permission (permission_id),
    CONSTRAINT fk_role_permissions_role FOREIGN KEY (role_id) REFERENCES roles (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_role_permissions_permission FOREIGN KEY (permission_id) REFERENCES permissions (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_role_permissions_granted_by FOREIGN KEY (granted_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- 024_backfill_board_members_from_project_members.sql
INSERT IGNORE INTO board_members (board_id, user_id, added_by)
SELECT b.id, pm.user_id, pm.invited_by
FROM boards b
INNER JOIN project_members pm ON pm.project_id = b.project_id
WHERE b.deleted_at IS NULL;

-- 025_soft_delete_orphaned_board_tasks.sql
UPDATE boards b
INNER JOIN projects p ON p.id = b.project_id
SET b.deleted_at = p.deleted_at
WHERE p.deleted_at IS NOT NULL AND b.deleted_at IS NULL;
UPDATE tasks t
INNER JOIN boards b ON b.id = t.board_id
SET t.deleted_at = b.deleted_at
WHERE b.deleted_at IS NOT NULL AND t.deleted_at IS NULL;
UPDATE tasks t
INNER JOIN projects p ON p.id = t.project_id
SET t.deleted_at = p.deleted_at
WHERE p.deleted_at IS NOT NULL AND t.deleted_at IS NULL;

-- 026_create_mail_queue_table.sql
CREATE TABLE mail_queue (
    id           BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    to_email     VARCHAR(255)     NOT NULL,
    to_name      VARCHAR(255)     NOT NULL,
    subject      VARCHAR(255)     NOT NULL,
    template     VARCHAR(100)     NOT NULL,
    html         MEDIUMTEXT       NOT NULL,
    status       ENUM('pending', 'sending', 'sent', 'failed') NOT NULL DEFAULT 'pending',
    attempts     TINYINT UNSIGNED NOT NULL DEFAULT 0,
    available_at TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    claim_token  CHAR(32)         NULL DEFAULT NULL,
    claimed_at   TIMESTAMP        NULL DEFAULT NULL,
    last_error   VARCHAR(1000)    NULL DEFAULT NULL,
    sent_at      TIMESTAMP        NULL DEFAULT NULL,
    created_at   TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_mail_queue_due (status, available_at),
    KEY idx_mail_queue_claim (claim_token),
    KEY idx_mail_queue_sent (status, sent_at)
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- 027_add_token_version_to_users.sql
ALTER TABLE users
    ADD COLUMN token_version INT UNSIGNED NOT NULL DEFAULT 0
        COMMENT 'Bumped to invalidate every access token issued before; see AuthMiddleware'
        AFTER password_hash;

-- 028_add_resolution_to_tasks.sql
ALTER TABLE tasks
    ADD COLUMN resolution ENUM('done', 'wont_do', 'duplicate', 'cannot_reproduce') NULL DEFAULT NULL
        COMMENT 'How the card was closed; NULL while it is open'
        AFTER completed_at,
    ADD KEY idx_tasks_resolution (resolution);
UPDATE tasks t
INNER JOIN board_statuses bs ON bs.id = t.board_status_id
SET t.resolution = 'done',
    t.completed_at = COALESCE(t.completed_at, t.updated_at)
WHERE bs.is_final = 1;

-- 029_add_required_fields_to_board_statuses.sql
ALTER TABLE board_statuses
    ADD COLUMN required_fields SET('assignee', 'resolution', 'spent_time') NOT NULL DEFAULT ''
        COMMENT 'Fields a card needs to enter this column'
        AFTER wip_limit;

-- 030_create_board_status_transitions_table.sql
CREATE TABLE board_status_transitions (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    board_id       BIGINT UNSIGNED NOT NULL,
    from_status_id BIGINT UNSIGNED NOT NULL,
    to_status_id   BIGINT UNSIGNED NOT NULL,
    created_at     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_board_status_transitions (from_status_id, to_status_id),
    KEY idx_board_status_transitions_board (board_id),
    KEY idx_board_status_transitions_to (to_status_id),
    CONSTRAINT fk_board_status_transitions_board FOREIGN KEY (board_id) REFERENCES boards (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_board_status_transitions_from FOREIGN KEY (from_status_id) REFERENCES board_statuses (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_board_status_transitions_to FOREIGN KEY (to_status_id) REFERENCES board_statuses (id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- 031_create_task_links_table.sql
CREATE TABLE task_links (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    source_task_id BIGINT UNSIGNED NOT NULL,
    target_task_id BIGINT UNSIGNED NOT NULL,
    type           ENUM('blocks', 'relates', 'duplicates') NOT NULL,
    created_by     BIGINT UNSIGNED     NULL DEFAULT NULL,
    created_at     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_task_links (source_task_id, target_task_id, type),
    KEY idx_task_links_target (target_task_id),
    CONSTRAINT fk_task_links_source FOREIGN KEY (source_task_id) REFERENCES tasks (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_task_links_target FOREIGN KEY (target_task_id) REFERENCES tasks (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_task_links_creator FOREIGN KEY (created_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- 032_create_task_watchers_table.sql
CREATE TABLE task_watchers (
    task_id    BIGINT UNSIGNED NOT NULL,
    user_id    BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (task_id, user_id),
    KEY idx_task_watchers_user (user_id),
    CONSTRAINT fk_task_watchers_task FOREIGN KEY (task_id) REFERENCES tasks (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_task_watchers_user FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- 033_create_sprints_table.sql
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

-- 034_add_planning_fields_to_tasks.sql
ALTER TABLE tasks
    ADD COLUMN story_points DECIMAL(5, 1) UNSIGNED NULL DEFAULT NULL AFTER spent_minutes,
    ADD COLUMN epic_id      BIGINT UNSIGNED        NULL DEFAULT NULL AFTER parent_task_id,
    ADD COLUMN sprint_id    BIGINT UNSIGNED        NULL DEFAULT NULL AFTER epic_id,
    ADD KEY idx_tasks_epic (epic_id),
    ADD KEY idx_tasks_sprint (sprint_id),
    ADD CONSTRAINT fk_tasks_epic FOREIGN KEY (epic_id) REFERENCES tasks (id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    ADD CONSTRAINT fk_tasks_sprint FOREIGN KEY (sprint_id) REFERENCES sprints (id)
        ON UPDATE CASCADE ON DELETE SET NULL;

-- -------------------------------------------------------------------------
--  REFERENCE DATA (roles, priorities, default board statuses)
-- -------------------------------------------------------------------------

-- 001_roles.sql
ALTER TABLE roles AUTO_INCREMENT = 1;
INSERT INTO roles (name, slug, description, level, is_system) VALUES
    ('Admin',    'admin',    'Full system access: manages users, roles and every project.', 100, 1),
    ('Manager',  'manager',  'Creates and runs projects, manages members, boards and tasks.', 50, 1),
    ('Employee', 'employee', 'Works on assigned tasks and comments within their projects.',   10, 1)
ON DUPLICATE KEY UPDATE
    description = VALUES(description),
    level       = VALUES(level),
    is_system   = VALUES(is_system);

-- 002_priorities.sql
ALTER TABLE priorities AUTO_INCREMENT = 1;
INSERT INTO priorities (name, slug, level, color, icon, is_default) VALUES
    ('Lowest',  'lowest',  1, '#94A3B8', 'chevron-double-down', 0),
    ('Low',     'low',     2, '#38BDF8', 'chevron-down',        0),
    ('Medium',  'medium',  3, '#F59E0B', 'equals',              1),
    ('High',    'high',    4, '#F97316', 'chevron-up',          0),
    ('Highest', 'highest', 5, '#EF4444', 'chevron-double-up',   0)
ON DUPLICATE KEY UPDATE
    level      = VALUES(level),
    color      = VALUES(color),
    icon       = VALUES(icon),
    is_default = VALUES(is_default);

-- 003_board_status_templates.sql
ALTER TABLE board_status_templates AUTO_INCREMENT = 1;
INSERT INTO board_status_templates (name, slug, category, color, position, is_default, is_final, board_type) VALUES
    ('Backlog',     'backlog',     'todo',        '#94A3B8', 1, 0, 0, 'kanban'),
    ('Todo',        'todo',        'todo',        '#3B82F6', 2, 1, 0, 'kanban'),
    ('In Progress', 'in-progress', 'in_progress', '#F59E0B', 3, 0, 0, 'kanban'),
    ('Review',      'review',      'in_progress', '#8B5CF6', 4, 0, 0, 'kanban'),
    ('Testing',     'testing',     'in_progress', '#06B6D4', 5, 0, 0, 'kanban'),
    ('Done',        'done',        'done',        '#10B981', 6, 0, 1, 'kanban'),

    ('Product Backlog', 'product-backlog', 'todo',        '#94A3B8', 1, 1, 0, 'scrum'),
    ('Sprint Backlog',  'sprint-backlog',  'todo',        '#3B82F6', 2, 0, 0, 'scrum'),
    ('In Progress',     'in-progress',     'in_progress', '#F59E0B', 3, 0, 0, 'scrum'),
    ('Review',          'review',          'in_progress', '#8B5CF6', 4, 0, 0, 'scrum'),
    ('Done',            'done',            'done',        '#10B981', 5, 0, 1, 'scrum'),

    ('To Do',       'todo',        'todo',        '#3B82F6', 1, 1, 0, 'list'),
    ('In Progress', 'in-progress', 'in_progress', '#F59E0B', 2, 0, 0, 'list'),
    ('Done',        'done',        'done',        '#10B981', 3, 0, 1, 'list')
ON DUPLICATE KEY UPDATE
    name       = VALUES(name),
    category   = VALUES(category),
    color      = VALUES(color),
    position   = VALUES(position),
    is_default = VALUES(is_default),
    is_final   = VALUES(is_final);

-- -------------------------------------------------------------------------
--  DEMO WORKSPACE - optional. Delete from here to the end of the file to
--  install a clean database. Demo accounts share the password Password123!
-- -------------------------------------------------------------------------

-- 004_demo_workspace.sql
INSERT INTO users (uuid, role_id, first_name, last_name, email, email_verified_at, password_hash, job_title, timezone, status)
SELECT UUID(), r.id, 'Ada', 'Sterling', 'admin@tasktracker.test', NOW(),
       '$2y$10$qRI9OiTufJS5fn76UpcvbOwFPVUDDTm56Au/hci5WchWEabwBm/W2',
       'Platform Administrator', 'UTC', 'active'
FROM roles r WHERE r.slug = 'admin'
ON DUPLICATE KEY UPDATE role_id = VALUES(role_id), job_title = VALUES(job_title);
INSERT INTO users (uuid, role_id, first_name, last_name, email, email_verified_at, password_hash, job_title, timezone, status)
SELECT UUID(), r.id, 'Marcus', 'Reyes', 'manager@tasktracker.test', NOW(),
       '$2y$10$qRI9OiTufJS5fn76UpcvbOwFPVUDDTm56Au/hci5WchWEabwBm/W2',
       'Delivery Manager', 'UTC', 'active'
FROM roles r WHERE r.slug = 'manager'
ON DUPLICATE KEY UPDATE role_id = VALUES(role_id), job_title = VALUES(job_title);
INSERT INTO users (uuid, role_id, first_name, last_name, email, email_verified_at, password_hash, job_title, timezone, status)
SELECT UUID(), r.id, 'Priya', 'Nair', 'employee@tasktracker.test', NOW(),
       '$2y$10$qRI9OiTufJS5fn76UpcvbOwFPVUDDTm56Au/hci5WchWEabwBm/W2',
       'Software Engineer', 'UTC', 'active'
FROM roles r WHERE r.slug = 'employee'
ON DUPLICATE KEY UPDATE role_id = VALUES(role_id), job_title = VALUES(job_title);
SET @admin_id    = (SELECT id FROM users WHERE email = 'admin@tasktracker.test');
SET @manager_id  = (SELECT id FROM users WHERE email = 'manager@tasktracker.test');
SET @employee_id = (SELECT id FROM users WHERE email = 'employee@tasktracker.test');
INSERT INTO projects (uuid, owner_id, code, name, description, color, status, is_private, start_date, due_date, task_sequence)
VALUES (UUID(), @manager_id, 'TT', 'Task Tracker Platform',
        'Internal delivery project tracking the team''s work on the Task Tracker product.',
        '#2563EB', 'active', 1, CURRENT_DATE, DATE_ADD(CURRENT_DATE, INTERVAL 90 DAY), 4)
ON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description), owner_id = VALUES(owner_id);
SET @project_id = (SELECT id FROM projects WHERE code = 'TT' AND deleted_at IS NULL);
INSERT INTO project_members (project_id, user_id, role_id, invited_by)
SELECT @project_id, @manager_id, r.id, @admin_id FROM roles r WHERE r.slug = 'manager'
ON DUPLICATE KEY UPDATE role_id = VALUES(role_id);
INSERT INTO project_members (project_id, user_id, role_id, invited_by)
SELECT @project_id, @employee_id, r.id, @manager_id FROM roles r WHERE r.slug = 'employee'
ON DUPLICATE KEY UPDATE role_id = VALUES(role_id);
INSERT INTO project_members (project_id, user_id, role_id, invited_by)
SELECT @project_id, @admin_id, r.id, @admin_id FROM roles r WHERE r.slug = 'admin'
ON DUPLICATE KEY UPDATE role_id = VALUES(role_id);
INSERT INTO boards (project_id, name, description, type, position, is_default, created_by)
VALUES (@project_id, 'Delivery Board', 'Primary Kanban board for the platform team.', 'kanban', 1, 1, @manager_id)
ON DUPLICATE KEY UPDATE description = VALUES(description), is_default = VALUES(is_default);
SET @board_id = (SELECT id FROM boards WHERE project_id = @project_id AND name = 'Delivery Board' AND deleted_at IS NULL);
INSERT INTO board_statuses (board_id, name, slug, category, color, position, is_default, is_final)
SELECT @board_id, t.name, t.slug, t.category, t.color, t.position, t.is_default, t.is_final
FROM board_status_templates t
WHERE t.board_type = 'kanban'
ORDER BY t.position
ON DUPLICATE KEY UPDATE
    name     = VALUES(name),
    category = VALUES(category),
    color    = VALUES(color),
    position = VALUES(position);
SET @st_backlog = (SELECT id FROM board_statuses WHERE board_id = @board_id AND slug = 'backlog'     AND deleted_at IS NULL);
SET @st_todo    = (SELECT id FROM board_statuses WHERE board_id = @board_id AND slug = 'todo'        AND deleted_at IS NULL);
SET @st_progress= (SELECT id FROM board_statuses WHERE board_id = @board_id AND slug = 'in-progress' AND deleted_at IS NULL);
SET @st_review  = (SELECT id FROM board_statuses WHERE board_id = @board_id AND slug = 'review'      AND deleted_at IS NULL);
SET @st_done    = (SELECT id FROM board_statuses WHERE board_id = @board_id AND slug = 'done'        AND deleted_at IS NULL);
INSERT INTO labels (project_id, name, slug, color, description, created_by) VALUES
    (@project_id, 'bug',           'bug',           '#EF4444', 'Something is broken.',            @manager_id),
    (@project_id, 'feature',       'feature',       '#10B981', 'New capability.',                 @manager_id),
    (@project_id, 'documentation', 'documentation', '#6366F1', 'Docs and developer experience.',  @manager_id),
    (@project_id, 'urgent',        'urgent',        '#F97316', 'Needs attention this sprint.',    @manager_id)
ON DUPLICATE KEY UPDATE color = VALUES(color), description = VALUES(description);
SET @lbl_bug     = (SELECT id FROM labels WHERE project_id = @project_id AND slug = 'bug'           AND deleted_at IS NULL);
SET @lbl_feature = (SELECT id FROM labels WHERE project_id = @project_id AND slug = 'feature'       AND deleted_at IS NULL);
SET @lbl_docs    = (SELECT id FROM labels WHERE project_id = @project_id AND slug = 'documentation' AND deleted_at IS NULL);
SET @lbl_urgent  = (SELECT id FROM labels WHERE project_id = @project_id AND slug = 'urgent'        AND deleted_at IS NULL);
SET @prio_medium  = (SELECT id FROM priorities WHERE slug = 'medium');
SET @prio_high    = (SELECT id FROM priorities WHERE slug = 'high');
SET @prio_highest = (SELECT id FROM priorities WHERE slug = 'highest');
SET @prio_low     = (SELECT id FROM priorities WHERE slug = 'low');
INSERT INTO tasks (uuid, project_id, board_id, board_status_id, priority_id, reporter_id, assignee_id,
                   task_number, title, description, type, position, estimate_minutes, spent_minutes, due_date, completed_at, resolution)
VALUES
    (UUID(), @project_id, @board_id, @st_done,     @prio_high,    @manager_id, @employee_id, 1,
     'Set up the Slim 4 API foundation',
     'Bootstrap the backend: DI container, middleware pipeline, error handling and the JSON envelope.',
     'task', 1, 480, 450, DATE_SUB(CURRENT_DATE, INTERVAL 2 DAY), NOW(), 'done'),

    (UUID(), @project_id, @board_id, @st_progress, @prio_highest, @manager_id, @employee_id, 2,
     'Design and migrate the database schema',
     'Normalised MySQL schema with foreign keys, indexes, cascades and soft deletes.',
     'task', 1, 600, 240, DATE_ADD(CURRENT_DATE, INTERVAL 3 DAY), NULL, NULL),

    (UUID(), @project_id, @board_id, @st_todo,     @prio_high,    @manager_id, NULL, 3,
     'Implement JWT authentication endpoints',
     'Register, login, refresh with rotation, logout and the authenticated profile endpoint.',
     'story', 1, 720, 0, DATE_ADD(CURRENT_DATE, INTERVAL 10 DAY), NULL, NULL),

    (UUID(), @project_id, @board_id, @st_backlog,  @prio_low,     @employee_id, NULL, 4,
     'Write API reference documentation',
     'Document every endpoint, the response envelope and the error codes.',
     'task', 1, 240, 0, NULL, NULL, NULL)
ON DUPLICATE KEY UPDATE
    title           = VALUES(title),
    description     = VALUES(description),
    board_status_id = VALUES(board_status_id),
    priority_id     = VALUES(priority_id),
    assignee_id     = VALUES(assignee_id);
SET @task1 = (SELECT id FROM tasks WHERE project_id = @project_id AND task_number = 1);
SET @task2 = (SELECT id FROM tasks WHERE project_id = @project_id AND task_number = 2);
SET @task3 = (SELECT id FROM tasks WHERE project_id = @project_id AND task_number = 3);
SET @task4 = (SELECT id FROM tasks WHERE project_id = @project_id AND task_number = 4);
INSERT INTO tasks (uuid, project_id, board_id, board_status_id, priority_id, parent_task_id, reporter_id, assignee_id,
                   task_number, title, description, type, position, estimate_minutes)
VALUES (UUID(), @project_id, @board_id, @st_review, @prio_medium, @task2, @manager_id, @employee_id, 5,
        'Add seed data for roles, priorities and statuses',
        'Reference seeds plus an optional demo workspace.', 'task', 1, 120)
ON DUPLICATE KEY UPDATE title = VALUES(title), parent_task_id = VALUES(parent_task_id);
UPDATE projects SET task_sequence = 5 WHERE id = @project_id;
INSERT INTO task_labels (task_id, label_id, assigned_by) VALUES
    (@task1, @lbl_feature, @manager_id),
    (@task2, @lbl_feature, @manager_id),
    (@task2, @lbl_urgent,  @manager_id),
    (@task3, @lbl_feature, @manager_id),
    (@task3, @lbl_urgent,  @manager_id),
    (@task4, @lbl_docs,    @employee_id)
ON DUPLICATE KEY UPDATE assigned_by = VALUES(assigned_by);
INSERT INTO comments (task_id, user_id, body)
SELECT @task2, @manager_id, 'Please make sure every foreign key has an explicit ON DELETE rule.'
WHERE NOT EXISTS (SELECT 1 FROM comments WHERE task_id = @task2 AND user_id = @manager_id AND parent_comment_id IS NULL);
SET @comment1 = (SELECT id FROM comments WHERE task_id = @task2 AND parent_comment_id IS NULL ORDER BY id LIMIT 1);
INSERT INTO comments (task_id, user_id, parent_comment_id, body)
SELECT @task2, @employee_id, @comment1, 'Done. Cascades on ownership, RESTRICT on lookups, SET NULL on optional people.'
WHERE NOT EXISTS (SELECT 1 FROM comments WHERE parent_comment_id = @comment1);
INSERT INTO activity_logs (user_id, project_id, subject_type, subject_id, action, description, changes, ip_address)
SELECT @employee_id, @project_id, 'task', @task1, 'status_changed',
       'Ada moved TT-1 from Review to Done',
       JSON_OBJECT('before', JSON_OBJECT('status', 'Review'), 'after', JSON_OBJECT('status', 'Done')),
       INET6_ATON('127.0.0.1')
WHERE NOT EXISTS (
    SELECT 1 FROM activity_logs WHERE subject_type = 'task' AND subject_id = @task1 AND action = 'status_changed'
);
INSERT INTO activity_logs (user_id, project_id, subject_type, subject_id, action, description, ip_address)
SELECT @manager_id, @project_id, 'project', @project_id, 'created',
       'Marcus created the Task Tracker Platform project', INET6_ATON('127.0.0.1')
WHERE NOT EXISTS (
    SELECT 1 FROM activity_logs WHERE subject_type = 'project' AND subject_id = @project_id AND action = 'created'
);
INSERT INTO notifications (uuid, user_id, actor_id, project_id, task_id, type, title, body, data, channel)
SELECT UUID(), @employee_id, @manager_id, @project_id, @task2, 'task.assigned',
       'You were assigned TT-2', 'Design and migrate the database schema',
       JSON_OBJECT('task_number', 2, 'project_code', 'TT'), 'in_app'
WHERE NOT EXISTS (
    SELECT 1 FROM notifications WHERE user_id = @employee_id AND task_id = @task2 AND type = 'task.assigned'
);
INSERT INTO notifications (uuid, user_id, actor_id, project_id, task_id, type, title, body, channel, read_at)
SELECT UUID(), @manager_id, @employee_id, @project_id, @task1, 'task.completed',
       'TT-1 was completed', 'Set up the Slim 4 API foundation', 'in_app', NOW()
WHERE NOT EXISTS (
    SELECT 1 FROM notifications WHERE user_id = @manager_id AND task_id = @task1 AND type = 'task.completed'
);

-- 005_permissions.sql
INSERT INTO permissions (group_name, `key`, label, description, sort_order) VALUES
    ('Users', 'users.view', 'View the user directory', 'Browse and search every account.', 10),
    ('Users', 'users.manage', 'Create and edit users', 'Create accounts, edit details, activate/suspend, and reset passwords. Limited to Employee accounts unless the role is Admin.', 20),
    ('Users', 'users.delete', 'Delete users', '', 30),
    ('Projects', 'projects.create', 'Create a project', '', 10),
    ('Projects', 'projects.edit', 'Edit any project', 'In addition to a project''s own owner and project-level Manager, who can always edit it.', 20),
    ('Projects', 'projects.manage_members', 'Manage members on any project', 'In addition to a project''s own owner and project-level Manager.', 30),
    ('Projects', 'projects.delete', 'Delete any project', 'In addition to a project''s own owner, who can always delete it.', 40),
    ('Boards & Tasks', 'tasks.delete', 'Delete any task', 'In addition to a project''s own owner and project-level Manager.', 10),
    ('Boards & Tasks', 'comments.moderate', 'Edit or delete anyone''s comment', 'Everyone may edit or delete their own comment regardless of this permission.', 20),
    ('Reports', 'reports.workload', 'View the Employee Workload report', 'Shows every teammate''s workload by name.', 10),
    ('Settings', 'settings.manage_reference_data', 'Manage roles, priorities & board statuses', '', 10),
    ('Settings', 'settings.manage_app', 'Manage SMTP & application settings', '', 20)
ON DUPLICATE KEY UPDATE
    group_name  = VALUES(group_name),
    label       = VALUES(label),
    description = VALUES(description),
    sort_order  = VALUES(sort_order);
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
JOIN permissions p ON (
    (r.slug = 'manager' AND p.`key` IN ('users.view', 'users.manage', 'projects.create', 'reports.workload'))
)
ON DUPLICATE KEY UPDATE granted_at = granted_at;

-- -------------------------------------------------------------------------
--  MIGRATION BOOKKEEPING
--  Marks every migration as applied so the CLI stays in sync with a
--  database that was installed from this file.
-- -------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS migrations (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    migration   VARCHAR(255) NOT NULL,
    batch       INT UNSIGNED NOT NULL,
    executed_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_migrations_name (migration),
    KEY idx_migrations_batch (batch)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

INSERT INTO migrations (migration, batch) VALUES
    ('001_create_roles_table.sql', 1),
    ('002_create_users_table.sql', 1),
    ('003_create_password_resets_table.sql', 1),
    ('004_create_refresh_tokens_table.sql', 1),
    ('005_create_projects_table.sql', 1),
    ('006_create_project_members_table.sql', 1),
    ('007_create_boards_table.sql', 1),
    ('008_create_board_statuses_table.sql', 1),
    ('009_create_board_status_templates_table.sql', 1),
    ('010_create_priorities_table.sql', 1),
    ('011_create_tasks_table.sql', 1),
    ('012_create_labels_table.sql', 1),
    ('013_create_task_labels_table.sql', 1),
    ('014_create_comments_table.sql', 1),
    ('015_create_attachments_table.sql', 1),
    ('016_create_activity_logs_table.sql', 1),
    ('017_create_notifications_table.sql', 1),
    ('018_create_board_members_table.sql', 1),
    ('019_add_comments_fulltext_index.sql', 1),
    ('020_create_settings_table.sql', 1),
    ('021_create_rate_limits_table.sql', 1),
    ('022_create_permissions_table.sql', 1),
    ('023_create_role_permissions_table.sql', 1),
    ('024_backfill_board_members_from_project_members.sql', 1),
    ('025_soft_delete_orphaned_board_tasks.sql', 1),
    ('026_create_mail_queue_table.sql', 1),
    ('027_add_token_version_to_users.sql', 1),
    ('028_add_resolution_to_tasks.sql', 1),
    ('029_add_required_fields_to_board_statuses.sql', 1),
    ('030_create_board_status_transitions_table.sql', 1),
    ('031_create_task_links_table.sql', 1),
    ('032_create_task_watchers_table.sql', 1),
    ('033_create_sprints_table.sql', 1),
    ('034_add_planning_fields_to_tasks.sql', 1)
ON DUPLICATE KEY UPDATE batch = VALUES(batch);

SET FOREIGN_KEY_CHECKS = 1;
