<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * POST /api/v1/roles
 */
final class CreateRoleRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'name'        => 'required|string|min:2|max:60',
            'description' => 'nullable|string|max:255',
            'level'       => 'nullable|integer|between:1,99',
        ];
    }

    protected function messages(): array
    {
        return [
            'name.required' => 'Give the role a name.',
            'level.between' => 'Custom role levels must stay below the built-in roles (1-99).',
        ];
    }
}
