<?php

declare(strict_types=1);

namespace App\Helpers;

/**
 * Thin reader over the process environment.
 *
 * Values arrive from .env (via vlucas/phpdotenv) or from real environment
 * variables in production; both land in $_ENV / $_SERVER as strings, so this
 * class is responsible for turning them back into PHP scalars.
 */
final class Env
{
    /**
     * Precedence is deliberate: getenv() FIRST, then $_ENV / $_SERVER.
     *
     * Under the web SAPI, variables_order defaults to "GPCS" -- no "E" -- so
     * $_ENV and $_SERVER do not contain real environment variables. phpdotenv
     * then sees them as unset and writes the .env values into both. Reading
     * $_ENV first would therefore let a stale .env file on a server silently
     * override injected secrets such as DB_PASSWORD or JWT_SECRET.
     *
     * createImmutable() never calls putenv(), so getenv() returns only genuine
     * environment variables. Consulting it first gives the expected 12-factor
     * precedence: real environment beats .env, which beats the default.
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        $value = getenv($key);

        if ($value === false) {
            $value = $_ENV[$key] ?? $_SERVER[$key] ?? null;
        }

        if ($value === false || $value === null || $value === '') {
            return $default;
        }

        return self::coerce((string) $value);
    }

    /**
     * Read a value that must be present; used for secrets that have no safe default.
     */
    public static function require(string $key): mixed
    {
        $value = self::get($key);

        if ($value === null) {
            throw new \RuntimeException(sprintf('Missing required environment variable [%s].', $key));
        }

        return $value;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        return filter_var(self::get($key, $default), FILTER_VALIDATE_BOOLEAN);
    }

    public static function int(string $key, int $default = 0): int
    {
        $value = self::get($key, $default);

        return is_numeric($value) ? (int) $value : $default;
    }

    /**
     * Split a comma separated variable into a trimmed list.
     *
     * @return list<string>
     */
    public static function list(string $key, array $default = []): array
    {
        $value = self::get($key);

        if (!is_string($value) || trim($value) === '') {
            return $default;
        }

        return array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $v): bool => $v !== ''));
    }

    private static function coerce(string $value): mixed
    {
        // Strip surrounding quotes that some .env styles keep.
        if (strlen($value) > 1 && str_starts_with($value, '"') && str_ends_with($value, '"')) {
            $value = substr($value, 1, -1);
        }

        return match (strtolower($value)) {
            'true', '(true)'   => true,
            'false', '(false)' => false,
            'null', '(null)'   => null,
            'empty', '(empty)' => '',
            default            => $value,
        };
    }
}
