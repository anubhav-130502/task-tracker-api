-- Migration: create_notifications_table
--
-- One row per recipient per event. `user_id` is the receiver, `actor_id` is who
-- caused it (NULL for system notices, and SET NULL if that person is purged).
--
-- idx_notifications_inbox is ordered (user_id, read_at, created_at) to serve the
-- dominant query -- "my unread notifications, newest first" -- entirely from the
-- index.

-- @UP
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

-- @DOWN
DROP TABLE IF EXISTS notifications;
