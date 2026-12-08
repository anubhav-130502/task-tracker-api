<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * PUT /api/v1/boards/{id}/statuses/order - every column id of the board, left to right.
 */
final class ReorderBoardStatusesRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'status_ids' => 'required|array|min:1|max:100',
        ];
    }

    protected function messages(): array
    {
        return [
            'status_ids.required' => 'Send the board\'s column ids in their new order.',
        ];
    }
}
