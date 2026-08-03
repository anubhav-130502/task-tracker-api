<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Exceptions\ForbiddenException;
use App\Exceptions\UnauthorizedException;
use App\Models\User;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;

/**
 * Authorisation gate. Must run INSIDE AuthMiddleware, which supplies the user.
 *
 * Because Slim runs middleware LIFO, "inside" means adding it BEFORE
 * AuthMiddleware on the route:
 *
 *     $group->get('/reports', [ReportController::class, 'index'])
 *         ->add(RoleMiddleware::allow('admin', 'manager'))   // runs second
 *         ->add(AuthMiddleware::class);                      // runs first
 *
 * Two styles are available:
 *   - allow('admin', 'manager')  exact role slugs
 *   - atLeast(Role::MANAGER)     minimum privilege level, so a new role above
 *                                Manager is covered without editing routes
 *
 * It takes no container dependencies, so it can be constructed inline per route.
 */
final class RoleMiddleware implements MiddlewareInterface
{
    /**
     * @param list<string> $allowedSlugs
     */
    private function __construct(
        private readonly array $allowedSlugs = [],
        private readonly ?int $minimumLevel = null,
    ) {
    }

    /**
     * Restrict to an explicit set of role slugs.
     */
    public static function allow(string ...$slugs): self
    {
        return new self(array_values($slugs));
    }

    /**
     * Restrict to roles at or above a privilege level (Admin 100 > Manager 50 >
     * Employee 10).
     */
    public static function atLeast(int $level): self
    {
        return new self([], $level);
    }

    public function process(Request $request, RequestHandler $handler): Response
    {
        $user = $request->getAttribute(AuthMiddleware::ATTR_USER);

        if (!$user instanceof User) {
            // A route guarded by role but not by authentication is a wiring bug.
            throw new UnauthorizedException('Authentication is required.');
        }

        if ($user->role === null) {
            throw new ForbiddenException('This account has no role assigned.');
        }

        if ($this->allowedSlugs !== [] && !$user->hasRole(...$this->allowedSlugs)) {
            throw new ForbiddenException($this->denialMessage());
        }

        if ($this->minimumLevel !== null && !$user->hasAtLeastLevel($this->minimumLevel)) {
            throw new ForbiddenException($this->denialMessage());
        }

        return $handler->handle($request);
    }

    private function denialMessage(): string
    {
        if ($this->allowedSlugs !== []) {
            return sprintf(
                'This action requires one of the following roles: %s.',
                implode(', ', $this->allowedSlugs),
            );
        }

        return 'Your role does not have permission to perform this action.';
    }
}
