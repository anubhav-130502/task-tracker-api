<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * GET /api/v1/reports/{type}/export
 */
final class ExportReportRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'format'     => 'nullable|string|in:csv,xlsx,pdf',
            'project_id' => 'nullable|integer|min:1',
        ];
    }

    protected function messages(): array
    {
        return [
            'format.in' => 'Choose one of: csv, xlsx, pdf.',
        ];
    }
}
