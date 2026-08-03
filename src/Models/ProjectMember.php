<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Someone's membership of one project, together with the role they hold *in
 * that project* — which is independent of their global role.
 */
final class ProjectMember extends AbstractModel
{
    private function __construct(
        public readonly int $id,
        public readonly int $projectId,
        public readonly int $userId,
        public readonly int $roleId,
        public readonly ?string $joinedAt,
        public readonly array $user,
        public readonly array $role,
    ) {
    }

    /**
     * @param array<string, mixed> $attributes project_members joined with users and roles.
     */
    public static function fromArray(array $attributes): static
    {
        return new self(
            id:        (int) $attributes['id'],
            projectId: (int) $attributes['project_id'],
            userId:    (int) $attributes['user_id'],
            roleId:    (int) $attributes['role_id'],
            joinedAt:  $attributes['joined_at'] ?? null,
            user: [
                'id'         => (int) $attributes['user_id'],
                'uuid'       => (string) ($attributes['user_uuid'] ?? ''),
                'first_name' => (string) ($attributes['first_name'] ?? ''),
                'last_name'  => (string) ($attributes['last_name'] ?? ''),
                'full_name'  => trim(($attributes['first_name'] ?? '') . ' ' . ($attributes['last_name'] ?? '')),
                'email'      => (string) ($attributes['email'] ?? ''),
                'job_title'  => $attributes['job_title'] ?? null,
                'status'     => (string) ($attributes['user_status'] ?? 'active'),
            ],
            role: [
                'id'    => (int) $attributes['role_id'],
                'name'  => (string) ($attributes['role_name'] ?? ''),
                'slug'  => (string) ($attributes['role_slug'] ?? ''),
                'level' => (int) ($attributes['role_level'] ?? 0),
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'         => $this->id,
            'project_id' => $this->projectId,
            'user'       => $this->user,
            'role'       => $this->role,
            'joined_at'  => self::toIso8601($this->joinedAt),
        ];
    }
}
