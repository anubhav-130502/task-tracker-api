-- Migration: create_password_resets_table
--
-- Only the SHA-256 hash of the emailed token is stored, so a database leak can
-- never be replayed against the reset endpoint. Rows are short-lived and are
-- hard-deleted (no soft delete) once expired.

-- @UP
CREATE TABLE password_resets (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id      BIGINT UNSIGNED NOT NULL,
    token_hash   CHAR(64)        NOT NULL COMMENT 'SHA-256 of the token that was emailed to the user',
    requested_ip VARBINARY(16)       NULL DEFAULT NULL COMMENT 'INET6_ATON packed, IPv4 and IPv6 safe',
    user_agent   VARCHAR(255)        NULL DEFAULT NULL,
    expires_at   TIMESTAMP       NOT NULL,
    used_at      TIMESTAMP           NULL DEFAULT NULL COMMENT 'Set on redemption so a token is single-use',
    created_at   TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_password_resets_token (token_hash),
    KEY idx_password_resets_user (user_id, expires_at),
    KEY idx_password_resets_expiry (expires_at),
    CONSTRAINT fk_password_resets_user FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- @DOWN
DROP TABLE IF EXISTS password_resets;
