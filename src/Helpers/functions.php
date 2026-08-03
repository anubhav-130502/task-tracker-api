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
