<?php

declare(strict_types=1);

namespace App\Exceptions;

final class ForbiddenException extends ApiException
{
    protected int $statusCode = 403;

    public function __construct(string $message = 'You are not allowed to perform this action.', array $errors = [])
    {
        parent::__construct($message, $errors);
    }
}
