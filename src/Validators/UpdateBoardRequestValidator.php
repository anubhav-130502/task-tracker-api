<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * PUT /api/v1/boards/{id}
 *
 * Deliberately excludes `type`: a board's columns are seeded from
 * board_status_templates for its type at creation time, and changing type
 * afterwards would leave the columns and the type disagreeing with each
 * other. Recreate the board to change its type.
 *
 * `is_default` is accepted here so making a board the project's default is
 * available from the same settings form as the rest of the board's fields,
 * in addition to the dedicated set-default endpoint.
 */
final class UpdateBoardRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'name'        => 'required|string|min:2|max:150',
            'description' => 'nullable|string|max:500',
            'is_default'  => 'nullable|boolean',
        ];
    }

    protected function messages(): array
    {
        return [
            'name.required' => 'A board name is required.',
        ];
    }
}
