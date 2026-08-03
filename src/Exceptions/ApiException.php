<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Base class for every exception the application raises deliberately.
 *
 * Anything extending this is considered "expected" and is rendered to the
 * client with its own status code and message; anything else becomes a 500.
 */
class ApiException extends RuntimeException
{
    /** @var list<array{field?: string, message: string}> */
    protected array $errors;

    protected int $statusCode = 400;

    public function __construct(
        string $message = 'The request could not be processed.',
        array $errors = [],
        ?int $statusCode = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);

        $this->errors = array_values($errors);

        if ($statusCode !== null) {
            $this->statusCode = $statusCode;
        }
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /** @return list<array{field?: string, message: string}> */
    public function getErrors(): array
    {
        return $this->errors;
    }
}
