<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * POST /api/v1/auth/login
 *
 * The password is only checked for presence here. Applying the password policy
 * at login would tell an attacker which stored passwords fail current rules,
 * and would lock out users whose password predates a policy change.
 */
final class LoginRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'email'    => 'required|string|email|max:255',
            'password' => 'required|string|max:255',
        ];
    }

    protected function messages(): array
    {
        return [
            'email.required'    => 'Your email address is required.',
            'email.email'       => 'Enter a valid email address.',
            'password.required' => 'Your password is required.',
        ];
    }
}
