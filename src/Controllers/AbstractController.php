<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Helpers\ApiResponse;
use App\Validators\Validator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Shared controller conveniences.
 *
 * Controllers are a thin HTTP boundary: read the request, delegate to a
 * service, hand the result to ApiResponse. No SQL, no business rules.
 */
abstract class AbstractController
{
    protected function ok(Response $response, mixed $data = [], string $message = ''): Response
    {
        return ApiResponse::success($response, $data, $message);
    }

    protected function created(Response $response, mixed $data = [], string $message = 'Resource created.'): Response
    {
        return ApiResponse::created($response, $data, $message);
    }

    protected function noContent(Response $response, string $message = 'Resource deleted.'): Response
    {
        return ApiResponse::success($response, [], $message);
    }

    protected function failure(Response $response, string $message, array $errors = [], int $status = 400): Response
    {
        return ApiResponse::error($response, $message, $errors, $status);
    }

    /**
     * Parsed JSON body as an array (never null).
     *
     * @return array<string, mixed>
     */
    protected function body(Request $request): array
    {
        $parsed = $request->getParsedBody();

        return is_array($parsed) ? $parsed : [];
    }

    /**
     * @return array<string, mixed>
     */
    protected function query(Request $request): array
    {
        return $request->getQueryParams();
    }

    /**
     * Validate the request body, throwing a ValidationException (422) on failure.
     *
     * @param array<string, string|list<string>> $rules
     * @param array<string, string>              $messages
     *
     * @return array<string, mixed> The validated subset of the input.
     */
    protected function validate(Request $request, array $rules, array $messages = []): array
    {
        return Validator::make($this->body($request), $rules, $messages)->validate();
    }

    /**
     * Validate query-string parameters (pagination, filters).
     *
     * @param array<string, string|list<string>> $rules
     *
     * @return array<string, mixed>
     */
    protected function validateQuery(Request $request, array $rules, array $messages = []): array
    {
        return Validator::make($this->query($request), $rules, $messages)->validate();
    }
}
