<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Exceptions\ForbiddenException;
use App\Exceptions\UnauthorizedException;
use App\Models\User;
use App\Repositories\UserRepository;
use App\Services\TokenService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;

/**
 * Bearer-token gate.
 *
 * Verifying the JWT signature is not enough on its own. A token stays
 * cryptographically valid until it expires, so this also RELOADS the user on
 * every request: an account that was suspended or deleted one minute ago must
 * not keep working for the remaining lifetime of its access token.
 *
 * Downstream handlers read the authenticated user with:
 *
 *     $request->getAttribute(AuthMiddleware::ATTR_USER)     // App\Models\User
 *     $request->getAttribute(AuthMiddleware::ATTR_USER_ID)  // int
 */
final class AuthMiddleware implements MiddlewareInterface
{
    public const ATTR_TOKEN   = 'auth.token';
    public const ATTR_USER    = 'auth.user';
    public const ATTR_USER_ID = 'auth.user_id';

    public function __construct(
        private readonly TokenService $tokenService,
        private readonly UserRepository $users,
    ) {
    }

    public function process(Request $request, RequestHandler $handler): Response
    {
        $payload = $this->tokenService->decode($this->extractToken($request));

        $userId = (int) ($payload['sub'] ?? 0);

        if ($userId <= 0) {
            throw new UnauthorizedException('The access token is missing a subject claim.');
        }

        $user = $this->users->findById($userId);

        if ($user === null) {
            throw new UnauthorizedException('The account for this token no longer exists.');
        }

        if ($user->isSuspended()) {
            throw new ForbiddenException('This account has been suspended.');
        }

        if (!$user->isActive()) {
            throw new ForbiddenException('This account is not active.');
        }

        // Every session of this user was ended after the token was issued
        // (password change, sign-out everywhere, ...). Checked after the status
        // checks so a suspended user still gets the specific "suspended" answer.
        if ((int) ($payload['ver'] ?? 0) < $user->tokenVersion) {
            throw new UnauthorizedException('This session has ended. Please sign in again.');
        }

        $request = $request
            ->withAttribute(self::ATTR_TOKEN, $payload)
            ->withAttribute(self::ATTR_USER, $user)
            ->withAttribute(self::ATTR_USER_ID, $user->id);

        return $handler->handle($request);
    }

    /**
     * Convenience accessor for controllers.
     */
    public static function user(Request $request): User
    {
        $user = $request->getAttribute(self::ATTR_USER);

        if (!$user instanceof User) {
            // Reaching here means the route was not wrapped in this middleware.
            throw new UnauthorizedException('Authentication is required.');
        }

        return $user;
    }

    private function extractToken(Request $request): string
    {
        $header = $request->getHeaderLine('Authorization');

        if ($header === '') {
            throw new UnauthorizedException('Authorization header is missing.');
        }

        if (!preg_match('/^Bearer\s+(\S+)$/i', $header, $matches)) {
            throw new UnauthorizedException('Authorization header must use the Bearer scheme.');
        }

        return $matches[1];
    }
}
