<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Services\DashboardService;
use App\Validators\DashboardQueryRequestValidator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * The signed-in user's personal dashboard: their own workload plus a
 * recent-activity feed. One read-only endpoint, no id-scoped routes — like
 * NotificationController, everything here is inherently "my" data.
 */
final class DashboardController extends AbstractController
{
    public function __construct(
        private readonly DashboardService $dashboard,
        private readonly DashboardQueryRequestValidator $queryValidator,
    ) {
    }

    /**
     * GET /api/v1/dashboard?project_id=&days=&priority_id=
     *
     * All three filters are optional and additive on top of the caller's own
     * scope (see DashboardService/DashboardRepository) — an id the caller
     * can't see just narrows the result to nothing, never widens it, so no
     * extra policy check is needed beyond the shape validation here.
     */
    public function summary(Request $request, Response $response): Response
    {
        $query = $this->queryValidator->validate($this->query($request));

        $data = $this->dashboard->summary(
            AuthMiddleware::user($request),
            projectId: isset($query['project_id']) ? (int) $query['project_id'] : null,
            days: isset($query['days']) ? (int) $query['days'] : null,
            priorityId: isset($query['priority_id']) ? (int) $query['priority_id'] : null,
        );

        return $this->ok($response, $data, 'Dashboard retrieved.');
    }
}
