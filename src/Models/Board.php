<?php

declare(strict_types=1);

namespace App\Models;

/**
 * A board within a project (Kanban, Scrum, or a plain list).
 *
 * Unlike Project and User, boards have no `uuid` column - they are always
 * addressed within the context of a project the caller already has access to,
 * so there is no case for an unguessable public identifier here.
 *
 * `type` is immutable after creation (see BoardService::update): the board's
 * default columns are seeded from board_status_templates for that type at
 * creation time, and silently changing type afterwards would leave the
 * columns and the type disagreeing with each other.
 */
final class Board extends AbstractModel
{
    public const TYPE_KANBAN = 'kanban';
    public const TYPE_SCRUM  = 'scrum';
    public const TYPE_LIST   = 'list';

    public const TYPES = [self::TYPE_KANBAN, self::TYPE_SCRUM, self::TYPE_LIST];

    private function __construct(
        public readonly int $id,
        public readonly int $projectId,
        public readonly string $name,
        public readonly ?string $description,
        public readonly string $type,
        public readonly int $position,
        public readonly bool $isDefault,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
        public readonly ?string $deletedAt,
        public readonly ?array $createdBy,
        public readonly int $memberCount,
        public readonly int $taskCount,
        public readonly int $statusCount,
    ) {
    }

    /**
     * @param array<string, mixed> $attributes A boards row, optionally joined
     *                                         with creator columns and counts.
     */
    public static function fromArray(array $attributes): static
    {
        $createdBy = isset($attributes['creator_uuid']) ? [
            'id'         => (int) $attributes['created_by'],
            'uuid'       => (string) $attributes['creator_uuid'],
            'first_name' => (string) ($attributes['creator_first_name'] ?? ''),
            'last_name'  => (string) ($attributes['creator_last_name'] ?? ''),
            'full_name'  => trim(($attributes['creator_first_name'] ?? '') . ' ' . ($attributes['creator_last_name'] ?? '')),
            'email'      => (string) ($attributes['creator_email'] ?? ''),
        ] : null;

        return new self(
            id:           (int) $attributes['id'],
            projectId:    (int) $attributes['project_id'],
            name:         (string) $attributes['name'],
            description:  $attributes['description'] ?? null,
            type:         (string) ($attributes['type'] ?? self::TYPE_KANBAN),
            position:     (int) ($attributes['position'] ?? 0),
            isDefault:    (bool) ($attributes['is_default'] ?? false),
            createdAt:    $attributes['created_at'] ?? null,
            updatedAt:    $attributes['updated_at'] ?? null,
            deletedAt:    $attributes['deleted_at'] ?? null,
            createdBy:    $createdBy,
            memberCount:  (int) ($attributes['member_count'] ?? 0),
            taskCount:    (int) ($attributes['task_count'] ?? 0),
            statusCount:  (int) ($attributes['status_count'] ?? 0),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'           => $this->id,
            'project_id'   => $this->projectId,
            'name'         => $this->name,
            'description'  => $this->description,
            'type'         => $this->type,
            'position'     => $this->position,
            'is_default'   => $this->isDefault,
            'created_by'   => $this->createdBy,
            'member_count' => $this->memberCount,
            'task_count'   => $this->taskCount,
            'status_count' => $this->statusCount,
            'created_at'   => self::toIso8601($this->createdAt),
            'updated_at'   => self::toIso8601($this->updatedAt),
        ];
    }
}
