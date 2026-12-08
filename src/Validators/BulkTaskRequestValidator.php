<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * POST /api/v1/projects/{id}/tasks/bulk - see TaskBulkService.
 */
final class BulkTaskRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'action'   => 'required|string|in:update,move,delete',
            'task_ids' => 'required|array|min:1|max:100',
            'changes'  => 'nullable|array',
        ];
    }

    protected function messages(): array
    {
        return [
            'action.in'         => 'Choose one of: update, move, delete.',
            'task_ids.required' => 'Select at least one issue.',
            'task_ids.max'      => 'At most 100 issues at a time.',
        ];
    }
}
