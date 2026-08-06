<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * GET /api/v1/dashboard
 */
final class DashboardQueryRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'project_id'  => 'nullable|integer|min:1',
            'priority_id' => 'nullable|integer|min:1',
            'days'        => 'nullable|integer|in:7,14,30,90',
        ];
    }

    protected function messages(): array
    {
        return [
            'days.in' => 'Days must be one of: 7, 14, 30, 90.',
        ];
    }
}
