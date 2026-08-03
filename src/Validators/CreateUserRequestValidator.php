<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * POST /api/v1/users
 *
 * A password is required because no mailer exists yet — an administrator sets
 * the initial credential and shares it out of band. When invitation emails are
 * added this becomes optional, with a generated password and `invited` status.
 */
final class CreateUserRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'first_name' => 'required|string|min:1|max:100',
            'last_name'  => 'required|string|min:1|max:100',
            'email'      => 'required|string|email|max:255',
            'password'   => 'required|string|password|max:255',
            'role'       => 'required|string|in:admin,manager,employee',
            'job_title'  => 'nullable|string|max:100',
            'timezone'   => 'nullable|string|max:64',
            'status'     => 'nullable|string|in:invited,active,suspended',
        ];
    }

    protected function messages(): array
    {
        return [
            'first_name.required' => 'A first name is required.',
            'last_name.required'  => 'A last name is required.',
            'email.required'      => 'An email address is required.',
            'email.email'         => 'Enter a valid email address.',
            'password.required'   => 'Set an initial password for this user.',
            'role.required'       => 'Choose a role for this user.',
            'role.in'             => 'Choose one of: admin, manager, employee.',
        ];
    }
}
