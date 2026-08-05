<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * POST /api/v1/status-templates
 */
final class CreateStatusTemplateRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'name'       => 'required|string|min:2|max:100',
            'board_type' => 'required|string|in:kanban,scrum,list',
            'category'   => 'required|string|in:todo,in_progress,done',
            'color'      => 'nullable|regex:/^#[0-9A-Fa-f]{6}$/',
            'is_default' => 'nullable|boolean',
            'is_final'   => 'nullable|boolean',
        ];
    }

    protected function messages(): array
    {
        return [
            'name.required'       => 'Give the status a name.',
            'board_type.required' => 'Choose which board type this status belongs to.',
            'board_type.in'       => 'Board type must be one of: kanban, scrum, list.',
            'category.required'   => 'Choose which category this status counts as (To Do, In Progress, or Done).',
            'category.in'         => 'Category must be one of: todo, in_progress, done.',
            'color.regex'         => 'Color must be a hex value like #94A3B8.',
        ];
    }
}
