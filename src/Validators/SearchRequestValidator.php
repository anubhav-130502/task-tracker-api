<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * GET /api/v1/search
 */
final class SearchRequestValidator extends AbstractRequestValidator
{
    protected function rules(): array
    {
        return [
            // A single character against a FULLTEXT/LIKE scan of every table
            // in the schema is exactly the query the min:2 rule exists to
            // stop — one keystroke into typing is not a search yet.
            'q'        => 'required|string|min:2|max:120',
            'category' => 'nullable|string|in:all,projects,tasks,users,comments,labels',
            'page'     => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|between:1,50',
        ];
    }

    protected function messages(): array
    {
        return [
            'q.required' => 'Enter something to search for.',
            'q.min'      => 'Search needs at least 2 characters.',
        ];
    }
}
