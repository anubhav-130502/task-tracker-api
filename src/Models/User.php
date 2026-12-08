<?php

declare(strict_types=1);

namespace App\Models;

/**
 * A user account.
 *
 * The password hash is deliberately absent from toArray(), rather than merely
 * listed in $hidden: that leaves no serialisation path -- toArray() or
 * jsonSerialize() -- through which it can reach a response. Reading it requires
 * the explicit passwordHash() accessor.
 */
final class User extends AbstractModel
{
    public const STATUS_INVITED   = 'invited';
    public const STATUS_ACTIVE    = 'active';
    public const STATUS_SUSPENDED = 'suspended';

    private function __construct(
        public readonly int $id,
        public readonly string $uuid,
        public readonly int $roleId,
        public readonly string $firstName,
        public readonly string $lastName,
        public readonly string $email,
        public readonly ?string $emailVerifiedAt,
        private readonly string $passwordHash,
        public readonly ?string $avatarPath,
        public readonly ?string $jobTitle,
        public readonly string $timezone,
        public readonly string $status,
        public readonly ?string $lastLoginAt,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
        public readonly ?string $deletedAt,
        public readonly ?Role $role,
        /** See migration 027 and AuthMiddleware: access tokens older than this are rejected. */
        public readonly int $tokenVersion = 0,
    ) {
    }

    /**
     * @param array<string, mixed> $attributes A row from users, optionally joined with roles.
     */
    public static function fromArray(array $attributes): static
    {
        return new self(
            id:              (int) $attributes['id'],
            uuid:            (string) $attributes['uuid'],
            roleId:          (int) $attributes['role_id'],
            firstName:       (string) $attributes['first_name'],
            lastName:        (string) $attributes['last_name'],
            email:           (string) $attributes['email'],
            emailVerifiedAt: $attributes['email_verified_at'] ?? null,
            passwordHash:    (string) ($attributes['password_hash'] ?? ''),
            avatarPath:      $attributes['avatar_path'] ?? null,
            jobTitle:        $attributes['job_title'] ?? null,
            timezone:        (string) ($attributes['timezone'] ?? 'UTC'),
            status:          (string) ($attributes['status'] ?? self::STATUS_ACTIVE),
            lastLoginAt:     $attributes['last_login_at'] ?? null,
            createdAt:       $attributes['created_at'] ?? null,
            updatedAt:       $attributes['updated_at'] ?? null,
            deletedAt:       $attributes['deleted_at'] ?? null,
            tokenVersion:    (int) ($attributes['token_version'] ?? 0),
            role:            isset($attributes['role_slug']) ? Role::fromArray([
                'id'          => $attributes['role_id'],
                'name'        => $attributes['role_name'] ?? '',
                'slug'        => $attributes['role_slug'],
                'level'       => $attributes['role_level'] ?? 0,
                'description' => $attributes['role_description'] ?? null,
            ]) : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'                => $this->id,
            'uuid'              => $this->uuid,
            'first_name'        => $this->firstName,
            'last_name'         => $this->lastName,
            'full_name'         => $this->fullName(),
            'email'             => $this->email,
            'email_verified_at' => self::toIso8601($this->emailVerifiedAt),
            'avatar_path'       => $this->avatarPath,
            'job_title'         => $this->jobTitle,
            'timezone'          => $this->timezone,
            'status'            => $this->status,
            'role'              => $this->role?->toArray(),
            'last_login_at'     => self::toIso8601($this->lastLoginAt),
            'created_at'        => self::toIso8601($this->createdAt),
            'updated_at'        => self::toIso8601($this->updatedAt),
        ];
    }

    public function fullName(): string
    {
        return trim($this->firstName . ' ' . $this->lastName);
    }

    /**
     * Deliberately explicit: the hash is never exposed by serialisation.
     */
    public function passwordHash(): string
    {
        return $this->passwordHash;
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE && $this->deletedAt === null;
    }

    public function isSuspended(): bool
    {
        return $this->status === self::STATUS_SUSPENDED;
    }

    public function hasRole(string ...$slugs): bool
    {
        return $this->role !== null && in_array($this->role->slug, $slugs, true);
    }

    public function hasAtLeastLevel(int $level): bool
    {
        return $this->role !== null && $this->role->level >= $level;
    }
}
