<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * POST /api/v1/auth/logout
 *
 * The refresh token is optional: supplying it ends that one session, omitting
 * it ends every session for the caller.
 */
final class LogoutRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'refresh_token' => 'nullable|string|max:2048',
        ];
    }
}
