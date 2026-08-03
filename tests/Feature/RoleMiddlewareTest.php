<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\ForbiddenException;
use App\Exceptions\UnauthorizedException;
use App\Middleware\AuthMiddleware;
use App\Middleware\RoleMiddleware;
use App\Models\Role;
use App\Models\User;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * RoleMiddleware is not attached to a route yet -- no feature needs it until
 * project management lands -- so it is exercised directly here.
 */
final class RoleMiddlewareTest extends TestCase
{
    private function userWithRole(string $slug, int $level): User
    {
        return User::fromArray([
            'id'          => 1,
            'uuid'        => '00000000-0000-4000-8000-000000000000',
            'role_id'     => 1,
            'first_name'  => 'Test',
            'last_name'   => 'User',
            'email'       => 'test@example.test',
            'status'      => 'active',
            'role_slug'   => $slug,
            'role_name'   => ucfirst($slug),
            'role_level'  => $level,
        ]);
    }

    private function handler(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return (new ResponseFactory())->createResponse(200);
            }
        };
    }

    private function requestAs(?User $user): ServerRequestInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/test');

        return $user === null ? $request : $request->withAttribute(AuthMiddleware::ATTR_USER, $user);
    }

    public function testAllowsAPermittedRole(): void
    {
        $response = RoleMiddleware::allow('admin', 'manager')->process(
            $this->requestAs($this->userWithRole('manager', 50)),
            $this->handler(),
        );

        self::assertSame(200, $response->getStatusCode());
    }

    public function testBlocksARoleThatIsNotListed(): void
    {
        $this->expectException(ForbiddenException::class);

        RoleMiddleware::allow('admin')->process(
            $this->requestAs($this->userWithRole('employee', 10)),
            $this->handler(),
        );
    }

    public function testForbiddenExceptionCarriesA403(): void
    {
        try {
            RoleMiddleware::allow('admin')->process(
                $this->requestAs($this->userWithRole('employee', 10)),
                $this->handler(),
            );
            self::fail('Expected a ForbiddenException.');
        } catch (ForbiddenException $e) {
            self::assertSame(403, $e->getStatusCode());
            self::assertStringContainsString('admin', $e->getMessage());
        }
    }

    public function testAtLeastAdmitsHigherPrivilegeRoles(): void
    {
        $response = RoleMiddleware::atLeast(50)->process(
            $this->requestAs($this->userWithRole('admin', 100)),
            $this->handler(),
        );

        self::assertSame(200, $response->getStatusCode());
    }

    public function testAtLeastRejectsLowerPrivilegeRoles(): void
    {
        $this->expectException(ForbiddenException::class);

        RoleMiddleware::atLeast(50)->process(
            $this->requestAs($this->userWithRole('employee', 10)),
            $this->handler(),
        );
    }

    public function testAtLeastAdmitsTheExactBoundary(): void
    {
        $response = RoleMiddleware::atLeast(50)->process(
            $this->requestAs($this->userWithRole('manager', 50)),
            $this->handler(),
        );

        self::assertSame(200, $response->getStatusCode());
    }

    public function testUnauthenticatedRequestIsRejected(): void
    {
        // Guarding a route by role but forgetting AuthMiddleware is a wiring bug.
        $this->expectException(UnauthorizedException::class);

        RoleMiddleware::allow('admin')->process($this->requestAs(null), $this->handler());
    }

    public function testRoleConstantsMatchTheSeededSlugs(): void
    {
        self::assertSame('admin', Role::ADMIN);
        self::assertSame('manager', Role::MANAGER);
        self::assertSame('employee', Role::EMPLOYEE);
    }
}
