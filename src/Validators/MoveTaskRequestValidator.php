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
            // What the destination column may require (board_statuses.required_fields),
            // supplied in the same request when the card doesn't have it yet.
            'resolution'      => 'nullable|string|in:done,wont_do,duplicate,cannot_reproduce',
            'assignee_id'     => 'nullable|integer',
            'spent_minutes'   => 'nullable|integer|min:0|max:10000000',
        ];
    }

    protected function messages(): array
    {
        return [
            'board_status_id.required' => 'A destination column is required.',
            'position.required'       => 'A destination position is required.',
            'resolution.in'           => 'Choose one of: done, wont_do, duplicate, cannot_reproduce.',
        ];
    }
}
