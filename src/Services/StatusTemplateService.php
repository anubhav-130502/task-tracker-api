<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ForbiddenException;
use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationException;
use App\Models\Role;
use App\Models\User;
use App\Repositories\PermissionRepository;
use App\Repositories\StatusTemplateRepository;

/**
 * Manages the board-status templates a new board's columns are copied from
 * (see BoardStatusRepository::seedDefaultsFor). Gated on the
 * settings.manage_reference_data permission to mutate: this is shared
 * reference data for every future board of a given type, not a per-project
 * concern like the columns on an existing board.
 */
final class StatusTemplateService extends AbstractService
{
    private const BOARD_TYPES = ['kanban', 'scrum', 'list'];
    private const CATEGORIES  = ['todo', 'in_progress', 'done'];

    public function __construct(
        private readonly StatusTemplateRepository $templates,
        private readonly PermissionRepository $permissions,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        return array_map([self::class, 'present'], $this->templates->all());
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function create(User $actor, array $data): array
    {
        $this->assertIsAdmin($actor);

        $boardType = $this->assertBoardType((string) $data['board_type']);
        $category  = $this->assertCategory((string) $data['category']);
        $name      = trim((string) $data['name']);
        $slug      = $this->slugify($name);

        if ($this->templates->slugTaken($boardType, $slug)) {
            throw new ValidationException(
                [['field' => 'name', 'message' => 'A status with an equivalent name already exists for this board type.']],
                'The given data was invalid.',
            );
        }

        $isDefault = filter_var($data['is_default'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $id = $this->templates->create([
            'name'       => $name,
            'slug'       => $slug,
            'category'   => $category,
            'color'      => (string) ($data['color'] ?? '#94A3B8'),
            'position'   => $this->templates->nextPosition($boardType),
            'is_default' => $isDefault ? 1 : 0,
            'is_final'   => filter_var($data['is_final'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
            'board_type' => $boardType,
        ]);

        if ($isDefault) {
            $this->templates->clearDefaultExcept($boardType, $id);
        }

        return self::present($this->requireTemplate($id));
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function update(User $actor, int $id, array $data): array
    {
        $this->assertIsAdmin($actor);

        $template  = $this->requireTemplate($id);
        $boardType = (string) $template['board_type'];

        $attributes = [];

        if (array_key_exists('name', $data) && trim((string) $data['name']) !== '') {
            $name = trim((string) $data['name']);
            $slug = $this->slugify($name);

            if ($slug !== $template['slug'] && $this->templates->slugTaken($boardType, $slug, $id)) {
                throw new ValidationException(
                    [['field' => 'name', 'message' => 'A status with an equivalent name already exists for this board type.']],
                    'The given data was invalid.',
                );
            }

            $attributes['name'] = $name;
            $attributes['slug'] = $slug;
        }

        if (array_key_exists('category', $data)) {
            $attributes['category'] = $this->assertCategory((string) $data['category']);
        }

        if (array_key_exists('color', $data)) {
            $attributes['color'] = (string) $data['color'];
        }

        if (array_key_exists('is_final', $data)) {
            $attributes['is_final'] = filter_var($data['is_final'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
        }

        $this->templates->update($id, $attributes);

        if (array_key_exists('is_default', $data) && filter_var($data['is_default'], FILTER_VALIDATE_BOOLEAN)) {
            $this->templates->update($id, ['is_default' => 1]);
            $this->templates->clearDefaultExcept($boardType, $id);
        }

        return self::present($this->requireTemplate($id));
    }

    public function delete(User $actor, int $id): void
    {
        $this->assertIsAdmin($actor);

        $template = $this->requireTemplate($id);

        if ((bool) $template['is_default']) {
            throw new ValidationException(
                [['field' => 'id', 'message' => 'Make another status the default for this board type before deleting this one.']],
                'The given data was invalid.',
            );
        }

        $this->templates->delete($id);
    }

    /**
     * @return array<string, mixed>
     */
    private function requireTemplate(int $id): array
    {
        $template = $this->templates->findById($id);

        if ($template === null) {
            throw new NotFoundException('That status template could not be found.');
        }

        return $template;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function present(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'name'       => (string) $row['name'],
            'slug'       => (string) $row['slug'],
            'category'   => (string) $row['category'],
            'color'      => (string) $row['color'],
            'position'   => (int) $row['position'],
            'is_default' => (bool) $row['is_default'],
            'is_final'   => (bool) $row['is_final'],
            'board_type' => (string) $row['board_type'],
        ];
    }

    private function assertBoardType(string $value): string
    {
        if (!in_array($value, self::BOARD_TYPES, true)) {
            throw new ValidationException(
                [['field' => 'board_type', 'message' => 'Board type must be one of: kanban, scrum, list.']],
                'The given data was invalid.',
            );
        }

        return $value;
    }

    private function assertCategory(string $value): string
    {
        if (!in_array($value, self::CATEGORIES, true)) {
            throw new ValidationException(
                [['field' => 'category', 'message' => 'Category must be one of: todo, in_progress, done.']],
                'The given data was invalid.',
            );
        }

        return $value;
    }

    private function assertIsAdmin(User $actor): void
    {
        if (!$actor->hasRole(Role::ADMIN) && !$this->permissions->roleHasPermission($actor->roleId, 'settings.manage_reference_data')) {
            throw new ForbiddenException('Only an administrator can manage status templates.');
        }
    }

    private function slugify(string $name): string
    {
        $slug = strtolower(trim($name));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? $slug;

        return trim($slug, '-') ?: 'status';
    }
}
