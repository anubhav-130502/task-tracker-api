<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * POST /api/v1/tasks/{id}/links - link this issue to another, named by key
 * ("TT-12") or id.
 */
final class CreateTaskLinkRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'relation'       => 'required|string|in:blocks,is_blocked_by,relates,duplicates,is_duplicated_by',
            'target_key'     => 'nullable|string|max:50',
            'target_task_id' => 'nullable|integer',
        ];
    }

    protected function messages(): array
    {
        return [
            'relation.required' => 'Choose how the issues are related.',
            'relation.in'       => 'Choose one of: blocks, is blocked by, relates to, duplicates, is duplicated by.',
        ];
    }
}
