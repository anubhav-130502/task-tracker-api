<?php

declare(strict_types=1);

namespace App\Models;

use JsonSerializable;

/**
 * Base for plain domain models (entities).
 *
 * Models are dumb data carriers: they map database rows to typed PHP objects
 * and back. Persistence belongs in repositories, business rules in services.
 */
abstract class AbstractModel implements JsonSerializable
{
    /**
     * Attributes stripped from every serialised payload (e.g. password hashes).
     *
     * @var list<string>
     */
    protected array $hidden = [];

    /**
     * Hydrate a model from a database row or request payload.
     *
     * @param array<string, mixed> $attributes
     */
    abstract public static function fromArray(array $attributes): static;

    /**
     * @return array<string, mixed>
     */
    abstract public function toArray(): array;

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return array_diff_key($this->toArray(), array_flip($this->hidden));
    }

    /**
     * Format a nullable timestamp as ISO-8601 for API output.
     */
    protected static function toIso8601(?string $timestamp): ?string
    {
        if ($timestamp === null || trim($timestamp) === '') {
            return null;
        }

        $date = date_create($timestamp);

        return $date === false ? null : $date->format(DATE_ATOM);
    }
}
