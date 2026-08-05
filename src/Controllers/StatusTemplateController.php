<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Services\StatusTemplateService;
use App\Validators\CreateStatusTemplateRequestValidator;
use App\Validators\UpdateStatusTemplateRequestValidator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * The board-status templates a new board's columns are copied from. GET
 * stays open to every signed-in user (reference data); every mutation is
 * admin-only (see StatusTemplateService).
 */
final class StatusTemplateController extends AbstractController
{
    public function __construct(
        private readonly StatusTemplateService $templates,
        private readonly CreateStatusTemplateRequestValidator $createValidator,
        private readonly UpdateStatusTemplateRequestValidator $updateValidator,
    ) {
    }

    /** GET /api/v1/status-templates */
    public function index(Request $request, Response $response): Response
    {
        return $this->ok($response, ['templates' => $this->templates->list()], 'Status templates retrieved.');
    }

    /** POST /api/v1/status-templates */
    public function store(Request $request, Response $response): Response
    {
        $data     = $this->createValidator->validate($this->body($request));
        $template = $this->templates->create(AuthMiddleware::user($request), $data);

        return $this->created($response, ['template' => $template], 'Status template created.');
    }

    /** PUT /api/v1/status-templates/{id} */
    public function update(Request $request, Response $response, array $args): Response
    {
        $data     = $this->updateValidator->validate($this->body($request));
        $template = $this->templates->update(AuthMiddleware::user($request), (int) $args['id'], $data);

        return $this->ok($response, ['template' => $template], 'Status template updated.');
    }

    /** DELETE /api/v1/status-templates/{id} */
    public function destroy(Request $request, Response $response, array $args): Response
    {
        $this->templates->delete(AuthMiddleware::user($request), (int) $args['id']);

        return $this->ok($response, [], 'Status template deleted.');
    }
}
