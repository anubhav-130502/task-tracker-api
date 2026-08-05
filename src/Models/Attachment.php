<?php

declare(strict_types=1);

namespace App\Models;

/**
 * A file uploaded to a task (see attachments migration - comment attachments
 * are not exposed by this milestone, so task_id is always present here).
 */
final class Attachment extends AbstractModel
{
    private function __construct(
        public readonly int $id,
        public readonly string $uuid,
        public readonly int $taskId,
        public readonly string $originalName,
        public readonly string $storedName,
        public readonly string $storagePath,
        public readonly string $mimeType,
        public readonly ?string $extension,
        public readonly int $sizeBytes,
        public readonly ?string $createdAt,
        public readonly ?array $uploadedBy,
    ) {
    }

    /**
     * @param array<string, mixed> $attributes An attachments row joined with its uploader.
     */
    public static function fromArray(array $attributes): static
    {
        $uploadedBy = isset($attributes['uploader_uuid']) ? [
            'id'         => (int) $attributes['uploaded_by'],
            'uuid'       => (string) $attributes['uploader_uuid'],
            'first_name' => (string) ($attributes['uploader_first_name'] ?? ''),
            'last_name'  => (string) ($attributes['uploader_last_name'] ?? ''),
            'full_name'  => trim(($attributes['uploader_first_name'] ?? '') . ' ' . ($attributes['uploader_last_name'] ?? '')),
        ] : null;

        return new self(
            id:           (int) $attributes['id'],
            uuid:         (string) $attributes['uuid'],
            taskId:       (int) $attributes['task_id'],
            originalName: (string) $attributes['original_name'],
            storedName:   (string) $attributes['stored_name'],
            storagePath:  (string) $attributes['storage_path'],
            mimeType:     (string) $attributes['mime_type'],
            extension:    $attributes['extension'] ?? null,
            sizeBytes:    (int) ($attributes['size_bytes'] ?? 0),
            createdAt:    $attributes['created_at'] ?? null,
            uploadedBy:   $uploadedBy,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'            => $this->id,
            'uuid'          => $this->uuid,
            'task_id'       => $this->taskId,
            'original_name' => $this->originalName,
            'mime_type'     => $this->mimeType,
            'extension'     => $this->extension,
            'size_bytes'    => $this->sizeBytes,
            'uploaded_by'   => $this->uploadedBy,
            'created_at'    => self::toIso8601($this->createdAt),
        ];
    }
}
