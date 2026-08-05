<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * POST /api/v1/projects/{id}/labels
 */
final class CreateLabelRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'name'        => 'required|string|min:1|max:50',
            'color'       => 'nullable|regex:/^#[0-9A-Fa-f]{6}$/',
            'description' => 'nullable|string|max:255',
        ];
    }

    protected function messages(): array
    {
        return [
            'name.required' => 'A label name is required.',
            'color.regex'   => 'Color must be a hex value like #64748B.',
        ];
    }
}
