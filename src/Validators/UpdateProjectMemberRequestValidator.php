<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * PUT /api/v1/projects/{id}/members/{userId}
 */
final class UpdateProjectMemberRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'role' => 'required|string|in:admin,manager,employee',
        ];
    }

    protected function messages(): array
    {
        return [
            'role.required' => 'Choose the role they will hold in this project.',
            'role.in'       => 'Choose one of: admin, manager, employee.',
        ];
    }
}
