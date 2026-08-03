<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * POST /api/v1/auth/refresh
 */
final class RefreshTokenRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'refresh_token' => 'required|string|max:2048',
        ];
    }

    protected function messages(): array
    {
        return [
            'refresh_token.required' => 'A refresh token is required.',
        ];
    }
}
