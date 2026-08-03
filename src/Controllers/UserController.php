<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Services\UserService;
use App\Validators\AdminResetPasswordRequestValidator;
use App\Validators\CreateUserRequestValidator;
use App\Validators\ListUsersRequestValidator;
use App\Validators\UpdateUserRequestValidator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * User administration endpoints.
 *
 * Route-level RoleMiddleware keeps Employees out; the finer per-target rules
 * live in UserPolicy and are applied by UserService.
 */
final class UserController extends AbstractController
{
    public function __construct(
        private readonly UserService $users,
        private readonly ListUsersRequestValidator $listValidator,
        private readonly CreateUserRequestValidator $createValidator,
        private readonly UpdateUserRequestValidator $updateValidator,
        private readonly AdminResetPasswordRequestValidator $resetValidator,
    ) {
    }

    /**
     * GET /api/v1/users
     * Supports search, role/status filters, sorting and pagination.
     */
    public function index(Request $request, Response $response): Response
    {
        $query  = $this->listValidator->validate($this->query($request));
        $result = $this->users->list(AuthMiddleware::user($request), $query);

        return $this->ok($response, $result, 'Users retrieved.');
    }

    /** GET /api/v1/users/{id} */
    public function show(Request $request, Response $response, array $args): Response
    {
        $user = $this->users->find(AuthMiddleware::user($request), (int) $args['id']);

        return $this->ok($response, ['user' => $user->toArray()], 'User retrieved.');
    }

    /** POST /api/v1/users */
    public function store(Request $request, Response $response): Response
    {
        $data = $this->createValidator->validate($this->body($request));
        $user = $this->users->create(AuthMiddleware::user($request), $data);

        return $this->created($response, ['user' => $user->toArray()], 'User created.');
    }

    /** PUT /api/v1/users/{id} */
    public function update(Request $request, Response $response, array $args): Response
    {
        $data = $this->updateValidator->validate($this->body($request));
        $user = $this->users->update(AuthMiddleware::user($request), (int) $args['id'], $data);

        return $this->ok($response, ['user' => $user->toArray()], 'User updated.');
    }

    /** DELETE /api/v1/users/{id} — soft delete. */
    public function destroy(Request $request, Response $response, array $args): Response
    {
        $this->users->delete(AuthMiddleware::user($request), (int) $args['id']);

        return $this->ok($response, [], 'User deleted.');
    }

    /** PATCH /api/v1/users/{id}/restore */
    public function restore(Request $request, Response $response, array $args): Response
    {
        $user = $this->users->restore(AuthMiddleware::user($request), (int) $args['id']);

        return $this->ok($response, ['user' => $user->toArray()], 'User restored.');
    }

    /** PATCH /api/v1/users/{id}/activate */
    public function activate(Request $request, Response $response, array $args): Response
    {
        $user = $this->users->activate(AuthMiddleware::user($request), (int) $args['id']);

        return $this->ok($response, ['user' => $user->toArray()], 'User activated.');
    }

    /** PATCH /api/v1/users/{id}/deactivate — also ends all their sessions. */
    public function deactivate(Request $request, Response $response, array $args): Response
    {
        $user = $this->users->deactivate(AuthMiddleware::user($request), (int) $args['id']);

        return $this->ok($response, ['user' => $user->toArray()], 'User deactivated.');
    }

    /** POST /api/v1/users/{id}/reset-password */
    public function resetPassword(Request $request, Response $response, array $args): Response
    {
        $data = $this->resetValidator->validate($this->body($request));

        $user = $this->users->resetPassword(
            AuthMiddleware::user($request),
            (int) $args['id'],
            (string) $data['password'],
        );

        return $this->ok(
            $response,
            ['user' => $user->toArray()],
            'Password reset. All of this user\'s sessions have been signed out.',
        );
    }
}
