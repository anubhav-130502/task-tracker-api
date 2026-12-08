<?php

declare(strict_types=1);

namespace Tests\Feature;

use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\DatabaseTestCase;

/**
 * The browser app's session: refresh token in an httpOnly cookie, never in a
 * response body (see App\Helpers\RefreshTokenCookie).
 */
final class RefreshCookieTest extends DatabaseTestCase
{
    private const APP = ['X-Requested-With' => 'XMLHttpRequest'];

    /**
     * A request as the Angular app sends it: cookie mode, plus any cookies.
     *
     * @param array<string, string> $cookies
     * @param array<string, string> $headers
     */
    private function appRequest(string $method, string $path, ?array $body = null, array $cookies = [], array $headers = []): ResponseInterface
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest($method, 'http://localhost' . $path)
            ->withCookieParams($cookies);

        foreach (self::APP + $headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        if ($body !== null) {
            $request->getBody()->write((string) json_encode($body));
            $request->getBody()->rewind();
            $request = $request->withHeader('Content-Type', 'application/json');
        }

        return $this->app()->handle($request);
    }

    /** The tt_refresh Set-Cookie header of a response, or null. */
    private function setCookie(ResponseInterface $response): ?string
    {
        foreach ($response->getHeader('Set-Cookie') as $header) {
            if (str_starts_with($header, 'tt_refresh=')) {
                return $header;
            }
        }

        return null;
    }

    private function cookieValue(ResponseInterface $response): string
    {
        $header = (string) $this->setCookie($response);

        return rawurldecode(substr(strtok($header, ';') ?: '', strlen('tt_refresh=')));
    }

    private function appLogin(): ResponseInterface
    {
        $this->createUser('user@example.test');

        $response = $this->appRequest('POST', '/api/v1/auth/login', ['email' => 'user@example.test', 'password' => self::PASSWORD]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return $response;
    }

    public function testLoginPutsTheRefreshTokenInAnHttpOnlyCookieAndNotInTheBody(): void
    {
        $response = $this->appLogin();
        $data     = $this->decode($response)['data'];
        $cookie   = (string) $this->setCookie($response);

        self::assertArrayHasKey('access_token', $data);
        self::assertArrayNotHasKey('refresh_token', $data);

        self::assertStringContainsString('HttpOnly', $cookie);
        self::assertStringContainsString('SameSite=Strict', $cookie);
        self::assertStringContainsString('Path=/api/v1/auth', $cookie);
        self::assertNotSame('', $this->cookieValue($response));
    }

    public function testTheCookieRefreshesTheSessionAndRotates(): void
    {
        $login = $this->appLogin();
        $first = $this->cookieValue($login);

        $refreshed = $this->appRequest('POST', '/api/v1/auth/refresh', [], ['tt_refresh' => $first]);

        self::assertSame(200, $refreshed->getStatusCode(), (string) $refreshed->getBody());
        self::assertArrayNotHasKey('refresh_token', $this->decode($refreshed)['data']);
        self::assertArrayHasKey('access_token', $this->decode($refreshed)['data']);

        $second = $this->cookieValue($refreshed);
        self::assertNotSame('', $second);
        self::assertNotSame($first, $second);
    }

    public function testTheCookieIsIgnoredWithoutTheAppHeader(): void
    {
        // A cross-site form post can carry the cookie but not this header
        // (that needs a CORS preflight), so the cookie alone must not work.
        $cookie = $this->cookieValue($this->appLogin());

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', 'http://localhost/api/v1/auth/refresh')
            ->withCookieParams(['tt_refresh' => $cookie]);

        $response = $this->app()->handle($request);

        self::assertSame(422, $response->getStatusCode());
    }

    public function testRefreshWithoutACookieIsASessionExpiredAnswer(): void
    {
        self::assertSame(401, $this->appRequest('POST', '/api/v1/auth/refresh', [])->getStatusCode());
    }

    public function testLogoutEndsThisSessionAndClearsTheCookie(): void
    {
        $login  = $this->appLogin();
        $cookie = $this->cookieValue($login);
        $access = (string) $this->decode($login)['data']['access_token'];

        $logout = $this->appRequest('POST', '/api/v1/auth/logout', [], ['tt_refresh' => $cookie], $this->bearer($access));

        self::assertSame(200, $logout->getStatusCode(), (string) $logout->getBody());
        self::assertSame(1, $this->decode($logout)['data']['sessions_ended']);
        self::assertStringContainsString('Max-Age=0', (string) $this->setCookie($logout));

        // The old cookie no longer refreshes.
        self::assertSame(401, $this->appRequest('POST', '/api/v1/auth/refresh', [], ['tt_refresh' => $cookie])->getStatusCode());
    }

    public function testLogoutWithAnExpiredCookieDoesNotSignOutOtherDevices(): void
    {
        $login  = $this->appLogin();
        $access = (string) $this->decode($login)['data']['access_token'];
        $userId = (int) $this->decode($login)['data']['user']['id'];

        $this->login('user@example.test'); // another device

        // The app's cookie is gone: this must end nothing, NOT every session.
        $logout = $this->appRequest('POST', '/api/v1/auth/logout', [], [], $this->bearer($access));

        self::assertSame(0, $this->decode($logout)['data']['sessions_ended']);
        self::assertSame(2, $this->activeSessionCount($userId));
    }

    public function testChangingThePasswordReissuesTheCookie(): void
    {
        $login  = $this->appLogin();
        $access = (string) $this->decode($login)['data']['access_token'];

        $changed = $this->appRequest('POST', '/api/v1/auth/change-password', [
            'current_password'      => self::PASSWORD,
            'password'              => 'N3w-Passw0rd!x',
            'password_confirmation' => 'N3w-Passw0rd!x',
        ], ['tt_refresh' => $this->cookieValue($login)], $this->bearer($access));

        self::assertSame(200, $changed->getStatusCode(), (string) $changed->getBody());
        self::assertArrayNotHasKey('refresh_token', $this->decode($changed)['data']);

        $refreshed = $this->appRequest('POST', '/api/v1/auth/refresh', [], ['tt_refresh' => $this->cookieValue($changed)]);
        self::assertSame(200, $refreshed->getStatusCode(), (string) $refreshed->getBody());
    }

    public function testApiClientsStillGetTheRefreshTokenInTheBody(): void
    {
        $this->createUser('user@example.test');

        $data = $this->login('user@example.test'); // no X-Requested-With

        self::assertArrayHasKey('refresh_token', $data);
    }
}
