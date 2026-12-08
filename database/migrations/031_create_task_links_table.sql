-- Migration: create_task_links_table
--
-- Links between two issues. Stored once, in one direction:
--
--   blocks      source blocks target         (target "is blocked by" source)
--   duplicates  source duplicates target     (target "is duplicated by" source)
--   relates     source relates to target     (the same both ways)
--
-- The two issues may be in different projects; TaskLinkService only shows a
-- link to someone who can see the issue at its other end.

-- @UP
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

-- @DOWN
DROP TABLE IF EXISTS task_links;
