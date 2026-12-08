<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\RateLimitRepository;

/**
 * Fixed-window request throttle for unauthenticated, abuse-prone endpoints
 * (login, forgot-password). Backed by a single `rate_limits` table so it
 * works the same across multiple PHP-FPM/web-server processes, unlike an
 * in-memory counter.
 */
final class RateLimiterService extends AbstractService
{
    public function __construct(private readonly RateLimitRepository $limits)
    {
    }

    /**
     * Record a hit against $key and report whether it has exceeded $maxAttempts
     * within the trailing $windowSeconds.
     */
    public function tooManyAttempts(string $key, int $maxAttempts, int $windowSeconds): bool
    {
        return $this->limits->hit($key, $windowSeconds) > $maxAttempts;
    }

    /**
     * Reset a bucket, e.g. after a successful login clears the failed-attempt count.
     */
    /** Whether a bucket is already at its limit - checking does NOT count as an attempt. */
    public function isLimited(string $key, int $maxAttempts, int $windowSeconds): bool
    {
        return $this->limits->attempts($key, $windowSeconds) >= $maxAttempts;
    }

    /** Record one attempt (e.g. a failed login) against a bucket. */
    public function hit(string $key, int $windowSeconds): void
    {
        $this->limits->hit($key, $windowSeconds);
    }

    public function clear(string $key): void
    {
        $this->limits->clear($key);
    }
}
