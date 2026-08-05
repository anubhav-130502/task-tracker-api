<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * PUT /api/v1/comments/{id}
 */
final class UpdateCommentRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'body' => 'required|string|min:1|max:10000',
        ];
    }

    protected function messages(): array
    {
        return [
            'body.required' => 'A comment cannot be empty.',
        ];
    }
}
