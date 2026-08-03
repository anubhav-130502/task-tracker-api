<?php

declare(strict_types=1);

namespace App\Exceptions;

final class NotFoundException extends ApiException
{
    protected int $statusCode = 404;

    public function __construct(string $message = 'The requested resource was not found.', array $errors = [])
    {
        parent::__construct($message, $errors);
    }
}
