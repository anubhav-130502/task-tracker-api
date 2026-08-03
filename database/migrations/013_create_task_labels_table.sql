-- Migration: create_task_labels_table
--
-- Pure junction resolving tasks <-> labels. The composite primary key IS the
-- uniqueness rule, so no surrogate id is needed and the clustered index doubles
-- as the lookup index for "labels of a task". A separate index on label_id
-- serves the reverse direction ("tasks carrying this label").
--
-- Not soft-deleted: un-tagging is not history worth keeping, and a tombstone
-- would defeat the composite primary key.

-- @UP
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

-- @DOWN
DROP TABLE IF EXISTS task_labels;
