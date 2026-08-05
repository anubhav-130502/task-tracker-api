<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * POST /api/v1/tasks/{id}/comments
 *
 * `parent_comment_id` is optional: omitting it posts a top-level comment.
 * CommentService rejects a parent that is itself a reply - the schema allows
 * unlimited nesting, but the product caps it at one level.
 */
final class CreateCommentRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            'body'              => 'required|string|min:1|max:10000',
            'parent_comment_id' => 'nullable|integer',
        ];
    }

    protected function messages(): array
    {
        return [
            'body.required' => 'A comment cannot be empty.',
        ];
    }
}
