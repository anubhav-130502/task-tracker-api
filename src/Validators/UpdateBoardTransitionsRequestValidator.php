<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * PUT /api/v1/boards/{id}/transitions
 *
 * { "transitions": [ { "from_status_id": 1, "to_status_ids": [2, 3] }, ... ] }
 * An empty list makes every column unrestricted again.
 */
final class UpdateBoardTransitionsRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'transitions' => 'array|max:100',
        ];
    }
}
