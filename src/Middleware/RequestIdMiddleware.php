<?php

declare(strict_types=1);

namespace App\Middleware;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;

/**
 * Assigns a correlation id to every request so a client-reported failure can
 * be traced back to a specific log line.
 */
final class RequestIdMiddleware implements MiddlewareInterface
{
    public const ATTR_REQUEST_ID = 'request.id';
    private const HEADER         = 'X-Request-Id';

    public function process(Request $request, RequestHandler $handler): Response
    {
        $requestId = $request->getHeaderLine(self::HEADER);

        if ($requestId === '' || strlen($requestId) > 128) {
            $requestId = bin2hex(random_bytes(8));
        }

        $response = $handler->handle($request->withAttribute(self::ATTR_REQUEST_ID, $requestId));

        return $response->withHeader(self::HEADER, $requestId);
    }
}
