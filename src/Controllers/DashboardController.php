<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Services\DashboardService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * The signed-in user's personal dashboard: their own workload plus a
 * recent-activity feed. One read-only endpoint, no id-scoped routes — like
 * NotificationController, everything here is inherently "my" data.
 */
final class DashboardController extends AbstractController
{
    public function __construct(private readonly DashboardService $dashboard)
    {
    }

    /** GET /api/v1/dashboard */
    public function summary(Request $request, Response $response): Response
    {
        $data = $this->dashboard->summary(AuthMiddleware::user($request));

        return $this->ok($response, $data, 'Dashboard retrieved.');
    }
}
