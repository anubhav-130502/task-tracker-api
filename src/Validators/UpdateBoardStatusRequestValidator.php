<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * PATCH /api/v1/boards/{id}/statuses/{statusId} - change a column; absent fields stay as they are.
 */
final class UpdateBoardStatusRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'name'       => 'nullable|string|min:1|max:100',
            'category'   => 'nullable|string|in:todo,in_progress,done',
            'color'      => 'nullable|regex:/^#[0-9A-Fa-f]{6}$/',
            'wip_limit'  => 'nullable|integer|min:0|max:999',
            'required_fields' => 'nullable|array|max:3',
            'is_default' => 'nullable|boolean',
            'is_final'   => 'nullable|boolean',
        ];
    }

    protected function messages(): array
    {
        return [
            'name.required' => 'Give the column a name.',
            'category.in'   => 'Category must be one of: todo, in_progress, done.',
            'color.regex'   => 'Color must be a hex value like #94A3B8.',
            'wip_limit.max' => 'A WIP limit can be at most 999.',
        ];
    }
}
