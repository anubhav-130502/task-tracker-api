<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * Fixed-window hit counter backing RateLimiterService.
 *
 * One row per bucket key. `hit()` is a single atomic UPSERT: if the existing
 * window has expired the row is reset to 1, otherwise it is incremented -
 * there is no read-then-write race between concurrent requests hitting the
 * same key.
 */
final class RateLimitRepository extends AbstractRepository
{
    /**
     * Record a hit for $key and return the number of hits within the current window.
     */
    public function hit(string $key, int $windowSeconds): int
    {
        $this->run(
            'INSERT INTO rate_limits (bucket_key, attempts, window_started_at)
             VALUES (:key, 1, NOW())
             ON DUPLICATE KEY UPDATE
                 attempts = IF(window_started_at <= NOW() - INTERVAL :window_a SECOND, 1, attempts + 1),
                 window_started_at = IF(window_started_at <= NOW() - INTERVAL :window_b SECOND, NOW(), window_started_at)',
            ['key' => $key, 'window_a' => $windowSeconds, 'window_b' => $windowSeconds],
        );

        return (int) $this->fetchColumn(
            'SELECT attempts FROM rate_limits WHERE bucket_key = :key',
            ['key' => $key],
        );
    }

    public function clear(string $key): void
    {
        $this->execute('DELETE FROM rate_limits WHERE bucket_key = :key', ['key' => $key]);
    }
}
