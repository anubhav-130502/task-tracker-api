<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * POST /api/v1/boards/{id}/members
 *
 * No `role`: a board member's permissions come from their PROJECT role, not
 * from anything board-specific. Joining a board is a yes/no fact.
 */
final class BoardMemberRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'user_id' => 'required|integer|min:1',
        ];
    }

    protected function messages(): array
    {
        return [
            'user_id.required' => 'Choose a user to add.',
        ];
    }
}
