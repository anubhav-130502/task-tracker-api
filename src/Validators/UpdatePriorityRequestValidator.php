<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * PUT /api/v1/priorities/{id}
 */
final class UpdatePriorityRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'name'       => 'nullable|string|min:2|max:50',
            'level'      => 'nullable|integer|between:1,255',
            'color'      => 'nullable|regex:/^#[0-9A-Fa-f]{6}$/',
            'icon'       => 'nullable|string|max:50',
            'is_default' => 'nullable|boolean',
        ];
    }

    protected function messages(): array
    {
        return [
            'color.regex' => 'Color must be a hex value like #6D4AFF.',
        ];
    }
}
