<?php

declare(strict_types=1);

namespace App\Helpers;

use Psr\Http\Message\ResponseInterface as Response;

/**
 * Single source of truth for the API envelope.
 *
 * Every response the API emits - success, failure, or unhandled error - is
 * serialised through this class so clients can rely on exactly four keys:
 *
 *   { "success": bool, "message": string, "data": object|array, "errors": array }
 */
final class ApiResponse
{
    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    public static function success(
        Response $response,
        mixed $data = [],
        string $message = '',
        int $status = 200,
    ): Response {
        return self::write($response, [
            'success' => true,
            'message' => $message,
            'data'    => self::normaliseData($data),
            'errors'  => [],
        ], $status);
    }

    public static function created(Response $response, mixed $data = [], string $message = 'Resource created.'): Response
    {
        return self::success($response, $data, $message, 201);
    }

    /**
     * @param list<array{field?: string, message: string}> $errors
     */
    public static function error(
        Response $response,
        string $message,
        array $errors = [],
        int $status = 400,
        mixed $data = [],
    ): Response {
        return self::write($response, [
            'success' => false,
            'message' => $message,
            'data'    => self::normaliseData($data),
            'errors'  => array_values($errors),
        ], $status);
    }

    /**
     * Build the raw envelope without a PSR-7 response - used by the shutdown
     * handler, which runs after the response pipeline is gone.
     */
    public static function payload(bool $success, string $message, mixed $data = [], array $errors = []): string
    {
        return (string) json_encode([
            'success' => $success,
            'message' => $message,
            'data'    => self::normaliseData($data),
            'errors'  => array_values($errors),
        ], self::JSON_FLAGS);
    }

    private static function write(Response $response, array $payload, int $status): Response
    {
        $response->getBody()->write((string) json_encode($payload, self::JSON_FLAGS));

        return $response
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withStatus($status);
    }

    /**
     * An empty payload must serialise as {} rather than [], while genuine
     * lists (collections) must stay arrays.
     */
    private static function normaliseData(mixed $data): mixed
    {
        if ($data === [] || $data === null) {
            return new \stdClass();
        }

        return $data;
    }
}
