-- Migration: create_permissions_table
--
-- Catalog of every capability that can be granted to a role beyond that
-- role's fixed baseline. `key` is the stable identifier the application code
-- checks against (see PermissionRepository); `group_name` is display-only,
-- used to section the Settings > Permissions grid the same way the old
-- hardcoded matrix did.

-- @UP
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

-- @DOWN
DROP TABLE IF EXISTS permissions;
