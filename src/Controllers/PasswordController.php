<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Helpers\RefreshTokenCookie;
use App\Helpers\RequestContext;
use App\Middleware\AuthMiddleware;
use App\Services\PasswordResetService;
use App\Validators\ChangePasswordRequestValidator;
use App\Validators\ForgotPasswordRequestValidator;
use App\Validators\ResetPasswordRequestValidator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Forgot / reset / change password.
 */
final class PasswordController extends AbstractController
{
    public function __construct(
        private readonly PasswordResetService $passwordResetService,
        private readonly ForgotPasswordRequestValidator $forgotValidator,
        private readonly ResetPasswordRequestValidator $resetValidator,
        private readonly ChangePasswordRequestValidator $changeValidator,
        private readonly bool $exposeResetToken,
        private readonly RefreshTokenCookie $cookie,
    ) {
    }

    /**
     * POST /api/v1/auth/forgot-password
     *
     * Always 200, whether or not the address has an account -- a 404 here would
     * turn the endpoint into a user-enumeration oracle.
     */
    public function forgot(Request $request, Response $response): Response
    {
        $data = $this->forgotValidator->validate($this->body($request));

        $token = $this->passwordResetService->requestReset(
            email:     (string) $data['email'],
            ip:        RequestContext::clientIp($request),
            userAgent: RequestContext::userAgent($request),
        );

        // Development affordance only: with no mailer wired up, the token would
        // otherwise be unreachable. settings.security.expose_reset_token is
        // forced off when APP_ENV=production.
        $payload = ($this->exposeResetToken && $token !== null)
            ? ['reset_token' => $token]
            : [];

        return $this->ok(
            $response,
            $payload,
            'If an account exists for that email address, a password reset link has been sent.',
        );
    }

    /**
     * POST /api/v1/auth/reset-password
     *
     * 200 on success, 422 if the token is invalid, used or expired.
     */
    public function reset(Request $request, Response $response): Response
    {
        $data = $this->resetValidator->validate($this->body($request));

        $this->passwordResetService->resetPassword(
            token:       (string) $data['token'],
            newPassword: (string) $data['password'],
        );

        return $this->ok(
            $response,
            [],
            'Your password has been reset. Please sign in with your new password.',
        );
    }

    /**
     * POST /api/v1/auth/change-password  (authenticated)
     *
     * Revokes every existing session and returns a fresh token pair so the
     * caller stays signed in while everyone else is signed out.
     */
    public function change(Request $request, Response $response): Response
    {
        $data = $this->changeValidator->validate($this->body($request));
        $user = AuthMiddleware::user($request);

        $tokens = $this->passwordResetService->changePassword(
            user:            $user,
            currentPassword: (string) $data['current_password'],
            newPassword:     (string) $data['password'],
            userAgent:       RequestContext::userAgent($request),
            ip:              RequestContext::clientIp($request),
        );

        // Every session was just ended; the browser app's replacement refresh
        // token goes into its cookie (see RefreshTokenCookie).
        return $this->ok(
            $this->cookie->deliver($request, $response, $tokens),
            $this->cookie->bodyTokens($request, $tokens),
            'Your password has been changed. All other sessions have been signed out.',
        );
    }
}
