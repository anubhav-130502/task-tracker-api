-- Migration: create_board_status_transitions_table
--
-- A board's workflow: which columns a card may move to from each column.
-- A column with no rows here is unrestricted (cards may go anywhere from
-- it), so every existing board keeps working exactly as before until
-- someone restricts it. Reordering within one column is always allowed.

-- @UP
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

-- @DOWN
DROP TABLE IF EXISTS board_status_transitions;
