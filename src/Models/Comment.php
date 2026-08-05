<?php

declare(strict_types=1);

namespace App\Models;

/**
 * A remark on a task. `parentCommentId` gives ONE level of replies (see the
 * comments migration) - the application enforces the depth cap, not the
 * schema, so CommentService rejects a reply to a reply.
 */
final class Comment extends AbstractModel
{
    private function __construct(
        public readonly int $id,
        public readonly int $taskId,
        public readonly int $userId,
        public readonly ?int $parentCommentId,
        public readonly string $body,
        public readonly bool $isEdited,
        public readonly ?string $editedAt,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
        public readonly ?array $author,
    ) {
    }

    /**
     * @param array<string, mixed> $attributes A comments row joined with its author.
     */
    public static function fromArray(array $attributes): static
    {
        $author = isset($attributes['author_uuid']) ? [
            'id'         => (int) $attributes['user_id'],
            'uuid'       => (string) $attributes['author_uuid'],
            'first_name' => (string) ($attributes['author_first_name'] ?? ''),
            'last_name'  => (string) ($attributes['author_last_name'] ?? ''),
            'full_name'  => trim(($attributes['author_first_name'] ?? '') . ' ' . ($attributes['author_last_name'] ?? '')),
            'email'      => (string) ($attributes['author_email'] ?? ''),
        ] : null;

        return new self(
            id:               (int) $attributes['id'],
            taskId:           (int) $attributes['task_id'],
            userId:           (int) $attributes['user_id'],
            parentCommentId:  isset($attributes['parent_comment_id']) ? (int) $attributes['parent_comment_id'] : null,
            body:             (string) $attributes['body'],
            isEdited:         (bool) ($attributes['is_edited'] ?? false),
            editedAt:         $attributes['edited_at'] ?? null,
            createdAt:        $attributes['created_at'] ?? null,
            updatedAt:        $attributes['updated_at'] ?? null,
            author:           $author,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'                => $this->id,
            'task_id'           => $this->taskId,
            'parent_comment_id' => $this->parentCommentId,
            'body'              => $this->body,
            'is_edited'         => $this->isEdited,
            'edited_at'         => self::toIso8601($this->editedAt),
            'author'            => $this->author,
            'created_at'        => self::toIso8601($this->createdAt),
            'updated_at'        => self::toIso8601($this->updatedAt),
        ];
    }
}
