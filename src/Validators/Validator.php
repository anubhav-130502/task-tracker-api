<?php

declare(strict_types=1);

namespace App\Validators;

use App\Exceptions\ValidationException;

/**
 * Small, dependency-free rule engine.
 *
 * Rules are declared as "rule:arg,arg" strings, pipe-separated per field:
 *
 *     Validator::make($data, [
 *         'title'    => 'required|string|min:3|max:255',
 *         'due_date' => 'nullable|date',
 *         'status'   => 'required|in:todo,doing,done',
 *         'priority' => 'nullable|integer|between:1,5',
 *     ])->validate();
 *
 * Errors are emitted as a flat list so they drop straight into the `errors`
 * key of the API envelope:
 *
 *     [ { "field": "title", "message": "The title field is required." } ]
 */
final class Validator
{
    /** @var array<string, list<string>> */
    private array $errors = [];

    /** @var array<string, mixed> */
    private array $validated = [];

    private bool $hasRun = false;

    /**
     * @param array<string, mixed>         $data
     * @param array<string, string|list<string>> $rules
     * @param array<string, string>        $messages Custom messages keyed by "field.rule".
     */
    private function __construct(
        private readonly array $data,
        private readonly array $rules,
        private readonly array $messages = [],
    ) {
    }

    /**
     * @param array<string, mixed>               $data
     * @param array<string, string|list<string>> $rules
     * @param array<string, string>              $messages
     */
    public static function make(array $data, array $rules, array $messages = []): self
    {
        return new self($data, $rules, $messages);
    }

    /**
     * Run the rules and return the validated subset.
     *
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function validate(): array
    {
        if ($this->fails()) {
            throw new ValidationException($this->errors());
        }

        return $this->validated;
    }

    public function passes(): bool
    {
        $this->run();

        return $this->errors === [];
    }

    public function fails(): bool
    {
        return !$this->passes();
    }

    /**
     * Flat list shaped for the API envelope.
     *
     * @return list<array{field: string, message: string}>
     */
    public function errors(): array
    {
        $this->run();

        $flat = [];

        foreach ($this->errors as $field => $messages) {
            foreach ($messages as $message) {
                $flat[] = ['field' => $field, 'message' => $message];
            }
        }

        return $flat;
    }

    /**
     * Errors grouped by field, for callers that prefer a map.
     *
     * @return array<string, list<string>>
     */
    public function errorsByField(): array
    {
        $this->run();

        return $this->errors;
    }

    private function run(): void
    {
        if ($this->hasRun) {
            return;
        }

        $this->hasRun = true;

        foreach ($this->rules as $field => $ruleSet) {
            $rules    = is_array($ruleSet) ? $ruleSet : explode('|', $ruleSet);
            $value    = $this->data[$field] ?? null;
            $present  = array_key_exists($field, $this->data);
            $nullable = in_array('nullable', $rules, true);

            if (!$present) {
                if (in_array('required', $rules, true)) {
                    $this->addError($field, 'required', $this->message($field, 'required', 'The :field field is required.'));
                }

                continue;
            }

            // A nullable field that is actually null skips every other rule.
            if ($nullable && ($value === null || $value === '')) {
                $this->validated[$field] = null;

                continue;
            }

            $failed = false;

            foreach ($rules as $rule) {
                if ($rule === 'nullable' || $rule === '') {
                    continue;
                }

                [$name, $args] = $this->parseRule((string) $rule);

                if (!$this->check($name, $field, $value, $args)) {
                    $failed = true;
                }
            }

            if (!$failed) {
                $this->validated[$field] = $value;
            }
        }
    }

    /**
     * @return array{0: string, 1: list<string>}
     */
    private function parseRule(string $rule): array
    {
        if (!str_contains($rule, ':')) {
            return [$rule, []];
        }

        [$name, $argString] = explode(':', $rule, 2);

        return [$name, array_map('trim', explode(',', $argString))];
    }

    /**
     * @param list<string> $args
     */
    private function check(string $rule, string $field, mixed $value, array $args): bool
    {
        return match ($rule) {
            'required' => $this->assert(
                !($value === null || $value === '' || (is_array($value) && $value === [])),
                $field, $rule, 'The :field field is required.'
            ),
            'string' => $this->assert(is_string($value), $field, $rule, 'The :field field must be a string.'),
            'integer' => $this->assert(
                is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1),
                $field, $rule, 'The :field field must be an integer.'
            ),
            'numeric' => $this->assert(is_numeric($value), $field, $rule, 'The :field field must be a number.'),
            'boolean' => $this->assert(
                is_bool($value) || in_array($value, [0, 1, '0', '1', 'true', 'false'], true),
                $field, $rule, 'The :field field must be true or false.'
            ),
            'array' => $this->assert(is_array($value), $field, $rule, 'The :field field must be an array.'),
            'email' => $this->assert(
                is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
                $field, $rule, 'The :field field must be a valid email address.'
            ),
            'url' => $this->assert(
                is_string($value) && filter_var($value, FILTER_VALIDATE_URL) !== false,
                $field, $rule, 'The :field field must be a valid URL.'
            ),
            'uuid' => $this->assert(
                is_string($value) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value) === 1,
                $field, $rule, 'The :field field must be a valid UUID.'
            ),
            'date' => $this->assert($this->isDate($value), $field, $rule, 'The :field field must be a valid date.'),
            'min' => $this->assert(
                $this->size($value) >= (float) ($args[0] ?? 0),
                $field, $rule, sprintf('The :field field must be at least %s.', $args[0] ?? 0)
            ),
            'max' => $this->assert(
                $this->size($value) <= (float) ($args[0] ?? 0),
                $field, $rule, sprintf('The :field field must not be greater than %s.', $args[0] ?? 0)
            ),
            'between' => $this->assert(
                $this->size($value) >= (float) ($args[0] ?? 0) && $this->size($value) <= (float) ($args[1] ?? 0),
                $field, $rule, sprintf('The :field field must be between %s and %s.', $args[0] ?? 0, $args[1] ?? 0)
            ),
            'in' => $this->assert(
                in_array((string) $value, $args, true),
                $field, $rule, sprintf('The :field field must be one of: %s.', implode(', ', $args))
            ),
            'not_in' => $this->assert(
                !in_array((string) $value, $args, true),
                $field, $rule, sprintf('The :field field must not be one of: %s.', implode(', ', $args))
            ),
            // Args are re-joined: a pattern like /^.{8,}$/ contains commas, which
            // the generic "rule:a,b" argument split would otherwise tear apart.
            'regex' => $this->assert(
                is_string($value) && @preg_match(implode(',', $args), $value) === 1,
                $field, $rule, 'The :field field format is invalid.'
            ),
            'password' => $this->assert(
                is_string($value)
                    && mb_strlen($value) >= 8
                    && preg_match('/[a-z]/', $value) === 1
                    && preg_match('/[A-Z]/', $value) === 1
                    && preg_match('/\d/', $value) === 1,
                $field, $rule,
                'The :field field must be at least 8 characters and contain an uppercase letter, a lowercase letter and a number.'
            ),
            'different' => $this->assert(
                $value !== ($this->data[$args[0] ?? ''] ?? null),
                $field, $rule,
                sprintf('The :field field must be different from %s.', str_replace('_', ' ', $args[0] ?? ''))
            ),
            'same' => $this->assert(
                $value === ($this->data[$args[0] ?? ''] ?? null),
                $field, $rule, sprintf('The :field field must match %s.', $args[0] ?? '')
            ),
            'confirmed' => $this->assert(
                $value === ($this->data[$field . '_confirmation'] ?? null),
                $field, $rule, 'The :field field confirmation does not match.'
            ),
            default => throw new \InvalidArgumentException(sprintf('Unknown validation rule [%s].', $rule)),
        };
    }

    private function assert(bool $passed, string $field, string $rule, string $default): bool
    {
        if (!$passed) {
            $this->addError($field, $rule, $this->message($field, $rule, $default));
        }

        return $passed;
    }

    /**
     * Numbers compare by value, strings by length, arrays by count.
     */
    private function size(mixed $value): float
    {
        if (is_numeric($value)) {
            return (float) $value;
        }

        if (is_array($value)) {
            return (float) count($value);
        }

        return (float) mb_strlen((string) $value);
    }

    private function isDate(mixed $value): bool
    {
        if (!is_string($value) || trim($value) === '') {
            return false;
        }

        return strtotime($value) !== false;
    }

    private function message(string $field, string $rule, string $default): string
    {
        $message = $this->messages[$field . '.' . $rule] ?? $default;

        return str_replace(':field', str_replace('_', ' ', $field), $message);
    }

    private function addError(string $field, string $rule, string $message): void
    {
        $this->errors[$field][] = $message;
    }
}
