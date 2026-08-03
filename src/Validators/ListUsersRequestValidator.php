<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * GET /api/v1/users
 *
 * `sort` is constrained to a known set here as well as being mapped through a
 * whitelist in the repository — validation gives the client a clear 422 instead
 * of silently falling back to a different column.
 */
final class ListUsersRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'search'    => 'nullable|string|max:120',
            'role'      => 'nullable|string|in:admin,manager,employee',
            'status'    => 'nullable|string|in:invited,active,suspended',
            'sort'      => 'nullable|string|in:first_name,last_name,name,email,status,role,job_title,created_at,last_login_at',
            'direction' => 'nullable|string|in:asc,desc',
            'page'      => 'nullable|integer|min:1',
            'per_page'  => 'nullable|integer|between:1,100',
            'deleted'   => 'nullable|boolean',
        ];
    }

    protected function messages(): array
    {
        return [
            'role.in'      => 'Filter by one of: admin, manager, employee.',
            'status.in'    => 'Filter by one of: invited, active, suspended.',
            'direction.in' => 'Sort direction must be asc or desc.',
        ];
    }
}
