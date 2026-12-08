<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * Creating, editing and starting a sprint (see PlanningService). Every field
 * is optional here; starting checks the dates are there.
 */
final class SprintRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'name'       => 'nullable|string|max:120',
            'goal'       => 'nullable|string|max:500',
            'start_date' => 'nullable|date',
            'end_date'   => 'nullable|date',
        ];
    }
}
