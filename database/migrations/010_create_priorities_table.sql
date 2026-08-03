-- Migration: create_priorities_table
--
-- NOT in the original table list, but the seed spec calls for five named
-- priorities. A lookup table rather than an ENUM on tasks: priorities carry
-- presentation data (colour, icon), need a stable sort order independent of
-- their names, and can be reordered or renamed without an ALTER TABLE on the
-- largest table in the schema.

-- @UP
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

-- @DOWN
DROP TABLE IF EXISTS priorities;
