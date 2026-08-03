-- Migration: create_comments_table
--
-- Threaded discussion on a task. parent_comment_id is a self reference giving
-- one level of replies (the application caps depth; the schema does not).
-- user_id is RESTRICT so a comment can never end up authorless -- users are
-- soft-deleted, and their name is still rendered on historic discussion.

-- @UP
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

-- @DOWN
DROP TABLE IF EXISTS comments;
