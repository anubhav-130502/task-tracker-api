<?php

declare(strict_types=1);

use App\Helpers\Env;

/**
 * Every runtime knob lives here and is sourced from the environment.
 * Nothing else in the codebase should read $_ENV / getenv() directly.
 */
$appEnv   = (string) env('APP_ENV', 'production');
$appDebug = Env::bool('APP_DEBUG', false);

return [
    'app' => [
        'name'     => (string) env('APP_NAME', 'Task Tracker API'),
        'env'      => $appEnv,
        'debug'    => $appDebug,
        'url'      => (string) env('APP_URL', 'http://localhost:8080'),
        // Prefix in front of the routes in config/routes.php when this app
        // isn't mounted at the web server's document root (e.g. "/taskio"
        // when the front controller is reached via rxconnect.space/taskio/api).
        // Leave empty at the root. Without this, Slim's router compares the
        // FULL request path against routes registered as "/api/v1/...", finds
        // no match, and returns a 404 "endpoint does not exist" for every request.
        'base_path' => (string) env('APP_BASE_PATH', ''),
        'version'  => (string) env('APP_VERSION', '1.0.0'),
        'timezone' => (string) env('APP_TIMEZONE', 'UTC'),
    ],

    'error' => [
        // Detailed payloads are only ever exposed outside production.
        'display_error_details' => $appDebug && $appEnv !== 'production',
        'log_errors'            => true,
        'log_error_details'     => true,
    ],

    'db' => [
        'driver'      => (string) env('DB_DRIVER', 'mysql'),
        'host'        => (string) env('DB_HOST', '127.0.0.1'),
        'port'        => Env::int('DB_PORT', 3306),
        'database'    => (string) env('DB_DATABASE', 'task_tracker'),
        'username'    => (string) env('DB_USERNAME', 'root'),
        'password'    => (string) env('DB_PASSWORD', ''),
        'charset'     => (string) env('DB_CHARSET', 'utf8mb4'),
        'collation'   => (string) env('DB_COLLATION', 'utf8mb4_unicode_ci'),
    ],

    'jwt' => [
        'secret'      => (string) env('JWT_SECRET', ''),
        'algo'        => (string) env('JWT_ALGO', 'HS256'),
        'issuer'      => (string) env('JWT_ISSUER', 'task-tracker-api'),
        'audience'    => (string) env('JWT_AUDIENCE', 'task-tracker-web'),
        'access_ttl'  => Env::int('JWT_ACCESS_TTL', 3600),
        'refresh_ttl' => Env::int('JWT_REFRESH_TTL', 1209600),
        'leeway'      => Env::int('JWT_LEEWAY', 10),

        // The browser app's refresh token travels in this httpOnly cookie
        // (see App\Helpers\RefreshTokenCookie). Path defaults to the auth
        // endpoints' own path; Secure defaults to on whenever APP_URL is https.
        'refresh_cookie' => [
            'name'     => (string) env('REFRESH_COOKIE_NAME', 'tt_refresh'),
            'path'     => (string) env('REFRESH_COOKIE_PATH', ''),
            'domain'   => (string) env('REFRESH_COOKIE_DOMAIN', ''),
            'samesite' => (string) env('REFRESH_COOKIE_SAMESITE', 'Strict'),
            'secure'   => in_array(strtolower((string) env('REFRESH_COOKIE_SECURE', '')), ['', 'auto'], true)
                ? null
                : Env::bool('REFRESH_COOKIE_SECURE', true),
        ],
    ],

    'security' => [
        // bcrypt work factor. 12 is a sane 2020s default; raise as hardware improves.
        'bcrypt_cost'          => Env::int('BCRYPT_COST', 12),
        'password_reset_ttl'   => Env::int('PASSWORD_RESET_TTL', 3600),
        // Seconds a user must wait between password-reset requests.
        'password_reset_throttle' => Env::int('PASSWORD_RESET_THROTTLE', 60),
        // Rolling window (seconds) shared by every throttle below.
        'throttle_window' => Env::int('THROTTLE_WINDOW', 900),
        // Failed logins allowed for one account / one IP within the window
        // before further attempts are rejected with 429, regardless of
        // whether the password would have been correct.
        'login_max_attempts_per_account' => Env::int('LOGIN_MAX_ATTEMPTS_PER_ACCOUNT', 5),
        'login_max_attempts_per_ip'      => Env::int('LOGIN_MAX_ATTEMPTS_PER_IP', 20),
        'login_max_attempts_per_account_global' => Env::int('LOGIN_MAX_ATTEMPTS_PER_ACCOUNT_GLOBAL', 50),
        // Forgot-password requests allowed from one IP within the window,
        // independent of the existing per-account throttle above (which only
        // limits repeat requests for the SAME account).
        'password_reset_max_attempts_per_ip' => Env::int('PASSWORD_RESET_MAX_ATTEMPTS_PER_IP', 10),
        // With no mailer wired up yet, the reset token is returned in the response
        // so the flow is usable locally. Never enable this in production.
        'expose_reset_token'   => Env::bool('EXPOSE_RESET_TOKEN', false) && $appEnv !== 'production',
    ],

    'mail' => [
        // 'log' writes the rendered HTML under storage/logs/mail/ instead of
        // sending, so templates and triggers can be exercised without real
        // SMTP credentials. Switch to 'smtp' once the block below is filled in.
        'driver'       => (string) env('MAIL_MAILER', 'log'),
        'host'         => (string) env('MAIL_HOST', ''),
        'port'         => Env::int('MAIL_PORT', 587),
        'username'     => (string) env('MAIL_USERNAME', ''),
        'password'     => (string) env('MAIL_PASSWORD', ''),
        'encryption'   => (string) env('MAIL_ENCRYPTION', 'tls'),
        'from_address' => (string) env('MAIL_FROM_ADDRESS', 'no-reply@tasktracker.test'),
        'from_name'    => (string) env('MAIL_FROM_NAME', 'Task Tracker'),
        // Where an email's "View task" link points - the Angular app, not this API.
        'frontend_url' => rtrim((string) env('FRONTEND_URL', 'http://localhost:4200'), '/'),
    ],

    'cors' => [
        'allowed_origins'   => Env::list('CORS_ALLOWED_ORIGINS', ['http://localhost:4200']),
        'allowed_methods'   => Env::list('CORS_ALLOWED_METHODS', ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS']),
        'allowed_headers'   => Env::list('CORS_ALLOWED_HEADERS', ['Content-Type', 'Authorization', 'X-Requested-With']),
        // Content-Disposition carries the export filename (see ExportService)
        // - without exposing it, the browser's fetch/XHR API cannot read it
        // cross-origin even though the header is present on the response.
        'exposed_headers'   => Env::list('CORS_EXPOSED_HEADERS', ['Content-Disposition']),
        // Must be true for the browser app: its auth calls carry the refresh
        // token cookie (see App\Helpers\RefreshTokenCookie).
        'allow_credentials' => Env::bool('CORS_ALLOW_CREDENTIALS', true),
        'max_age'           => Env::int('CORS_MAX_AGE', 86400),
    ],

    'logger' => [
        'name'  => (string) env('LOG_NAME', 'app'),
        'path'  => (string) env('LOG_PATH', 'storage/logs/app.log'),
        // Unset LOG_LEVEL: debug locally, info in production (debug logs every
        // request detail and grows the log fast).
        'level' => (string) env('LOG_LEVEL', $appEnv === 'production' ? 'info' : 'debug'),
    ],
];
