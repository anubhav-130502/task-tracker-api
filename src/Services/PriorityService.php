<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ForbiddenException;
use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationException;
use App\Models\Priority;
use App\Models\Role;
use App\Models\User;
use App\Repositories\PermissionRepository;
use App\Repositories\PriorityRepository;

/**
 * Priority management for the Settings page. Gated on the
 * settings.manage_reference_data permission (task priority is shared,
 * cross-project reference data - not something a project manager should be
 * able to redefine for everyone by default), and safe to fully CRUD unlike
 * Role: nothing hard-codes a priority slug.
 */
final class PriorityService extends AbstractService
{
    public function __construct(
        private readonly PriorityRepository $priorities,
        private readonly PermissionRepository $permissions,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        return array_map(static fn (Priority $p): array => $p->toArray(), $this->priorities->all());
    }

    /**
     * @param array<string, mixed> $data
     */
    public function create(User $actor, array $data): Priority
    {
        $this->assertIsAdmin($actor);

        $name  = trim((string) $data['name']);
        $slug  = $this->slugify($name);
        $level = (int) $data['level'];

        $this->assertNameAvailable($name);
        $this->assertSlugAvailable($slug);
        $this->assertLevelAvailable($level);

        $isDefault = filter_var($data['is_default'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $id = $this->priorities->create([
            'name'       => $name,
            'slug'       => $slug,
            'level'      => $level,
            'color'      => (string) ($data['color'] ?? '#64748B'),
            'icon'       => $this->nullable($data['icon'] ?? null),
            'is_default' => $isDefault ? 1 : 0,
        ]);

        if ($isDefault) {
            $this->priorities->clearDefaultExcept($id);
        }

        return $this->requirePriority($id);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function update(User $actor, int $id, array $data): Priority
    {
        $this->assertIsAdmin($actor);

        $priority = $this->requirePriority($id);

        $attributes = [];

        if (array_key_exists('name', $data) && trim((string) $data['name']) !== '') {
            $name = trim((string) $data['name']);
            $this->assertNameAvailable($name, $id);
            $attributes['name'] = $name;
            // The slug follows the name so the two never drift apart -
            // there is no separate "slug" input for the admin to fill in.
            $slug = $this->slugify($name);

            if ($slug !== $priority->slug) {
                $this->assertSlugAvailable($slug, $id);
                $attributes['slug'] = $slug;
            }
        }

        if (array_key_exists('level', $data)) {
            $level = (int) $data['level'];

            if ($level !== $priority->level) {
                $this->assertLevelAvailable($level, $id);
                $attributes['level'] = $level;
            }
        }

        if (array_key_exists('color', $data)) {
            $attributes['color'] = (string) $data['color'];
        }

        if (array_key_exists('icon', $data)) {
            $attributes['icon'] = $this->nullable($data['icon']);
        }

        $this->priorities->update($id, $attributes);

        if (array_key_exists('is_default', $data) && filter_var($data['is_default'], FILTER_VALIDATE_BOOLEAN)) {
            $this->priorities->update($id, ['is_default' => 1]);
            $this->priorities->clearDefaultExcept($id);
        }

        return $this->requirePriority($id);
    }

    public function delete(User $actor, int $id): void
    {
        $this->assertIsAdmin($actor);

        $priority = $this->requirePriority($id);

        if ($priority->isDefault) {
            throw new ValidationException(
                [['field' => 'id', 'message' => 'Make another priority the default before deleting this one.']],
                'The given data was invalid.',
            );
        }

        $inUse = $this->priorities->taskCount($id);

        if ($inUse > 0) {
            throw new ValidationException(
                [['field' => 'id', 'message' => sprintf(
                    '%d task(s) still use this priority. Reassign them before deleting it.',
                    $inUse,
                )]],
                'The given data was invalid.',
            );
        }

        $this->priorities->delete($id);
    }

    private function requirePriority(int $id): Priority
    {
        $priority = $this->priorities->findById($id);

        if ($priority === null) {
            throw new NotFoundException('That priority could not be found.');
        }

        return $priority;
    }

    private function assertNameAvailable(string $name, ?int $exceptId = null): void
    {
        if ($this->priorities->nameTaken($name, $exceptId)) {
            throw new ValidationException(
                [['field' => 'name', 'message' => 'That priority name is already in use.']],
                'The given data was invalid.',
            );
        }
    }

    private function assertSlugAvailable(string $slug, ?int $exceptId = null): void
    {
        if ($this->priorities->slugTaken($slug, $exceptId)) {
            throw new ValidationException(
                [['field' => 'name', 'message' => 'A priority with an equivalent name already exists.']],
                'The given data was invalid.',
            );
        }
    }

    private function assertLevelAvailable(int $level, ?int $exceptId = null): void
    {
        if ($this->priorities->levelTaken($level, $exceptId)) {
            throw new ValidationException(
                [['field' => 'level', 'message' => 'Another priority already uses that sort level.']],
                'The given data was invalid.',
            );
        }
    }

    private function assertIsAdmin(User $actor): void
    {
        if (!$actor->hasRole(Role::ADMIN) && !$this->permissions->roleHasPermission($actor->roleId, 'settings.manage_reference_data')) {
            throw new ForbiddenException('Only an administrator can manage priorities.');
        }
    }

    private function slugify(string $name): string
    {
        $slug = strtolower(trim($name));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? $slug;

        return trim($slug, '-') ?: 'priority';
    }

    private function nullable(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
