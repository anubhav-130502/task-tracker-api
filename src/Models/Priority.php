<?php

declare(strict_types=1);

namespace App\Models;

/**
 * A task priority from the `priorities` lookup table (Lowest..Highest).
 *
 * `level` drives sort order independent of the label text, matching Role.
 */
final class Priority extends AbstractModel
{
    private function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly string $slug,
        public readonly int $level,
        public readonly string $color,
        public readonly ?string $icon,
        public readonly bool $isDefault,
    ) {
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public static function fromArray(array $attributes): static
    {
        return new self(
            id:        (int) $attributes['id'],
            name:      (string) $attributes['name'],
            slug:      (string) $attributes['slug'],
            level:     (int) ($attributes['level'] ?? 0),
            color:     (string) ($attributes['color'] ?? '#64748B'),
            icon:      $attributes['icon'] ?? null,
            isDefault: (bool) ($attributes['is_default'] ?? false),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'         => $this->id,
            'name'       => $this->name,
            'slug'       => $this->slug,
            'level'      => $this->level,
            'color'      => $this->color,
            'icon'       => $this->icon,
            'is_default' => $this->isDefault,
        ];
    }
}
