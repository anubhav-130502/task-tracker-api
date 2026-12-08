<?php

declare(strict_types=1);

namespace App\Helpers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Delivers the refresh token to the browser app as an httpOnly cookie, so
 * no JavaScript on the page - including injected JavaScript - can read it.
 * The access token is then kept only in the app's memory.
 *
 * COOKIE MODE is opted into per request with `X-Requested-With:
 * XMLHttpRequest`, which the Angular app sends on every auth call:
 *
 *   - Only in cookie mode is the cookie READ. A cross-site page can't send
 *     that header without a CORS preflight, which only the configured origins
 *     pass - so a forged request can never ride on the cookie (and the
 *     SameSite attribute blocks it independently).
 *   - In cookie mode the refresh token is NEVER put in a response body. A
 *     script that calls /auth/refresh gets an access token at most - it can't
 *     take a long-lived refresh token away with it.
 *
 * Without the header everything works as before (refresh token in the JSON
 * body): API clients, scripts, the test suite.
 */
final class RefreshTokenCookie
{
    /**
     * @param array{name?: string, path?: string, domain?: string, secure?: bool|null, samesite?: string, lifetime: int, app_url?: string} $config
     */
    public function __construct(private readonly array $config)
    {
    }

    public function isCookieMode(Request $request): bool
    {
        return strcasecmp($request->getHeaderLine('X-Requested-With'), 'XMLHttpRequest') === 0;
    }

    /** The refresh token from the cookie - only ever in cookie mode. */
    public function read(Request $request): ?string
    {
        if (!$this->isCookieMode($request)) {
            return null;
        }

        $value = $request->getCookieParams()[$this->name()] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function attach(Request $request, Response $response, string $refreshToken): Response
    {
        return $response->withAddedHeader('Set-Cookie', $this->header($request, $refreshToken, (int) $this->config['lifetime']));
    }

    public function clear(Request $request, Response $response): Response
    {
        return $response->withAddedHeader('Set-Cookie', $this->header($request, '', -1));
    }

    /**
     * Token-pair response data for this request: in cookie mode without the
     * refresh token (it goes in the cookie instead).
     *
     * @param array<string, mixed> $tokens
     *
     * @return array<string, mixed>
     */
    public function bodyTokens(Request $request, array $tokens): array
    {
        if ($this->isCookieMode($request)) {
            unset($tokens['refresh_token'], $tokens['refresh_expires_in']);
        }

        return $tokens;
    }

    /**
     * Sets the cookie (cookie mode) and returns $response; a no-op otherwise.
     *
     * @param array<string, mixed> $tokens
     */
    public function deliver(Request $request, Response $response, array $tokens): Response
    {
        if (!$this->isCookieMode($request) || !isset($tokens['refresh_token'])) {
            return $response;
        }

        return $this->attach($request, $response, (string) $tokens['refresh_token']);
    }

    private function name(): string
    {
        return (string) ($this->config['name'] ?? 'tt_refresh');
    }

    private function header(Request $request, string $value, int $maxAge): string
    {
        $parts = [
            $this->name() . '=' . rawurlencode($value),
            'Path=' . $this->path($request),
            'Max-Age=' . max(0, $maxAge),
            'HttpOnly',
            'SameSite=' . $this->sameSite(),
        ];

        if ($maxAge < 0) {
            $parts[] = 'Expires=Thu, 01 Jan 1970 00:00:00 GMT';
        }

        if (($this->config['domain'] ?? '') !== '') {
            $parts[] = 'Domain=' . $this->config['domain'];
        }

        if ($this->secure()) {
            $parts[] = 'Secure';
        }

        return implode('; ', $parts);
    }

    /**
     * Sent only to the auth endpoints (refresh, logout, ...), not with every
     * API call. Derived from the request when not configured, so it is right
     * whatever prefix the API is mounted under: ".../api/v1/auth/login" ->
     * ".../api/v1/auth".
     */
    private function path(Request $request): string
    {
        $configured = (string) ($this->config['path'] ?? '');

        if ($configured !== '') {
            return $configured;
        }

        $path = rtrim($request->getUri()->getPath(), '/');
        $cut  = strrpos($path, '/');

        return $cut === false || $cut === 0 ? '/' : substr($path, 0, $cut);
    }

    private function sameSite(): string
    {
        $value = ucfirst(strtolower((string) ($this->config['samesite'] ?? 'Strict')));

        return in_array($value, ['Strict', 'Lax', 'None'], true) ? $value : 'Strict';
    }

    /** Secure by default whenever the API runs over https; SameSite=None requires it. */
    private function secure(): bool
    {
        $configured = $this->config['secure'] ?? null;

        if (is_bool($configured)) {
            return $configured;
        }

        return $this->sameSite() === 'None' || str_starts_with((string) ($this->config['app_url'] ?? ''), 'https://');
    }
}
