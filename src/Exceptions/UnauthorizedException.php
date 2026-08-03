<?php

declare(strict_types=1);

namespace App\Exceptions;

final class UnauthorizedException extends ApiException
{
    protected int $statusCode = 401;

    public function __construct(string $message = 'Authentication is required.', array $errors = [])
    {
        parent::__construct($message, $errors);
    }
}
