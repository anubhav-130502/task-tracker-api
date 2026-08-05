-- Migration: create_settings_table
--
-- A generic key-value store for admin-configurable app settings (SMTP,
-- application name/timezone, ...) that were previously only .env-sourced.
-- Deliberately generic rather than one table per settings group: the
-- Settings page adds new groups over time (see SettingsRepository), and a
-- single key-value table means a new group never needs its own migration.
-- Keys are namespaced by dot ("smtp.host", "app.name") so groups never
-- collide and a whole group can be fetched with one LIKE query.

-- @UP
CREATE TABLE settings (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `key`      VARCHAR(100)    NOT NULL,
    `value`    TEXT                NULL,
    updated_by BIGINT UNSIGNED     NULL DEFAULT NULL,
    created_at TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_settings_key (`key`),
    KEY idx_settings_updated_by (updated_by),
    CONSTRAINT fk_settings_updated_by FOREIGN KEY (updated_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- @DOWN
DROP TABLE IF EXISTS settings;
