<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * Persists refresh tokens.
 *
 * Only the SHA-256 hash of a token is ever stored, so a database leak cannot be
 * replayed against /auth/refresh. Lookups are therefore by `jti` (which travels
 * inside the signed JWT) and the stored hash is compared with hash_equals().
 */
final class RefreshTokenRepository extends AbstractRepository
{
    /**
     * @return int The new row id, used as parent_id when this token is rotated.
     */
    public function store(
        int $userId,
        string $jti,
        string $tokenHash,
        string $expiresAt,
        ?int $parentId = null,
        ?string $userAgent = null,
        ?string $ipAddress = null,
    ): int {
        $this->run(
            'INSERT INTO refresh_tokens (user_id, parent_id, jti, token_hash, user_agent, ip_address, expires_at)
             VALUES (:user_id, :parent_id, :jti, :token_hash, :user_agent, INET6_ATON(:ip), :expires_at)',
            [
                'user_id'    => $userId,
                'parent_id'  => $parentId,
                'jti'        => $jti,
                'token_hash' => $tokenHash,
                'user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 255),
                'ip'         => $ipAddress,
                'expires_at' => $expiresAt,
            ],
        );

        return (int) $this->pdo()->lastInsertId();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByJti(string $jti): ?array
    {
        return $this->fetchOne(
            'SELECT id, user_id, parent_id, jti, token_hash, expires_at, revoked_at
             FROM refresh_tokens WHERE jti = :jti LIMIT 1',
            ['jti' => $jti],
        );
    }

    public function revoke(int $id): void
    {
        $this->execute(
            'UPDATE refresh_tokens SET revoked_at = NOW() WHERE id = :id AND revoked_at IS NULL',
            ['id' => $id],
        );
    }

    /**
     * Revoke every live token for a user. Used on password change/reset and when
     * token reuse is detected.
     *
     * @return int Number of sessions ended.
     */
    public function revokeAllForUser(int $userId): int
    {
        // Ending every session must end the ACCESS tokens too, not leave them
        // valid until they expire: bumping the version makes AuthMiddleware
        // reject every access token issued before now (see migration 027).
        $this->execute(
            'UPDATE users SET token_version = token_version + 1 WHERE id = :id',
            ['id' => $userId],
        );

        return $this->execute(
            'UPDATE refresh_tokens SET revoked_at = NOW() WHERE user_id = :id AND revoked_at IS NULL',
            ['id' => $userId],
        );
    }

    /**
     * Housekeeping: drop tokens that expired more than $days ago.
     */
    public function purgeExpired(int $days = 30): int
    {
        return $this->execute(
            'DELETE FROM refresh_tokens WHERE expires_at < DATE_SUB(NOW(), INTERVAL :days DAY)',
            ['days' => $days],
        );
    }

    public function countActiveForUser(int $userId): int
    {
        return (int) $this->fetchColumn(
            'SELECT COUNT(*) FROM refresh_tokens
             WHERE user_id = :id AND revoked_at IS NULL AND expires_at > NOW()',
            ['id' => $userId],
        );
    }
}
