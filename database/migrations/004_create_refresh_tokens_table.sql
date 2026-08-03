-- Migration: create_refresh_tokens_table
--
-- Backs JWT refresh-token rotation. `jti` is CHAR(32) to match the identifier
-- App\Services\TokenService already issues: bin2hex(random_bytes(16)).
-- `parent_id` chains each token to the one it replaced, so detecting reuse of
-- an already-rotated token (a classic token-theft signal) is a single lookup.

-- @UP
CREATE TABLE refresh_tokens (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id    BIGINT UNSIGNED NOT NULL,
    parent_id  BIGINT UNSIGNED     NULL DEFAULT NULL COMMENT 'Token this one replaced during rotation',
    jti        CHAR(32)        NOT NULL COMMENT 'Matches the jti claim inside the JWT',
    token_hash CHAR(64)        NOT NULL COMMENT 'SHA-256 of the refresh token; the raw value is never stored',
    user_agent VARCHAR(255)        NULL DEFAULT NULL,
    ip_address VARBINARY(16)       NULL DEFAULT NULL,
    expires_at TIMESTAMP       NOT NULL,
    revoked_at TIMESTAMP           NULL DEFAULT NULL COMMENT 'Revocation acts as this table soft delete',
    created_at TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_refresh_tokens_jti (jti),
    UNIQUE KEY uq_refresh_tokens_hash (token_hash),
    KEY idx_refresh_tokens_user_active (user_id, revoked_at, expires_at),
    KEY idx_refresh_tokens_expiry (expires_at),
    KEY idx_refresh_tokens_parent (parent_id),
    CONSTRAINT fk_refresh_tokens_user FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_refresh_tokens_parent FOREIGN KEY (parent_id) REFERENCES refresh_tokens (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- @DOWN
DROP TABLE IF EXISTS refresh_tokens;
