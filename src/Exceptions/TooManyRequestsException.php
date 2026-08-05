<?php

declare(strict_types=1);

namespace App\Exceptions;

final class TooManyRequestsException extends ApiException
{
    protected int $statusCode = 429;

    public function __construct(string $message = 'Too many attempts. Please try again later.', array $errors = [])
    {
        parent::__construct($message, $errors);
    }
}
