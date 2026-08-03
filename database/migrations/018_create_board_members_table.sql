-- Migration: create_board_members_table
--
-- NOT in the original table list. Added because "Board Members" was requested
-- as its own feature: a project can have several boards, and not everyone on
-- the project necessarily works on every board (e.g. a "Marketing" board and
-- an "Engineering" board inside the same project). This table scopes a subset
-- of the project's own members to one specific board.
--
-- Deliberately has no role_id: a board member's permissions are governed by
-- their PROJECT role (project_members.role_id) plus who owns/manages the
-- project - there is no separate "board role" concept in this schema. Joining
-- a board therefore requires already being a project member; see
-- BoardService::addMember.
--
-- Not soft-deleted, for the same reason project_members is not: membership is
-- a link, not a record worth tombstoning, and a tombstone would break the
-- UNIQUE(board_id, user_id) guarantee.

-- @UP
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

-- @DOWN
DROP TABLE IF EXISTS board_members;
