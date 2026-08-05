<?php

declare(strict_types=1);

namespace App\Models;

/**
 * A role from the `roles` lookup table.
 *
 * `level` is what authorisation compares (Admin 100 > Manager 50 > Employee 10),
 * so policy checks never hard-code role names.
 */
final class Role extends AbstractModel
{
    public const ADMIN    = 'admin';
    public const MANAGER  = 'manager';
    public const EMPLOYEE = 'employee';

    private function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly string $slug,
        public readonly int $level,
        public readonly ?string $description,
        public readonly bool $isSystem,
    ) {
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public static function fromArray(array $attributes): static
    {
        return new self(
            id:          (int) $attributes['id'],
            name:        (string) $attributes['name'],
            slug:        (string) $attributes['slug'],
            level:       (int) ($attributes['level'] ?? 0),
            description: $attributes['description'] ?? null,
            isSystem:    (bool) ($attributes['is_system'] ?? false),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'          => $this->id,
            'name'        => $this->name,
            'slug'        => $this->slug,
            'level'       => $this->level,
            'description' => $this->description,
            'is_system'   => $this->isSystem,
        ];
    }
}
