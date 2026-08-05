<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * PUT /api/v1/roles/{id}
 *
 * Accepted fields are a superset of what a system role actually lets
 * through - RoleService silently ignores name/level for is_system roles
 * rather than rejecting the request, since the Settings UI sends the same
 * form shape for every role.
 */
final class UpdateRoleRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'name'        => 'nullable|string|min:2|max:60',
            'description' => 'nullable|string|max:255',
            'level'       => 'nullable|integer|between:1,99',
        ];
    }
}
