<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Exceptions\ApiException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;

/**
 * Decodes JSON request bodies into the parsed body.
 *
 * Slim ships a body-parsing middleware, but it silently ignores malformed
 * JSON. This version fails loudly with a 400 in the standard envelope so the
 * client gets an actionable message instead of a mysterious null body.
 */
final class JsonBodyParserMiddleware implements MiddlewareInterface
{
    public function process(Request $request, RequestHandler $handler): Response
    {
        $contentType = $request->getHeaderLine('Content-Type');

        if (str_contains(strtolower($contentType), 'application/json')) {
            $raw = (string) $request->getBody();

            if (trim($raw) === '') {
                // An empty body is legitimate (e.g. DELETE); treat it as no data.
                $request = $request->withParsedBody([]);
            } else {
                try {
                    $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
                } catch (\JsonException $e) {
                    throw new ApiException(
                        'The request body contains invalid JSON.',
                        [['field' => 'body', 'message' => $e->getMessage()]],
                        400,
                        $e,
                    );
                }

                if (!is_array($decoded)) {
                    throw new ApiException(
                        'The request body must be a JSON object.',
                        [['field' => 'body', 'message' => 'Expected a JSON object or array at the top level.']],
                        400,
                    );
                }

                $request = $request->withParsedBody($decoded);
            }
        }

        return $handler->handle($request);
    }
}
