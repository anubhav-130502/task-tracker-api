<?php

declare(strict_types=1);

use App\Helpers\Env;

if (!function_exists('env')) {
    /**
     * Read an environment variable with type coercion and a fallback default.
     */
    function env(string $key, mixed $default = null): mixed
    {
        return Env::get($key, $default);
    }
}

if (!function_exists('base_path')) {
    /**
     * Absolute path to the project root, optionally suffixed with $path.
     */
    function base_path(string $path = ''): string
    {
        $root = dirname(__DIR__, 2);

        return $path === '' ? $root : $root . DIRECTORY_SEPARATOR . ltrim($path, '/\\');
    }
}

if (!function_exists('e')) {
    /**
     * HTML-escapes a value for interpolation into a plain-PHP template (see
     * resources/mail/*.php). Every value a mail template prints - task
     * titles, comment bodies, people's names - is free-text the API accepted
     * from some user, so it is never trusted verbatim in an HTML context.
     */
    function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
}
