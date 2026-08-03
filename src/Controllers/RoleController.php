<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\RoleRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Read-only role list, so clients can populate a role picker without hard-coding
 * slugs that must stay in step with the database.
 */
final class RoleController extends AbstractController
{
    public function __construct(private readonly RoleRepository $roles)
    {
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
}
