<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * PUT /api/v1/status-templates/{id}
 *
 * board_type is deliberately not accepted here: moving a template between
 * board types is really "create a new one, delete the old" (position and
 * slug-uniqueness are both scoped per board_type).
 */
final class UpdateStatusTemplateRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'name'       => 'nullable|string|min:2|max:100',
            'category'   => 'nullable|string|in:todo,in_progress,done',
            'color'      => 'nullable|regex:/^#[0-9A-Fa-f]{6}$/',
            'is_default' => 'nullable|boolean',
            'is_final'   => 'nullable|boolean',
        ];
    }

    protected function messages(): array
    {
        return [
            'category.in' => 'Category must be one of: todo, in_progress, done.',
            'color.regex' => 'Color must be a hex value like #94A3B8.',
        ];
    }
}
