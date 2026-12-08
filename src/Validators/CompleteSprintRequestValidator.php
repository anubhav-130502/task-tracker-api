<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * POST /api/v1/sprints/{id}/complete - `move_to`: a planned sprint for the
 * unfinished issues; absent or null sends them to the backlog.
 */
final class CompleteSprintRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'move_to' => 'nullable|integer',
        ];
    }
}
