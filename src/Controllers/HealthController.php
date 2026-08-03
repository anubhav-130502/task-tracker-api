<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\HealthService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Liveness / readiness endpoints. The only routes that exist so far.
 */
final class HealthController extends AbstractController
{
    public function __construct(private readonly HealthService $healthService)
    {
    }

    /**
     * GET /health - readiness probe, reports 503 when a dependency is down.
     */
    public function health(Request $request, Response $response): Response
    {
        $status = $this->healthService->status();

        if ($status['status'] !== 'ok') {
            return $this->failure(
                $response,
                'One or more dependencies are unavailable.',
                [['field' => 'database', 'message' => 'The database connection could not be established.']],
                503,
            );
        }

        return $this->ok($response, $status, 'Service is healthy.');
    }

    /**
     * GET /api/v1/ping - cheap liveness probe with no dependency checks.
     */
    public function ping(Request $request, Response $response): Response
    {
        return $this->ok($response, ['pong' => true, 'timestamp' => gmdate(DATE_ATOM)], 'pong');
    }
}
