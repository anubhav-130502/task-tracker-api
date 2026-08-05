<?php

declare(strict_types=1);

namespace App\Models;

/**
 * A tag scoped to one project (see labels migration) - two projects may both
 * have an "urgent" label with different colours and neither pollutes the
 * other's picker.
 */
final class Label extends AbstractModel
{
    private function __construct(
        public readonly int $id,
        public readonly int $projectId,
        public readonly string $name,
        public readonly string $slug,
        public readonly string $color,
        public readonly ?string $description,
        public readonly ?string $createdAt,
    ) {
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public static function fromArray(array $attributes): static
    {
        return new self(
            id:          (int) $attributes['id'],
            projectId:   (int) $attributes['project_id'],
            name:        (string) $attributes['name'],
            slug:        (string) $attributes['slug'],
            color:       (string) ($attributes['color'] ?? '#64748B'),
            description: $attributes['description'] ?? null,
            createdAt:   $attributes['created_at'] ?? null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'          => $this->id,
            'project_id'  => $this->projectId,
            'name'        => $this->name,
            'slug'        => $this->slug,
            'color'       => $this->color,
            'description' => $this->description,
            'created_at'  => self::toIso8601($this->createdAt),
        ];
    }
}
