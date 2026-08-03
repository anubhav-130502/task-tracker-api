<?php

declare(strict_types=1);

namespace App\Middleware;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;

/**
 * Cross-origin support for the Angular client.
 *
 * Registered as the outermost middleware so that CORS headers are present on
 * every response - including 404s, 500s and preflight requests that never
 * reach a route.
 */
final class CorsMiddleware implements MiddlewareInterface
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly array $config,
    ) {
    }

    public function process(Request $request, RequestHandler $handler): Response
    {
        // Preflight requests are answered here; they must not hit the router.
        $response = strtoupper($request->getMethod()) === 'OPTIONS'
            ? $this->responseFactory->createResponse(204)
            : $handler->handle($request);

        return $this->withCorsHeaders($response, $request);
    }

    private function withCorsHeaders(Response $response, Request $request): Response
    {
        $origin = $this->resolveOrigin($request->getHeaderLine('Origin'));

        if ($origin === null) {
            return $response;
        }

        $response = $response
            ->withHeader('Access-Control-Allow-Origin', $origin)
            ->withHeader('Access-Control-Allow-Methods', implode(', ', (array) $this->config['allowed_methods']))
            ->withHeader('Access-Control-Allow-Headers', implode(', ', (array) $this->config['allowed_headers']))
            ->withHeader('Access-Control-Max-Age', (string) $this->config['max_age']);

        if ($origin !== '*') {
            // Responses differ per origin, so caches must key on it.
            $response = $response->withAddedHeader('Vary', 'Origin');
        }

        if (!empty($this->config['exposed_headers'])) {
            $response = $response->withHeader('Access-Control-Expose-Headers', implode(', ', (array) $this->config['exposed_headers']));
        }

        if ($this->config['allow_credentials'] === true && $origin !== '*') {
            $response = $response->withHeader('Access-Control-Allow-Credentials', 'true');
        }

        return $response;
    }

    /**
     * Echo back the caller's origin when it is allow-listed; a wildcard config
     * allows anything.
     */
    private function resolveOrigin(string $requestOrigin): ?string
    {
        $allowed = (array) $this->config['allowed_origins'];

        if (in_array('*', $allowed, true)) {
            return $this->config['allow_credentials'] === true && $requestOrigin !== '' ? $requestOrigin : '*';
        }

        if ($requestOrigin !== '' && in_array($requestOrigin, $allowed, true)) {
            return $requestOrigin;
        }

        return null;
    }
}
