-- Migration: create_attachments_table
--
-- A file belongs to EITHER a task or a comment. The usual shortcut here is a
-- polymorphic attachable_type/attachable_id pair, which cannot be enforced by a
-- foreign key. Two nullable FKs plus a CHECK constraint keep real referential
-- integrity while still allowing exactly one owner per row.
--
-- Requires MySQL 8.0.16+ (or MariaDB 10.2.1+) for CHECK enforcement; on older
-- servers the constraint parses but is ignored, so the application validates too.

-- @UP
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
    -- No ON UPDATE CASCADE here: MySQL 8 rejects a CHECK constraint on a column
    -- that a referential action could rewrite (error 3823). Both parents use
    -- immutable AUTO_INCREMENT primary keys, so cascading updates buy nothing.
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

-- @DOWN
DROP TABLE IF EXISTS attachments;
