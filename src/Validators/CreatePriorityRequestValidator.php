<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * POST /api/v1/priorities
 */
final class CreatePriorityRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'name'       => 'required|string|min:2|max:50',
            'level'      => 'required|integer|between:1,255',
            'color'      => 'nullable|regex:/^#[0-9A-Fa-f]{6}$/',
            'icon'       => 'nullable|string|max:50',
            'is_default' => 'nullable|boolean',
        ];
    }

    protected function messages(): array
    {
        return [
            'name.required'  => 'Give the priority a name.',
            'level.required' => 'Set a sort level (lower sorts first).',
            'color.regex'    => 'Color must be a hex value like #6D4AFF.',
        ];
    }
}
