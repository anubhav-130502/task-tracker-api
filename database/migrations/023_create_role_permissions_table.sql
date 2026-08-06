-- Migration: create_role_permissions_table
--
-- Which permissions (see `permissions`) a role currently has. Presence of a
-- row IS the grant - there is no boolean column, so revoking is a DELETE, not
-- an UPDATE. The Admin role is never represented here: it is always granted
-- everything, enforced in code (PermissionRepository/PermissionService), so
-- there is nothing to seed, drift, or accidentally revoke for it.

-- @UP
CREATE TABLE role_permissions (
    role_id       TINYINT UNSIGNED  NOT NULL,
    permission_id SMALLINT UNSIGNED NOT NULL,
    granted_at    TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    granted_by    BIGINT UNSIGNED       NULL DEFAULT NULL,
    PRIMARY KEY (role_id, permission_id),
    KEY idx_role_permissions_permission (permission_id),
    CONSTRAINT fk_role_permissions_role FOREIGN KEY (role_id) REFERENCES roles (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_role_permissions_permission FOREIGN KEY (permission_id) REFERENCES permissions (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_role_permissions_granted_by FOREIGN KEY (granted_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- @DOWN
DROP TABLE IF EXISTS role_permissions;
