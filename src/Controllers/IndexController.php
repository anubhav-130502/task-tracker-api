<?php

declare(strict_types=1);

namespace App\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * API root - a discovery document so a bare GET / is not a 404.
 */
final class IndexController extends AbstractController
{
    /**
     * @param array<string, mixed> $appSettings
     */
    public function __construct(private readonly array $appSettings)
    {
    }

    public function index(Request $request, Response $response): Response
    {
        return $this->ok($response, [
            'name'      => $this->appSettings['name'],
            'version'   => $this->appSettings['version'],
            'endpoints' => [
                'health' => '/health',
                'ping'   => '/api/v1/ping',
            ],
        ], 'Task Tracker API is running.');
    }
}
