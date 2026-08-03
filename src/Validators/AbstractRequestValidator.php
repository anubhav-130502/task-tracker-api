<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * Base for per-endpoint validators.
 *
 * Keeping rules in their own class rather than inline in a controller means the
 * contract for an endpoint is stated in one place, is unit-testable without
 * HTTP, and can be reused (the same password policy backs both reset and
 * change).
 */
abstract class AbstractRequestValidator
{
    /**
     * @return array<string, string|list<string>>
     */
    abstract protected function rules(): array;

    /**
     * Custom messages keyed by "field.rule".
     *
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed> The validated subset.
     *
     * @throws \App\Exceptions\ValidationException
     */
    public function validate(array $data): array
    {
        return Validator::make($data, $this->rules(), $this->messages())->validate();
    }
}
