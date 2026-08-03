<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * POST /api/v1/projects
 *
 * `code` is the key that prefixes every task reference (TT-101), so it is kept
 * short and restricted to letters and digits. It is upper-cased by the service
 * and must be unique among live projects.
 */
final class CreateProjectRequestValidator extends AbstractRequestValidator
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
            'color.regex'   => 'Choose a colour in the form #RRGGBB.',
        ];
    }
}
