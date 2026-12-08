<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * PUT /api/v1/tasks/{id}
 *
 * `board_status_id` is deliberately absent: dragging a card between columns
 * goes through PATCH /tasks/{id}/move (MoveTaskRequestValidator), which also
 * reorders the tasks left behind - a plain field update here would desync
 * column positions.
 */
final class UpdateTaskRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            // Partial update: every field is optional, and a field left out
            // of the request keeps its current value (see TaskService::update).
            'title'            => 'string|min:2|max:255',
            'description'      => 'nullable|string|max:20000',
            'type'             => 'nullable|string|in:task,bug,story,epic',
            'priority_id'      => 'nullable|integer',
            'assignee_id'      => 'nullable|integer',
            'due_date'         => 'nullable|date',
            'estimate_minutes' => 'nullable|integer|min:0',
            'spent_minutes'    => 'nullable|integer|min:0|max:10000000',
            'parent_task_id'   => 'nullable|integer',
            'story_points'     => 'nullable|numeric|min:0|max:999',
            'epic_id'          => 'nullable|integer',
            'sprint_id'        => 'nullable|integer',
            'resolution'       => 'nullable|string|in:done,wont_do,duplicate,cannot_reproduce',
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
