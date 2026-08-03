<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * POST /api/v1/users/{id}/reset-password
 *
 * No `current_password`: an administrator does not know the target's password.
 * That is exactly why this route is policy-gated and audit-logged, and why it
 * revokes every session the target has.
 */
final class AdminResetPasswordRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'password'              => 'required|string|password|max:255|confirmed',
            'password_confirmation' => 'required|string',
        ];
    }

    protected function messages(): array
    {
        return [
            'password.required'              => 'Choose a new password for this user.',
            'password.confirmed'             => 'The password confirmation does not match.',
            'password_confirmation.required' => 'Confirm the new password.',
        ];
    }
}
