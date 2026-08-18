<?php

declare(strict_types=1);

namespace App\Controllers;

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
    ) {
    }

    /**
     * POST /api/v1/auth/login
     *
     * 200 on success, 401 on bad credentials, 403 if suspended, 422 if invalid.
     */
    public function login(Request $request, Response $response): Response
    {
        $data = $this->loginValidator->validate($this->body($request));

        $result = $this->authService->login(
            email:     (string) $data['email'],
            password:  (string) $data['password'],
            userAgent: RequestContext::userAgent($request),
            ip:        RequestContext::clientIp($request),
        );

        return $this->ok(
            $response,
            $result['tokens'] + ['user' => $this->userPayload($result['user'])],
            'Signed in successfully.',
        );
    }

    /**
     * POST /api/v1/auth/refresh
     *
     * Rotates the refresh token: the presented one is revoked and replaced.
     * 200 on success, 401 if the token is expired, unknown or already used.
     */
    public function refresh(Request $request, Response $response): Response
    {
        $data = $this->refreshValidator->validate($this->body($request));

        $result = $this->authService->refresh(
            refreshToken: (string) $data['refresh_token'],
            userAgent:    RequestContext::userAgent($request),
            ip:           RequestContext::clientIp($request),
        );

        return $this->ok(
            $response,
            $result['tokens'] + ['user' => $this->userPayload($result['user'])],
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
        $data = $this->logoutValidator->validate($this->body($request));
        $user = AuthMiddleware::user($request);

        $ended = $this->authService->logout($user, $data['refresh_token'] ?? null);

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
