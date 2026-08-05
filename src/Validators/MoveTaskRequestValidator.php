<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * PATCH /api/v1/tasks/{id}/move
 *
 * The drag-and-drop endpoint. `position` is the 0-based index the card
 * should land at within its destination column, exactly what Angular CDK's
 * drop event reports after the client's own optimistic reorder.
 */
final class MoveTaskRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'board_status_id' => 'required|integer',
            'position'        => 'required|integer|min:0',
        ];
    }

    protected function messages(): array
    {
        return [
            'board_status_id.required' => 'A destination column is required.',
            'position.required'       => 'A destination position is required.',
        ];
    }
}
