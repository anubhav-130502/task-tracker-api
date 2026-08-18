<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * GET /api/v1/reports/{completed-tasks,pending-tasks,overdue-tasks}
 */
final class ReportRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'project_id' => 'nullable|integer|min:1',
            'sort'       => 'nullable|string|in:key,title,project,status,priority,assignee,due,completed',
            'direction'  => 'nullable|string|in:asc,desc',
            'page'       => 'nullable|integer|min:1',
            'per_page'   => 'nullable|integer|between:1,100',
        ];
    }
}
