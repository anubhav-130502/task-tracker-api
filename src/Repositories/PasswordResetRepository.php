<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * Persists password-reset tokens.
 *
 * As with refresh tokens, only the SHA-256 hash is stored; the raw token exists
 * solely in the email sent to the user.
 */
final class PasswordResetRepository extends AbstractRepository
{
    public function store(
        int $userId,
        string $tokenHash,
        string $expiresAt,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): int {
        $this->run(
            'INSERT INTO password_resets (user_id, token_hash, requested_ip, user_agent, expires_at)
             VALUES (:user_id, :token_hash, INET6_ATON(:ip), :user_agent, :expires_at)',
            [
                'user_id'    => $userId,
                'token_hash' => $tokenHash,
                'ip'         => $ipAddress,
                'user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 255),
                'expires_at' => $expiresAt,
            ],
        );

        return (int) $this->pdo()->lastInsertId();
    }

    /**
     * Find a token that is still redeemable: unused and unexpired.
     *
     * @return array<string, mixed>|null
     */
    public function findRedeemable(string $tokenHash): ?array
    {
        return $this->fetchOne(
            'SELECT id, user_id, token_hash, expires_at, used_at
             FROM password_resets
             WHERE token_hash = :hash AND used_at IS NULL AND expires_at > NOW()
             LIMIT 1',
            ['hash' => $tokenHash],
        );
    }

    public function markUsed(int $id): void
    {
        $this->execute('UPDATE password_resets SET used_at = NOW() WHERE id = :id', ['id' => $id]);
    }

    /**
     * Invalidate any outstanding requests, so issuing a new link kills the old one.
     */
    public function invalidateAllForUser(int $userId): int
    {
        return $this->execute(
            'UPDATE password_resets SET used_at = NOW() WHERE user_id = :id AND used_at IS NULL',
            ['id' => $userId],
        );
    }

    /**
     * Timestamp of the most recent request, used for throttling.
     */
    public function lastRequestedAt(int $userId): ?string
    {
        $value = $this->fetchColumn(
            'SELECT created_at FROM password_resets WHERE user_id = :id ORDER BY id DESC LIMIT 1',
            ['id' => $userId],
        );

        return $value === false || $value === null ? null : (string) $value;
    }

    public function purgeExpired(int $days = 7): int
    {
        return $this->execute(
            'DELETE FROM password_resets WHERE expires_at < DATE_SUB(NOW(), INTERVAL :days DAY)',
            ['days' => $days],
        );
    }
}
