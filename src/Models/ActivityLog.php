<?php

declare(strict_types=1);

namespace App\Models;

/**
 * One append-only audit row (see activity_logs migration). There is
 * deliberately no update/delete anywhere in this codebase for this model -
 * an audit entry that can be edited or hidden is not an audit entry.
 */
final class ActivityLog extends AbstractModel
{
    private function __construct(
        public readonly int $id,
        public readonly ?int $userId,
        public readonly ?int $projectId,
        public readonly string $subjectType,
        public readonly int $subjectId,
        public readonly string $action,
        public readonly ?string $description,
        public readonly ?string $createdAt,
        public readonly ?array $user,
    ) {
    }

    /**
     * @param array<string, mixed> $attributes An activity_logs row, optionally joined with its actor.
     */
    public static function fromArray(array $attributes): static
    {
        $user = isset($attributes['actor_uuid']) && $attributes['user_id'] !== null ? [
            'id'         => (int) $attributes['user_id'],
            'uuid'       => (string) $attributes['actor_uuid'],
            'first_name' => (string) ($attributes['actor_first_name'] ?? ''),
            'last_name'  => (string) ($attributes['actor_last_name'] ?? ''),
            'full_name'  => trim(($attributes['actor_first_name'] ?? '') . ' ' . ($attributes['actor_last_name'] ?? '')),
        ] : null;

        return new self(
            id:          (int) $attributes['id'],
            userId:      isset($attributes['user_id']) ? (int) $attributes['user_id'] : null,
            projectId:   isset($attributes['project_id']) ? (int) $attributes['project_id'] : null,
            subjectType: (string) $attributes['subject_type'],
            subjectId:   (int) $attributes['subject_id'],
            action:      (string) $attributes['action'],
            description: $attributes['description'] ?? null,
            createdAt:   $attributes['created_at'] ?? null,
            user:        $user,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'           => $this->id,
            'subject_type' => $this->subjectType,
            'subject_id'   => $this->subjectId,
            'action'       => $this->action,
            'description'  => $this->description,
            'user'         => $this->user,
            'created_at'   => self::toIso8601($this->createdAt),
        ];
    }
}
