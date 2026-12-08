<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * POST /api/v1/boards/{id}/tasks
 *
 * `board_status_id` is optional: omitting it drops the new card into the
 * board's default column (see TaskService::create). Moving a card afterwards
 * goes through MoveTaskRequestValidator instead, matching how Board keeps
 * "set default" as its own endpoint separate from the general update.
 */
final class CreateTaskRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'title'            => 'required|string|min:2|max:255',
            'description'      => 'nullable|string|max:20000',
            'type'             => 'nullable|string|in:task,bug,story,epic',
            'board_status_id'  => 'nullable|integer',
            'priority_id'      => 'nullable|integer',
            'assignee_id'      => 'nullable|integer',
            'due_date'         => 'nullable|date',
            'estimate_minutes' => 'nullable|integer|min:0',
            'spent_minutes'    => 'nullable|integer|min:0|max:10000000',
            'parent_task_id'   => 'nullable|integer',
            'story_points'     => 'nullable|numeric|min:0|max:999',
            'epic_id'          => 'nullable|integer',
            'sprint_id'        => 'nullable|integer',
            'label_ids'        => 'nullable|array|max:100',
        ];
    }

    protected function messages(): array
    {
        return [
            'title.required' => 'A task title is required.',
            'type.in'        => 'Choose one of: task, bug, story, epic.',
        ];
    }
}
