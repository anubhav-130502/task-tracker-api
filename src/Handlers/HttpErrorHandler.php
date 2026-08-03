<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Exceptions\ApiException;
use App\Helpers\ApiResponse;
use Psr\Http\Message\ResponseInterface;
use Slim\Exception\HttpMethodNotAllowedException;
use Slim\Exception\HttpNotFoundException;
use Slim\Exception\HttpException;
use Slim\Handlers\ErrorHandler;
use Throwable;

/**
 * Renders every uncaught throwable as the standard JSON envelope.
 *
 * Application exceptions (anything extending ApiException) keep their own
 * status, message and field errors. Slim's HTTP exceptions are mapped to
 * friendly messages. Everything else is a 500 whose internals are only
 * revealed when display_error_details is enabled.
 */
final class HttpErrorHandler extends ErrorHandler
{
    protected function respond(): ResponseInterface
    {
        $exception = $this->exception;
        $response  = $this->responseFactory->createResponse();

        [$status, $message, $errors] = $this->describe($exception);

        // Preserve the Allow header so clients get a spec-compliant 405.
        if ($exception instanceof HttpMethodNotAllowedException) {
            $response = $response->withHeader('Allow', implode(', ', $exception->getAllowedMethods()));
        }

        return ApiResponse::error(
            $response,
            $message,
            $errors,
            $status,
            $this->debugData($exception, $status),
        );
    }

    /**
     * @return array{0: int, 1: string, 2: list<array<string, string>>}
     */
    private function describe(Throwable $exception): array
    {
        if ($exception instanceof ApiException) {
            return [$exception->getStatusCode(), $exception->getMessage(), $exception->getErrors()];
        }

        if ($exception instanceof HttpNotFoundException) {
            return [404, 'The requested endpoint does not exist.', []];
        }

        if ($exception instanceof HttpMethodNotAllowedException) {
            return [
                405,
                sprintf(
                    'Method %s is not allowed for this endpoint. Allowed: %s.',
                    $this->method ?? 'UNKNOWN',
                    implode(', ', $exception->getAllowedMethods()),
                ),
                [],
            ];
        }

        if ($exception instanceof HttpException) {
            return [$exception->getCode(), $exception->getDescription(), []];
        }

        // Unexpected failure: never leak the real message to the client.
        return [
            500,
            $this->displayErrorDetails
                ? $exception->getMessage()
                : 'An internal server error occurred. Please try again later.',
            [],
        ];
    }

    /**
     * Debug details ride inside `data` so the four-key envelope never changes shape.
     */
    private function debugData(Throwable $exception, int $status): array
    {
        if (!$this->displayErrorDetails || $exception instanceof ApiException) {
            return [];
        }

        return [
            'debug' => [
                'type'    => $exception::class,
                'message' => $exception->getMessage(),
                'file'    => $exception->getFile(),
                'line'    => $exception->getLine(),
                'status'  => $status,
                'trace'   => array_slice(explode("\n", $exception->getTraceAsString()), 0, 15),
            ],
        ];
    }
}
