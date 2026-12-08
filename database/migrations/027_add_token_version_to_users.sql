-- Migration: add_token_version_to_users
--
-- Ending every session of a user (password change or reset, suspension,
-- deletion, an admin's "sign out everywhere", or a reused refresh token)
-- used to revoke only their REFRESH tokens: an access token already handed
-- out stayed valid until it expired, up to JWT_ACCESS_TTL (an hour by
-- default) - so a suspended user, or someone holding a stolen token, kept
-- working for that long.
--
-- Access tokens now carry this number as their "ver" claim, and
-- AuthMiddleware rejects any token whose ver is lower than the user's
-- current value. RefreshTokenRepository::revokeAllForUser bumps it, so every
-- "end all sessions" path also ends the access tokens immediately.
--
-- Existing tokens carry no ver claim, which counts as 0 = the default, so
-- nobody is signed out by deploying this.

-- @UP
ALTER TABLE users
    ADD COLUMN token_version INT UNSIGNED NOT NULL DEFAULT 0
        COMMENT 'Bumped to invalidate every access token issued before; see AuthMiddleware'
        AFTER password_hash;

-- @DOWN
ALTER TABLE users DROP COLUMN token_version;
