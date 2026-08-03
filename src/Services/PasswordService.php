<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Password hashing primitives.
 *
 * Wraps PHP's password_* functions so the work factor is configured in exactly
 * one place and the rest of the codebase never touches a raw hashing call.
 */
final class PasswordService extends AbstractService
{
    /**
     * A real cost-12 bcrypt hash of a random value nobody knows, used to burn
     * the same CPU when an account does not exist. See verifyDummy().
     *
     * It must be a genuinely valid hash: password_verify() against a malformed
     * string returns in ~32ms instead of ~356ms, which would leak exactly the
     * timing difference this is meant to hide. Keep in sync with BCRYPT_COST.
     */
    private const DUMMY_HASH = '$2y$12$1G5GHUUgfEBEjltHT7BhIuYi3haslymJuA6podEKRuohQPT6PLhKi';

    public function __construct(private readonly int $cost = 12)
    {
    }

    public function hash(string $plainText): string
    {
        return password_hash($plainText, PASSWORD_BCRYPT, ['cost' => $this->cost]);
    }

    public function verify(string $plainText, string $hash): bool
    {
        return $hash !== '' && password_verify($plainText, $hash);
    }

    /**
     * Whether a stored hash was produced with an outdated cost and should be
     * upgraded on the next successful login.
     */
    public function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, PASSWORD_BCRYPT, ['cost' => $this->cost]);
    }

    /**
     * Run a throwaway verification when the account was not found.
     *
     * Without this, "unknown email" returns measurably faster than "wrong
     * password", which turns the login endpoint into a user-enumeration oracle.
     */
    public function verifyDummy(string $plainText): void
    {
        password_verify($plainText, self::DUMMY_HASH);
    }
}
