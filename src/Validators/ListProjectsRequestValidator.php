<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * GET /api/v1/projects
 */
final class ListProjectsRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'search'    => 'nullable|string|max:120',
            'status'    => 'nullable|string|in:planning,active,on_hold,completed,archived',
            'owner_id'  => 'nullable|integer|min:1',
            'archived'  => 'nullable|boolean',
            'sort'      => 'nullable|string|in:name,code,status,due_date,created_at,updated_at,owner',
            'direction' => 'nullable|string|in:asc,desc',
            'page'      => 'nullable|integer|min:1',
            'per_page'  => 'nullable|integer|between:1,100',
        ];
    }

    protected function messages(): array
    {
        return [
            'status.in'    => 'Filter by one of: planning, active, on_hold, completed, archived.',
            'direction.in' => 'Sort direction must be asc or desc.',
        ];
    }
}
