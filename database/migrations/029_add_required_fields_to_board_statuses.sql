-- Migration: add_required_fields_to_board_statuses
--
-- What a card must have before it may enter this column, checked on every
-- move into it (TaskService::move). The client asks for whatever is missing
-- when the card is dropped:
--
--   assignee    - someone owns it
--   resolution  - HOW it was closed is chosen explicitly (in a final column
--                 a resolution is always recorded; without this flag it
--                 defaults to "done")
--   spent_time  - time spent has been logged

-- @UP
ALTER TABLE board_statuses
    ADD COLUMN required_fields SET('assignee', 'resolution', 'spent_time') NOT NULL DEFAULT ''
        COMMENT 'Fields a card needs to enter this column'
        AFTER wip_limit;

-- @DOWN
ALTER TABLE board_statuses DROP COLUMN required_fields;
