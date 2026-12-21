<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Exceptions\ApiException;
use App\Exceptions\UnauthorizedException;
use App\Helpers\RefreshTokenCookie;
use App\Helpers\RequestContext;
use App\Middleware\AuthMiddleware;
use App\Models\User;
use App\Services\AuthService;
use App\Validators\LoginRequestValidator;
use App\Validators\LogoutRequestValidator;
use App\Validators\RefreshTokenRequestValidator;
use App\Validators\UpdateTimezoneRequestValidator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Session endpoints: login, refresh, logout and the authenticated profile.
 *
 * Thin by design -- parse, delegate, respond. Every rule lives in AuthService.
 */
final class AuthController extends AbstractController
{
    public function __construct(
        private readonly AuthService $authService,
        private readonly LoginRequestValidator $loginValidator,
        private readonly RefreshTokenRequestValidator $refreshValidator,
        private readonly LogoutRequestValidator $logoutValidator,
        private readonly UpdateTimezoneRequestValidator $timezoneValidator,
        private readonly RefreshTokenCookie $cookie,
    ) {
    }

    /**
     * POST /api/v1/auth/login
     *
     * 200 on success, 401 on bad credentials, 403 if suspended, 422 if invalid.
     */
    // public function login(Request $request, Response $response): Response
    // {
    //     $data = $this->loginValidator->validate($this->body($request));

    //     $result = $this->authService->login(
    //         email:     (string) $data['email'],
    //         password:  (string) $data['password'],
    //         userAgent: RequestContext::userAgent($request),
    //         ip:        RequestContext::clientIp($request),
    //     );

        

    //     // The browser app (cookie mode) gets its refresh token as an httpOnly
    //     // cookie instead of in the body - see RefreshTokenCookie.
    //     return $this->ok(
    //         $this->cookie->deliver($request, $response, $result['tokens']),
    //         $this->cookie->bodyTokens($request, $result['tokens']) + ['user' => $this->userPayload($result['user'])],
    //         'Signed in successfully.',
    //     );
    // }

    public function login(Request $request, Response $response): Response
    {
        try {
            $data = $this->loginValidator->validate($this->body($request));

            $result = $this->authService->login(
                email:     (string) $data['email'],
                password:  (string) $data['password'],
                userAgent: RequestContext::userAgent($request),
                ip:        RequestContext::clientIp($request),
            );

            // The browser app (cookie mode) gets its refresh token
            // as an httpOnly cookie instead of in the body.
            return $this->ok(
                $this->cookie->deliver($request, $response, $result['tokens']),
                $this->cookie->bodyTokens($request, $result['tokens'])
                    + ['user' => $this->userPayload($result['user'])],
                'Signed in successfully.',
            );

        } catch (ApiException $e) {
            // Expected failures (401, 403, 422) keep their own status and message.
            throw $e;
        } catch (\Throwable $e) {

            // Log the complete error
            error_log('Login Error: ' . $e->getMessage());
            error_log($e->getTraceAsString());

            // Return error response (debugging only)
            return $this->failure(
                $response,
                'Login failed: ' . $e->getMessage(),
                [['message' => $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine()]],
                500,
            );
        }
    }

    /**
     * POST /api/v1/auth/refresh
     *
     * Rotates the refresh token: the presented one is revoked and replaced.
     * 200 on success, 401 if the token is expired, unknown or already used.
     */
    public function refresh(Request $request, Response $response): Response
    {
        $body = $this->body($request);

        // A refresh token in the body (API clients) wins; otherwise the
        // browser app's cookie. Neither: the usual 422 for a body client, a
        // plain "session over" for the app, whose cookie is gone or expired.
        if (!isset($body['refresh_token']) && $this->cookie->isCookieMode($request)) {
            $refreshToken = $this->cookie->read($request)
                ?? throw new UnauthorizedException('Your session has expired. Please sign in again.');
        } else {
            $refreshToken = (string) $this->refreshValidator->validate($body)['refresh_token'];
        }

        $result = $this->authService->refresh(
            refreshToken: $refreshToken,
            userAgent:    RequestContext::userAgent($request),
            ip:           RequestContext::clientIp($request),
        );

        return $this->ok(
            $this->cookie->deliver($request, $response, $result['tokens']),
            $this->cookie->bodyTokens($request, $result['tokens']) + ['user' => $this->userPayload($result['user'])],
            'Session refreshed.',
        );
    }

    /**
     * POST /api/v1/auth/logout
     *
     * With a refresh_token: ends that session. Without: ends all of them.
     */
    public function logout(Request $request, Response $response): Response
    {
        $body = $this->body($request);
        $data = $this->logoutValidator->validate($body);
        $user = AuthMiddleware::user($request);

        if (!array_key_exists('refresh_token', $body) && $this->cookie->isCookieMode($request)) {
            // The browser app signs out THIS session - the one in its cookie.
            // No cookie (already expired) means nothing to end; it must not
            // fall through to "no token = sign out of every device".
            $cookieToken = $this->cookie->read($request);
            $ended       = $cookieToken === null ? 0 : $this->authService->logout($user, $cookieToken);
            $response    = $this->cookie->clear($request, $response);
        } else {
            $ended = $this->authService->logout($user, $data['refresh_token'] ?? null);
        }

        return $this->ok(
            $response,
            ['sessions_ended' => $ended],
            $ended > 1 ? 'Signed out of all sessions.' : 'Signed out successfully.',
        );
    }

    /**
     * GET /api/v1/auth/me
     */
    public function me(Request $request, Response $response): Response
    {
        return $this->ok(
            $response,
            ['user' => $this->userPayload(AuthMiddleware::user($request))],
            'Current user retrieved.',
        );
    }

    /**
     * PATCH /api/v1/auth/timezone
     *
     * Called silently by the frontend right after login with the browser's
     * detected zone - no user-facing form anywhere triggers this.
     */
    public function updateTimezone(Request $request, Response $response): Response
    {
        $data = $this->timezoneValidator->validate($this->body($request));
        $user = AuthMiddleware::user($request);

        $updated = $this->authService->updateTimezone($user, (string) $data['timezone']);

        return $this->ok($response, ['user' => $this->userPayload($updated)], 'Timezone updated.');
    }

    /**
     * The user, plus the capability keys their role has been granted -
     * lets the frontend show admin-adjacent UI to a non-Admin role that's
     * been given specific access, not just to Admin itself.
     *
     * @return array<string, mixed>
     */
    private function userPayload(User $user): array
    {
        return $user->toArray() + ['permissions' => $this->authService->permissionsFor($user)];
    }
}
