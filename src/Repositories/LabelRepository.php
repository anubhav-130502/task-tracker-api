<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Label;

final class LabelRepository extends AbstractRepository
{
    private const SELECT = 'SELECT id, project_id, name, slug, color, description, created_by, created_at
                             FROM labels';

    /**
     * Every label of a project, alphabetically - a project typically has a
     * handful, so (like BoardRepository::forProject) this returns the full
     * list rather than a paginated page.
     *
     * @return list<Label>
     */
    public function forProject(int $projectId): array
    {
        $rows = $this->fetchAll(
            self::SELECT . ' WHERE project_id = :project AND deleted_at IS NULL ORDER BY name ASC',
            ['project' => $projectId],
        );

        return array_map(static fn (array $row): Label => Label::fromArray($row), $rows);
    }

    public function findById(int $id): ?Label
    {
        $row = $this->fetchOne(self::SELECT . ' WHERE id = :id AND deleted_at IS NULL LIMIT 1', ['id' => $id]);

        return $row === null ? null : Label::fromArray($row);
    }

    /**
     * Every id in $labelIds that actually belongs to this project - used to
     * reject a task update that references a label from a different project
     * (or one that no longer exists) without failing the whole request on
     * the first bad id.
     *
     * @param list<int> $labelIds
     *
     * @return list<int>
     */
    public function idsBelongingTo(int $projectId, array $labelIds): array
    {
        if ($labelIds === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($labelIds), '?'));
        $bindings     = array_merge([$projectId], array_values($labelIds));

        $rows = $this->run(
            "SELECT id FROM labels WHERE project_id = ? AND deleted_at IS NULL AND id IN ($placeholders)",
            $bindings,
        )->fetchAll();

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    public function nameTaken(int $projectId, string $name, ?int $exceptId = null): bool
    {
        $sql      = 'SELECT 1 FROM labels WHERE project_id = :project AND name = :name AND deleted_at IS NULL';
        $bindings = ['project' => $projectId, 'name' => $name];

        if ($exceptId !== null) {
            $sql .= ' AND id <> :id';
            $bindings['id'] = $exceptId;
        }

        return (bool) $this->fetchColumn($sql . ' LIMIT 1', $bindings);
    }

    /**
     * The uq_labels_project_slug_active constraint is on `slug`, not `name` -
     * two differently-named labels ("Bug!" / "Bug?") can collide once
     * slugified, so LabelService checks this too before inserting.
     */
    public function slugTaken(int $projectId, string $slug): bool
    {
        return (bool) $this->fetchColumn(
            'SELECT 1 FROM labels WHERE project_id = :project AND slug = :slug AND deleted_at IS NULL LIMIT 1',
            ['project' => $projectId, 'slug' => $slug],
        );
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public function create(array $attributes): int
    {
        return $this->insert('labels', $attributes);
    }
}
