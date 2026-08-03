<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * PUT /api/v1/users/{id}
 *
 * Deliberately excludes `password` and `status`: password changes go through
 * the reset endpoint, and status through activate/deactivate. Keeping one route
 * per state change means each has its own audit log entry and its own policy
 * check, rather than a single update that can quietly do anything.
 */
final class UpdateUserRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'first_name' => 'required|string|min:1|max:100',
            'last_name'  => 'required|string|min:1|max:100',
            'email'      => 'required|string|email|max:255',
            'role'       => 'required|string|in:admin,manager,employee',
            'job_title'  => 'nullable|string|max:100',
            'timezone'   => 'nullable|string|max:64',
        ];
    }

    protected function messages(): array
    {
        return [
            'first_name.required' => 'A first name is required.',
            'last_name.required'  => 'A last name is required.',
            'email.required'      => 'An email address is required.',
            'email.email'         => 'Enter a valid email address.',
            'role.required'       => 'Choose a role for this user.',
            'role.in'             => 'Choose one of: admin, manager, employee.',
        ];
    }
}
