<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Services\PermissionService;
use App\Validators\UpdateRolePermissionsRequestValidator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PermissionController extends AbstractController
{
    public function __construct(
        private readonly PermissionService $permissions,
        private readonly UpdateRolePermissionsRequestValidator $updateValidator,
    ) {
    }

    /** GET /api/v1/permissions */
    public function index(Request $request, Response $response): Response
    {
        $actor = AuthMiddleware::user($request);

        return $this->ok($response, $this->permissions->matrix($actor), 'Permissions retrieved.');
    }

    /** PUT /api/v1/roles/{id}/permissions */
    public function updateForRole(Request $request, Response $response, array $args): Response
    {
        $actor = AuthMiddleware::user($request);
        $data  = $this->updateValidator->validate($this->body($request));
        $keys  = array_map('strval', (array) ($data['permission_keys'] ?? []));

        $this->permissions->updateRoleGrants($actor, (int) $args['id'], $keys);

        return $this->ok($response, $this->permissions->matrix($actor), 'Permissions updated.');
    }
}
