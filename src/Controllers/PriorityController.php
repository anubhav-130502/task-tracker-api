<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Services\PriorityService;
use App\Validators\CreatePriorityRequestValidator;
use App\Validators\UpdatePriorityRequestValidator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * GET /priorities stays open to every signed-in user - it backs the
 * priority picker on the task form. Every mutation is admin-only (see
 * PriorityService).
 */
final class PriorityController extends AbstractController
{
    public function __construct(
        private readonly PriorityService $priorities,
        private readonly CreatePriorityRequestValidator $createValidator,
        private readonly UpdatePriorityRequestValidator $updateValidator,
    ) {
    }

    /** GET /api/v1/priorities */
    public function index(Request $request, Response $response): Response
    {
        return $this->ok($response, ['priorities' => $this->priorities->list()], 'Priorities retrieved.');
    }

    /** POST /api/v1/priorities */
    public function store(Request $request, Response $response): Response
    {
        $data     = $this->createValidator->validate($this->body($request));
        $priority = $this->priorities->create(AuthMiddleware::user($request), $data);

        return $this->created($response, ['priority' => $priority->toArray()], 'Priority created.');
    }

    /** PUT /api/v1/priorities/{id} */
    public function update(Request $request, Response $response, array $args): Response
    {
        $data     = $this->updateValidator->validate($this->body($request));
        $priority = $this->priorities->update(AuthMiddleware::user($request), (int) $args['id'], $data);

        return $this->ok($response, ['priority' => $priority->toArray()], 'Priority updated.');
    }

    /** DELETE /api/v1/priorities/{id} */
    public function destroy(Request $request, Response $response, array $args): Response
    {
        $this->priorities->delete(AuthMiddleware::user($request), (int) $args['id']);

        return $this->ok($response, [], 'Priority deleted.');
    }
}
