-- Migration: create_rate_limits_table
--
-- Generic fixed-window counter used to throttle sensitive, unauthenticated
-- endpoints (login, forgot-password) against brute-force/credential-stuffing
-- and mass-enumeration attempts. One row per bucket key (e.g.
-- "login:ip:1.2.3.4" or "login:account:user@example.com"); the window resets
-- itself once `window_started_at` is older than the caller's window length,
-- so no separate cleanup job is required for correctness (rows are simply
-- reused in place), though old rows are never deleted.

-- @UP
CREATE TABLE rate_limits (
    id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    bucket_key        VARCHAR(191)    NOT NULL,
    attempts          INT UNSIGNED    NOT NULL DEFAULT 1,
    window_started_at TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_rate_limits_bucket_key (bucket_key)
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- @DOWN
DROP TABLE IF EXISTS rate_limits;
