<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * POST /api/v1/auth/reset-password
 *
 * `password` uses the shared password policy rule (8+ chars, upper, lower,
 * digit) and must be echoed in `password_confirmation`.
 */
final class ResetPasswordRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'token'                 => 'required|string|min:32|max:128',
            'password'              => 'required|string|password|max:255|confirmed',
            'password_confirmation' => 'required|string',
        ];
    }

    protected function messages(): array
    {
        return [
            'token.required'                 => 'The reset token is required.',
            'password.required'              => 'Choose a new password.',
            'password.confirmed'             => 'The password confirmation does not match.',
            'password_confirmation.required' => 'Confirm your new password.',
        ];
    }
}
