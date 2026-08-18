<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * GET /api/v1/projects/{id}/tasks
 *
 * The "all issues" list: search, filter, sort and paginate across every
 * board of a project. `sort` is constrained here as well as being mapped
 * through TaskRepository::SORTABLE, matching ListUsersRequestValidator.
 */
final class ListTasksRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'search'          => 'nullable|string|max:120',
            'board_id'        => 'nullable|integer|min:1',
            'board_status_id' => 'nullable|integer|min:1',
            'priority_id'     => 'nullable|integer|min:1',
            // 0 is a sentinel for "unassigned" (assignee_id IS NULL), not a
            // real user id - see TaskRepository::buildFilters().
            'assignee_id'     => 'nullable|integer|min:0',
            'label_id'        => 'nullable|integer|min:1',
            'type'            => 'nullable|string|in:task,bug,story,epic',
            'sort'            => 'nullable|string|in:title,priority,due_date,status,task_number,created_at,updated_at',
            'direction'       => 'nullable|string|in:asc,desc',
            'page'            => 'nullable|integer|min:1',
            'per_page'        => 'nullable|integer|between:1,100',
        ];
    }

    protected function messages(): array
    {
        return [
            'type.in'      => 'Choose one of: task, bug, story, epic.',
            'direction.in' => 'Sort direction must be asc or desc.',
        ];
    }
}
