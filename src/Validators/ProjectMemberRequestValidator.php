<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * POST /api/v1/projects/{id}/members
 *
 * `role` is the role held INSIDE this project, which is independent of the
 * user's global role — a global Employee can be a project Manager.
 */
final class ProjectMemberRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'user_id' => 'required|integer|min:1',
            'role'    => 'required|string|in:admin,manager,employee',
        ];
    }

    protected function messages(): array
    {
        return [
            'user_id.required' => 'Choose a user to add.',
            'role.required'    => 'Choose the role they will hold in this project.',
            'role.in'          => 'Choose one of: admin, manager, employee.',
        ];
    }
}
