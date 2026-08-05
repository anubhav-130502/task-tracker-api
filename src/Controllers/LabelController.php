<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Services\LabelService;
use App\Validators\CreateLabelRequestValidator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Project-scoped label list and creation - the tags a task can carry.
 */
final class LabelController extends AbstractController
{
    public function __construct(
        private readonly LabelService $labels,
        private readonly CreateLabelRequestValidator $createValidator,
    ) {
    }

    /** GET /api/v1/projects/{id}/labels */
    public function index(Request $request, Response $response, array $args): Response
    {
        $labels = $this->labels->list(AuthMiddleware::user($request), (int) $args['id']);

        return $this->ok($response, ['labels' => $labels], 'Labels retrieved.');
    }

    /** POST /api/v1/projects/{id}/labels */
    public function store(Request $request, Response $response, array $args): Response
    {
        $data  = $this->createValidator->validate($this->body($request));
        $label = $this->labels->create(AuthMiddleware::user($request), (int) $args['id'], $data);

        return $this->created($response, ['label' => $label->toArray()], 'Label created.');
    }
}
