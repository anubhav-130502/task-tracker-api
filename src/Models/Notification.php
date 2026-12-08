<?php

declare(strict_types=1);

namespace App\Models;

/**
 * One row in a user's inbox (see notifications migration) - a mention, a
 * task assigned/reassigned/completed, a comment, or a due date change.
 * `boardId` is not a real column: it is resolved via a join to the task the
 * notification points at, so the Angular panel can deep-link straight to the
 * board without a second round trip.
 */
final class Notification extends AbstractModel
{
    private function __construct(
        public readonly int $id,
        public readonly string $uuid,
        public readonly int $userId,
        public readonly ?int $actorId,
        public readonly ?int $projectId,
        public readonly ?int $taskId,
        public readonly ?int $boardId,
        public readonly string $type,
        public readonly string $title,
        public readonly ?string $body,
        public readonly ?array $data,
        public readonly ?string $readAt,
        public readonly ?string $createdAt,
        public readonly ?array $actor,
        /** The task, its board or its project has since been deleted - nothing to open. */
        public readonly bool $targetDeleted = false,
    ) {
    }

    /**
     * @param array<string, mixed> $attributes A notifications row, optionally
     *                                         joined with its actor and task.
     */
    public static function fromArray(array $attributes): static
    {
        $actor = isset($attributes['actor_uuid']) && $attributes['actor_id'] !== null ? [
            'id'         => (int) $attributes['actor_id'],
            'uuid'       => (string) $attributes['actor_uuid'],
            'first_name' => (string) ($attributes['actor_first_name'] ?? ''),
            'last_name'  => (string) ($attributes['actor_last_name'] ?? ''),
            'full_name'  => trim(($attributes['actor_first_name'] ?? '') . ' ' . ($attributes['actor_last_name'] ?? '')),
        ] : null;

        $data = isset($attributes['data']) && is_string($attributes['data']) && $attributes['data'] !== ''
            ? json_decode($attributes['data'], true)
            : null;

        return new self(
            id:         (int) $attributes['id'],
            uuid:       (string) $attributes['uuid'],
            userId:     (int) $attributes['user_id'],
            actorId:    isset($attributes['actor_id']) ? (int) $attributes['actor_id'] : null,
            projectId:  isset($attributes['project_id']) ? (int) $attributes['project_id'] : null,
            taskId:     isset($attributes['task_id']) ? (int) $attributes['task_id'] : null,
            boardId:    isset($attributes['task_board_id']) ? (int) $attributes['task_board_id'] : null,
            type:       (string) $attributes['type'],
            title:      (string) $attributes['title'],
            body:       $attributes['body'] ?? null,
            data:       is_array($data) ? $data : null,
            readAt:     $attributes['read_at'] ?? null,
            createdAt:  $attributes['created_at'] ?? null,
            actor:      $actor,
            targetDeleted: (bool) ($attributes['target_deleted'] ?? false),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'         => $this->id,
            'uuid'       => $this->uuid,
            'actor'      => $this->actor,
            'project_id' => $this->projectId,
            'task_id'    => $this->taskId,
            'board_id'   => $this->targetDeleted ? null : $this->boardId,
            'target_deleted' => $this->targetDeleted,
            'type'       => $this->type,
            'title'      => $this->title,
            'body'       => $this->body,
            'data'       => $this->data,
            'is_read'    => $this->readAt !== null,
            'read_at'    => self::toIso8601($this->readAt),
            'created_at' => self::toIso8601($this->createdAt),
        ];
    }
}
