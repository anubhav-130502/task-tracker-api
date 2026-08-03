<?php

declare(strict_types=1);

namespace App\Models;

/**
 * A project.
 *
 * `code` is the short key used to build human task references (TT-101), and is
 * unique among live projects. `task_sequence` is the per-project counter the
 * task milestone will increment.
 */
final class Project extends AbstractModel
{
    public const STATUS_PLANNING  = 'planning';
    public const STATUS_ACTIVE    = 'active';
    public const STATUS_ON_HOLD   = 'on_hold';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_ARCHIVED  = 'archived';

    public const STATUSES = [
        self::STATUS_PLANNING,
        self::STATUS_ACTIVE,
        self::STATUS_ON_HOLD,
        self::STATUS_COMPLETED,
        self::STATUS_ARCHIVED,
    ];

    private function __construct(
        public readonly int $id,
        public readonly string $uuid,
        public readonly int $ownerId,
        public readonly string $code,
        public readonly string $name,
        public readonly ?string $description,
        public readonly string $color,
        public readonly string $status,
        public readonly bool $isPrivate,
        public readonly ?string $startDate,
        public readonly ?string $dueDate,
        public readonly int $taskSequence,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
        public readonly ?string $deletedAt,
        public readonly ?array $owner,
        public readonly int $memberCount,
        public readonly int $taskCount,
    ) {
    }

    /**
     * @param array<string, mixed> $attributes A projects row, optionally joined
     *                                         with owner columns and counts.
     */
    public static function fromArray(array $attributes): static
    {
        $owner = isset($attributes['owner_uuid']) ? [
            'id'         => (int) $attributes['owner_id'],
            'uuid'       => (string) $attributes['owner_uuid'],
            'first_name' => (string) ($attributes['owner_first_name'] ?? ''),
            'last_name'  => (string) ($attributes['owner_last_name'] ?? ''),
            'full_name'  => trim(($attributes['owner_first_name'] ?? '') . ' ' . ($attributes['owner_last_name'] ?? '')),
            'email'      => (string) ($attributes['owner_email'] ?? ''),
        ] : null;

        return new self(
            id:           (int) $attributes['id'],
            uuid:         (string) $attributes['uuid'],
            ownerId:      (int) $attributes['owner_id'],
            code:         (string) $attributes['code'],
            name:         (string) $attributes['name'],
            description:  $attributes['description'] ?? null,
            color:        (string) ($attributes['color'] ?? '#2563EB'),
            status:       (string) ($attributes['status'] ?? self::STATUS_ACTIVE),
            isPrivate:    (bool) ($attributes['is_private'] ?? true),
            startDate:    $attributes['start_date'] ?? null,
            dueDate:      $attributes['due_date'] ?? null,
            taskSequence: (int) ($attributes['task_sequence'] ?? 0),
            createdAt:    $attributes['created_at'] ?? null,
            updatedAt:    $attributes['updated_at'] ?? null,
            deletedAt:    $attributes['deleted_at'] ?? null,
            owner:        $owner,
            memberCount:  (int) ($attributes['member_count'] ?? 0),
            taskCount:    (int) ($attributes['task_count'] ?? 0),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'           => $this->id,
            'uuid'         => $this->uuid,
            'code'         => $this->code,
            'name'         => $this->name,
            'description'  => $this->description,
            'color'        => $this->color,
            'status'       => $this->status,
            'is_private'   => $this->isPrivate,
            'start_date'   => $this->startDate,
            'due_date'     => $this->dueDate,
            'owner'        => $this->owner,
            'member_count' => $this->memberCount,
            'task_count'   => $this->taskCount,
            'is_archived'  => $this->isArchived(),
            'created_at'   => self::toIso8601($this->createdAt),
            'updated_at'   => self::toIso8601($this->updatedAt),
        ];
    }

    public function isArchived(): bool
    {
        return $this->status === self::STATUS_ARCHIVED;
    }
}
