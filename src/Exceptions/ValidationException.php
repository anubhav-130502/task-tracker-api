<?php

declare(strict_types=1);

namespace App\Exceptions;

final class ValidationException extends ApiException
{
    protected int $statusCode = 422;

    /**
     * @param list<array{field: string, message: string}> $errors
     */
    public function __construct(array $errors = [], string $message = 'The given data was invalid.')
    {
        parent::__construct($message, $errors);
    }
}
