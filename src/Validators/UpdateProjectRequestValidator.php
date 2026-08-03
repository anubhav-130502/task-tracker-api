<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * PUT /api/v1/projects/{id}
 *
 * Archiving has its own endpoint, but `status` is still accepted here so a
 * project can move between planning / active / on_hold / completed from the
 * edit form without a second request.
 */
final class UpdateProjectRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'name'        => 'required|string|min:2|max:150',
            'code'        => 'required|string|min:2|max:16|regex:/^[A-Za-z][A-Za-z0-9]*$/',
            'description' => 'nullable|string|max:2000',
            'owner_id'    => 'nullable|integer|min:1',
            'color'       => 'nullable|string|regex:/^#[0-9A-Fa-f]{6}$/',
            'status'      => 'nullable|string|in:planning,active,on_hold,completed,archived',
            'is_private'  => 'nullable|boolean',
            'start_date'  => 'nullable|date',
            'due_date'    => 'nullable|date',
        ];
    }

    protected function messages(): array
    {
        return [
            'name.required' => 'A project name is required.',
            'code.required' => 'A project key is required.',
            'code.regex'    => 'The key must start with a letter and contain only letters and numbers.',
        ];
    }
}
