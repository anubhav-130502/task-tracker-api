<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * POST /api/v1/projects/{id}/boards
 *
 * `type` picks which board_status_templates row set is copied into the new
 * board's columns, so it is validated against exactly the ENUM the boards and
 * board_status_templates tables share.
 */
final class CreateBoardRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'name'        => 'required|string|min:2|max:150',
            'description' => 'nullable|string|max:500',
            'type'        => 'nullable|string|in:kanban,scrum,list',
            'is_default'  => 'nullable|boolean',
        ];
    }

    protected function messages(): array
    {
        return [
            'name.required' => 'A board name is required.',
            'type.in'       => 'Choose one of: kanban, scrum, list.',
        ];
    }
}
