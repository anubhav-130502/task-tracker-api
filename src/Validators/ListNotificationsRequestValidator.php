<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * GET /api/v1/notifications
 */
final class ListNotificationsRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'unread_only' => 'nullable|boolean',
            'page'        => 'nullable|integer|min:1',
            'per_page'    => 'nullable|integer|between:1,100',
        ];
    }
}
