<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * POST /api/v1/auth/change-password
 *
 * `different:current_password` stops a user "changing" to the password they
 * already have, which would revoke every session for no benefit.
 */
final class ChangePasswordRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'current_password'      => 'required|string|max:255',
            'password'              => 'required|string|password|max:255|confirmed|different:current_password',
            'password_confirmation' => 'required|string',
        ];
    }

    protected function messages(): array
    {
        return [
            'current_password.required'      => 'Your current password is required.',
            'password.required'              => 'Choose a new password.',
            'password.different'             => 'The new password must be different from your current password.',
            'password.confirmed'             => 'The password confirmation does not match.',
            'password_confirmation.required' => 'Confirm your new password.',
        ];
    }
}
