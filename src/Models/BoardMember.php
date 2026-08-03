<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Someone's membership of one board.
 *
 * There is no board-level role: a board member's permissions come entirely
 * from their PROJECT role (embedded here as `role`, read from project_members
 * via the join in BoardMemberRepository) plus whether they own or manage the
 * parent project. Joining a board is therefore only ever a yes/no fact.
 */
final class BoardMember extends AbstractModel
{
    private function __construct(
        public readonly int $id,
        public readonly int $boardId,
        public readonly int $userId,
        public readonly ?string $joinedAt,
        public readonly array $user,
        public readonly ?array $projectRole,
    ) {
    }

    /**
     * @param array<string, mixed> $attributes board_members joined with users
     *                                         and (optionally) their project role.
     */
    public static function fromArray(array $attributes): static
    {
        return new self(
            id:       (int) $attributes['id'],
            boardId:  (int) $attributes['board_id'],
            userId:   (int) $attributes['user_id'],
            joinedAt: $attributes['joined_at'] ?? null,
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
            projectRole: isset($attributes['project_role_slug']) ? [
                'name'  => (string) ($attributes['project_role_name'] ?? ''),
                'slug'  => (string) $attributes['project_role_slug'],
                'level' => (int) ($attributes['project_role_level'] ?? 0),
            ] : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'           => $this->id,
            'board_id'     => $this->boardId,
            'user'         => $this->user,
            'project_role' => $this->projectRole,
            'joined_at'    => self::toIso8601($this->joinedAt),
        ];
    }
}
