<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * POST /api/v1/auth/forgot-password
 */
final class ForgotPasswordRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'email' => 'required|string|email|max:255',
        ];
    }

    protected function messages(): array
    {
        return [
            'email.required' => 'Your email address is required.',
            'email.email'    => 'Enter a valid email address.',
        ];
    }
}
