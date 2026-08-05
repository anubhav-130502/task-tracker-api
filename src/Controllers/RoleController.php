<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Repositories\RoleRepository;
use App\Services\RoleService;
use App\Validators\CreateRoleRequestValidator;
use App\Validators\UpdateRoleRequestValidator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * GET /roles stays open to every signed-in user - it backs the role picker
 * on the user form and needs no special permission. Every mutation is
 * routed through RoleService, which is admin-only (see RoleService docblock
 * for why the three system roles stay mostly fixed).
 */
final class RoleController extends AbstractController
{
    public function __construct(
        private readonly RoleRepository $roles,
        private readonly RoleService $roleService,
        private readonly CreateRoleRequestValidator $createValidator,
        private readonly UpdateRoleRequestValidator $updateValidator,
    ) {
    }

    /** GET /api/v1/roles */
    public function index(Request $request, Response $response): Response
    {
        $roles = array_map(
            static fn ($role): array => $role->toArray(),
            $this->roles->all(),
        );

        return $this->ok($response, ['roles' => $roles], 'Roles retrieved.');
    }

    /** POST /api/v1/roles */
    public function store(Request $request, Response $response): Response
    {
        $data = $this->createValidator->validate($this->body($request));
        $role = $this->roleService->create(AuthMiddleware::user($request), $data);

        return $this->created($response, ['role' => $role->toArray()], 'Role created.');
    }

    /** PUT /api/v1/roles/{id} */
    public function update(Request $request, Response $response, array $args): Response
    {
        $data = $this->updateValidator->validate($this->body($request));
        $role = $this->roleService->update(AuthMiddleware::user($request), (int) $args['id'], $data);

        return $this->ok($response, ['role' => $role->toArray()], 'Role updated.');
    }

    /** DELETE /api/v1/roles/{id} */
    public function destroy(Request $request, Response $response, array $args): Response
    {
        $this->roleService->delete(AuthMiddleware::user($request), (int) $args['id']);

        return $this->ok($response, [], 'Role deleted.');
    }
}
