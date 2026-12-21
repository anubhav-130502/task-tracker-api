<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * GET /api/v1/tasks
 *
 * One person's tasks across every project the caller can see. `assignee_id`
 * defaults to the caller; `state` defaults to open.
 */
final class ListAssignedTasksRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'assignee_id' => 'nullable|integer|min:1',
            'state'       => 'nullable|string|in:open,closed,all',
            'search'      => 'nullable|string|max:120',
            'priority_id' => 'nullable|integer|min:1',
            'type'        => 'nullable|string|in:task,bug,story,epic',
            'sort'        => 'nullable|string|in:title,priority,due_date,status,task_number,created_at,updated_at',
            'direction'   => 'nullable|string|in:asc,desc',
            'page'        => 'nullable|integer|min:1',
            'per_page'    => 'nullable|integer|between:1,100',
        ];
    }

    protected function messages(): array
    {
        return [
            'state.in'     => 'Choose one of: open, closed, all.',
            'type.in'      => 'Choose one of: task, bug, story, epic.',
            'direction.in' => 'Sort direction must be asc or desc.',
        ];
    }
}
